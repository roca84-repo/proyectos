<?php
declare(strict_types=1);

namespace App\Domain\Payments;

use App\Support\HttpClient;

/**
 * Cliente de Mercado Pago (Checkout Pro) con las credenciales de cada gimnasio.
 * El dinero cae directo en la cuenta del gimnasio; GYM CONTROL solo crea la preferencia y confirma el pago.
 */
final class MercadoPago
{
    private const API = 'https://api.mercadopago.com';

    public function __construct(private HttpClient $http)
    {
    }

    private function headers(string $token, ?string $idempotency = null): array
    {
        return ['Authorization' => 'Bearer ' . $token] + ($idempotency ? ['X-Idempotency-Key' => $idempotency] : []);
    }

    /** Verifica el token consultando la cuenta. @return array{ok:bool, error:?string, account:?string} */
    public function test(string $token): array
    {
        $r = $this->http->request('GET', self::API . '/users/me', $this->headers($token));
        if ($r['status'] === 200 && $r['json']) {
            return ['ok' => true, 'error' => null, 'account' => trim(($r['json']['nickname'] ?? '') . ' ' . ($r['json']['email'] ?? '')) ?: null];
        }
        return ['ok' => false, 'error' => self::error($r), 'account' => null];
    }

    /**
     * Crea la preferencia de pago. @return array{ok:bool, id:?string, init_point:?string, error:?string}
     * @param array{title:string, amount:float, reference:string, notification_url:string, back_url:string, payer_email?:?string, expires_at:string} $p
     */
    public function createPreference(string $token, array $p): array
    {
        $body = [
            'items' => [['id' => $p['reference'], 'title' => mb_substr($p['title'], 0, 250), 'quantity' => 1, 'currency_id' => 'MXN', 'unit_price' => round($p['amount'], 2)]],
            'external_reference' => $p['reference'],
            'notification_url' => $p['notification_url'],
            'back_urls' => ['success' => $p['back_url'], 'pending' => $p['back_url'], 'failure' => $p['back_url']],
            'auto_return' => 'approved',
            'expires' => true,
            'expiration_date_to' => $p['expires_at'],
            'statement_descriptor' => mb_substr(preg_replace('/[^A-Za-z0-9 ]/', '', (string) ($p['descriptor'] ?? 'GIMNASIO')), 0, 22),
        ];
        $test = !empty($p['test']) || str_starts_with($token, 'TEST-');
        // En modo prueba no se manda el correo real del socio: Mercado Pago exige comprador de prueba.
        if (!$test && !empty($p['payer_email'])) {
            $body['payer'] = ['email' => $p['payer_email']];
        }
        $r = $this->http->request('POST', self::API . '/checkout/preferences', $this->headers($token, $p['reference']), $body);
        if (in_array($r['status'], [200, 201], true) && !empty($r['json']['id'])) {
            $point = str_starts_with($token, 'TEST-') && !empty($r['json']['sandbox_init_point']) ? $r['json']['sandbox_init_point'] : ($r['json']['init_point'] ?? '');
            return ['ok' => true, 'id' => (string) $r['json']['id'], 'init_point' => (string) $point, 'error' => null];
        }
        return ['ok' => false, 'id' => null, 'init_point' => null, 'error' => self::error($r)];
    }

    /** Consulta un pago: la única fuente de verdad (el aviso del webhook solo trae el id). */
    public function payment(string $token, string $paymentId): ?array
    {
        if (!preg_match('/^\d{1,30}$/', $paymentId)) {
            return null;
        }
        $r = $this->http->request('GET', self::API . '/v1/payments/' . $paymentId, $this->headers($token));
        return $r['status'] === 200 ? $r['json'] : null;
    }

    /**
     * Firma de las notificaciones: HMAC-SHA256 de "id:{data.id};request-id:{x-request-id};ts:{ts};" con la clave secreta del webhook.
     * Los pares ausentes se omiten del manifiesto, como indica la documentación de Mercado Pago.
     */
    public static function validSignature(string $secret, string $xSignature, string $requestId, string $dataId): bool
    {
        $ts = $v1 = null;
        foreach (explode(',', $xSignature) as $part) {
            [$k, $v] = array_map('trim', explode('=', $part, 2) + [1 => '']);
            if ($k === 'ts') {
                $ts = $v;
            } elseif ($k === 'v1') {
                $v1 = $v;
            }
        }
        if (!$ts || !$v1 || $secret === '') {
            return false;
        }
        $manifest = ($dataId !== '' ? 'id:' . strtolower($dataId) . ';' : '') . ($requestId !== '' ? "request-id:$requestId;" : '') . "ts:$ts;";
        return hash_equals(hash_hmac('sha256', $manifest, $secret), strtolower($v1));
    }

    private static function error(array $r): string
    {
        if ($r['error']) {
            return 'Sin conexión con Mercado Pago: ' . $r['error'];
        }
        $msg = $r['json']['message'] ?? $r['json']['error'] ?? null;
        return match (true) {
            $r['status'] === 401 => 'Mercado Pago rechazó el Access Token (revisa que sea de producción y esté completo).',
            $r['status'] === 403 => 'La cuenta de Mercado Pago no tiene permiso para esta operación.',
            default => 'Mercado Pago respondió ' . $r['status'] . ($msg ? ': ' . $msg : ''),
        };
    }
}
