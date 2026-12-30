<?php
declare(strict_types=1);

namespace App\Domain\Messaging;

use App\Support\HttpClient;

/**
 * WhatsApp Business Platform (Cloud API oficial de Meta). Solo mensajes con plantillas aprobadas:
 * nada de automatizaciones de WhatsApp Web.
 */
final class WhatsApp
{
    public const GRAPH = 'https://graph.facebook.com/v21.0';

    public function __construct(private HttpClient $http)
    {
    }

    /** @return array{ok:bool, error:?string, phone:?string} */
    public function test(string $token, string $phoneNumberId): array
    {
        if (!preg_match('/^\d{5,30}$/', $phoneNumberId)) {
            return ['ok' => false, 'error' => 'El identificador del número debe ser numérico.', 'phone' => null];
        }
        $r = $this->http->request('GET', self::GRAPH . '/' . $phoneNumberId . '?fields=display_phone_number,verified_name', ['Authorization' => 'Bearer ' . $token]);
        if ($r['status'] === 200 && $r['json']) {
            return ['ok' => true, 'error' => null, 'phone' => trim(($r['json']['verified_name'] ?? '') . ' ' . ($r['json']['display_phone_number'] ?? ''))];
        }
        return ['ok' => false, 'error' => self::error($r), 'phone' => null];
    }

    /**
     * Envía una plantilla. $params = textos del cuerpo en orden ({{1}}, {{2}}…); $buttonParam = sufijo del botón de URL dinámica.
     * @return array{ok:bool, id:?string, error:?string, retry:bool}
     */
    public function sendTemplate(string $token, string $phoneNumberId, string $to, string $template, string $language, array $params, ?string $buttonParam = null): array
    {
        $components = [];
        if ($params) {
            $components[] = ['type' => 'body', 'parameters' => array_map(fn ($p) => ['type' => 'text', 'text' => (string) $p], array_values($params))];
        }
        if ($buttonParam !== null) {
            $components[] = ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => $buttonParam]]];
        }
        $body = ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $to, 'type' => 'template',
            'template' => ['name' => $template, 'language' => ['code' => $language]] + ($components ? ['components' => $components] : [])];
        $r = $this->http->request('POST', self::GRAPH . '/' . $phoneNumberId . '/messages', ['Authorization' => 'Bearer ' . $token], $body);
        if (in_array($r['status'], [200, 201], true) && !empty($r['json']['messages'][0]['id'])) {
            return ['ok' => true, 'id' => (string) $r['json']['messages'][0]['id'], 'error' => null, 'retry' => false];
        }
        // Errores temporales (red, 429, 5xx) se reintentan; los de datos (plantilla, número) no.
        $retry = $r['error'] !== null || $r['status'] === 429 || $r['status'] >= 500;
        return ['ok' => false, 'id' => null, 'error' => self::error($r), 'retry' => $retry];
    }

    /**
     * Mensaje de texto libre. Solo se permite dentro de las 24 horas siguientes al último mensaje del cliente.
     * @return array{ok:bool, id:?string, error:?string, retry:bool}
     */
    public function sendText(string $token, string $phoneNumberId, string $to, string $text): array
    {
        $body = ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $to, 'type' => 'text',
            'text' => ['preview_url' => false, 'body' => $text]];
        $r = $this->http->request('POST', self::GRAPH . '/' . $phoneNumberId . '/messages', ['Authorization' => 'Bearer ' . $token], $body);
        if (in_array($r['status'], [200, 201], true) && !empty($r['json']['messages'][0]['id'])) {
            return ['ok' => true, 'id' => (string) $r['json']['messages'][0]['id'], 'error' => null, 'retry' => false];
        }
        return ['ok' => false, 'id' => null, 'error' => self::error($r), 'retry' => false];
    }

    /**
     * Descarga un archivo recibido (foto, documento, audio, video). Meta lo guarda unos 30 días.
     * @return array{ok:bool, body:string, mime:?string, error:?string}
     */
    public function downloadMedia(string $token, string $mediaId, int $maxBytes): array
    {
        $auth = ['Authorization' => 'Bearer ' . $token, 'User-Agent' => 'GYM-CONTROL/1.0'];
        $info = $this->http->request('GET', self::GRAPH . '/' . rawurlencode($mediaId), $auth);
        $url = (string) ($info['json']['url'] ?? '');
        if ($info['status'] !== 200 || !str_starts_with($url, 'https://')) {
            return ['ok' => false, 'body' => '', 'mime' => null, 'error' => $info['status'] === 404 || $info['status'] === 400
                ? 'Meta ya no tiene este archivo (se guarda unos 30 días).' : self::error($info)];
        }
        if ((int) ($info['json']['file_size'] ?? 0) > $maxBytes) {
            return ['ok' => false, 'body' => '', 'mime' => null, 'error' => 'El archivo es demasiado grande para mostrarlo aquí.'];
        }
        $file = $this->http->request('GET', $url, $auth + ['Accept' => '*/*'], null, 60);
        if ($file['status'] !== 200 || $file['body'] === '') {
            return ['ok' => false, 'body' => '', 'mime' => null, 'error' => 'No se pudo descargar el archivo de Meta (' . $file['status'] . ').'];
        }
        return ['ok' => true, 'body' => $file['body'], 'mime' => (string) ($info['json']['mime_type'] ?? ''), 'error' => null];
    }

    /** Firma X-Hub-Signature-256 de los webhooks de Meta (HMAC-SHA256 del cuerpo con el App Secret). */
    public static function validSignature(string $appSecret, string $header, string $rawBody): bool
    {
        if ($appSecret === '' || !str_starts_with($header, 'sha256=')) {
            return false;
        }
        return hash_equals(hash_hmac('sha256', $rawBody, $appSecret), strtolower(substr($header, 7)));
    }

    /** Número en formato internacional sin signos (México: 52 + 10 dígitos). */
    public static function normalize(?string $phone): ?string
    {
        $d = preg_replace('/\D/', '', (string) $phone);
        if (strlen($d) === 10) {
            return '52' . $d;
        }
        if (strlen($d) === 13 && str_starts_with($d, '521')) {
            return '52' . substr($d, 3);
        }
        return strlen($d) >= 11 && strlen($d) <= 15 ? $d : null;
    }

    private static function error(array $r): string
    {
        if ($r['error']) {
            return 'Sin conexión con Meta: ' . $r['error'];
        }
        $e = $r['json']['error'] ?? [];
        $msg = trim(($e['error_user_msg'] ?? '') ?: ($e['message'] ?? ''));
        $code = $e['code'] ?? null;
        return match (true) {
            $r['status'] === 401 || $code === 190 => 'Meta rechazó el token de acceso (venció o no es permanente).',
            $code === 132001 => 'La plantilla no existe o no está aprobada en ese idioma.',
            $code === 131026 => 'El número no tiene WhatsApp o no puede recibir el mensaje.',
            $code === 131047 => 'Fuera de la ventana de 24 horas: se necesita plantilla.',
            default => 'Meta respondió ' . $r['status'] . ($code ? " (código $code)" : '') . ($msg ? ': ' . $msg : ''),
        };
    }
}
