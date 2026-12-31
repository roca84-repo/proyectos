<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Core\HttpException;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Domain\Integrations\IntegrationService;
use App\Domain\Messaging\MessageService;
use App\Domain\Messaging\WhatsApp;
use App\Domain\Payments\OnlinePaymentService;

/**
 * Liga de pago del socio (pública, sin sesión): elige su plan y paga en Mercado Pago.
 * La liga es personal y secreta; el formulario lleva una firma ligada a la liga en lugar de CSRF de sesión.
 */
final class PayController extends Controller
{
    private function svc(): OnlinePaymentService
    {
        return app()->make(OnlinePaymentService::class);
    }

    private function limit(Request $r): void
    {
        $lim = app()->make(RateLimiter::class);
        if ($lim->tooManyAttempts('pay:' . $r->ip(), 60)) {
            throw new HttpException(429, 'Demasiadas solicitudes. Espera un minuto.');
        }
        $lim->hit('pay:' . $r->ip(), 60);
    }

    public static function sig(string $token): string
    {
        return hash_hmac('sha256', 'pay|' . $token, (string) app()->config('key'));
    }

    private function page(string $view, array $data, int $status = 200): Response
    {
        $r = view($view, $data);
        $r->status = $status;
        $r->headers['Cache-Control'] = 'no-store';
        $r->headers['Referrer-Policy'] = 'no-referrer';
        $r->headers['X-Robots-Tag'] = 'noindex';
        // El formulario redirige al checkout de Mercado Pago: form-action debe permitirlo o el navegador no hace nada.
        $r->headers['Content-Security-Policy'] = "default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self' 'unsafe-eval'; frame-ancestors 'none'; "
            . "form-action 'self' https://*.mercadopago.com.mx https://*.mercadopago.com https://*.mercadolibre.com https://*.mercadolibre.com.mx; base-uri 'self'";
        return $r;
    }

    public function show(Request $r, string $token): Response
    {
        $this->limit($r);
        $l = $this->svc()->link($token);
        if (!$l) {
            return $this->page('pay/show', ['l' => null], 404);
        }
        $orgId = (int) $l['organization_id'];
        $mp = app()->make(IntegrationService::class)->enabled($orgId, 'mercadopago');
        return $this->page('pay/show', ['l' => $l, 'token' => $token, 'mp' => $mp, 'error' => null,
            'options' => $this->svc()->options($orgId, (int) $l['member_id']), 'current' => $this->svc()->current($orgId, (int) $l['member_id'])]);
    }

    public function choose(Request $r, string $token): Response
    {
        $this->limit($r);
        if (!hash_equals(self::sig($token), (string) $r->input('k'))) {
            throw new HttpException(419, 'El formulario caducó; vuelve a abrir la liga.');
        }
        try {
            return redirect($this->svc()->checkout($token, (int) $r->input('plan_id')));
        } catch (\DomainException $e) {
            $l = $this->svc()->link($token) ?? throw new HttpException(404);
            $orgId = (int) $l['organization_id'];
            return $this->page('pay/show', ['l' => $l, 'token' => $token, 'mp' => app()->make(IntegrationService::class)->enabled($orgId, 'mercadopago'),
                'error' => $e->getMessage(), 'options' => $this->svc()->options($orgId, (int) $l['member_id']),
                'current' => $this->svc()->current($orgId, (int) $l['member_id'])], 422);
        }
    }

    public function result(Request $r, string $token): Response
    {
        $this->limit($r);
        $l = $this->svc()->link($token) ?? throw new HttpException(404);
        $c = $this->svc()->checkoutByRef((string) $r->input('ref'));
        if ($c && (int) $c['payment_link_id'] !== (int) $l['id']) {
            $c = null;
        }
        return $this->page('pay/result', ['l' => $l, 'c' => $c, 'token' => $token, 'mpStatus' => (string) $r->input('status', $r->input('collection_status', ''))]);
    }
}

/** Avisos de Mercado Pago y de Meta. Cada empresa tiene su propia URL (llave aleatoria). */
final class WebhookController extends Controller
{
    public function mercadopago(Request $r, string $key): Response
    {
        $res = app()->make(OnlinePaymentService::class)->notification($key, $r->query, $r->body, $r->header('X-Signature'), $r->header('X-Request-Id'));
        return Response::json(['ok' => $res['status'] < 300, 'note' => $res['note']], $res['status']);
    }

    /** Verificación de la URL al configurarla en Meta (hub.challenge). */
    public function whatsappVerify(Request $r, string $key): Response
    {
        $ints = app()->make(IntegrationService::class);
        $org = $ints->byWebhookKey('whatsapp', $key) ?? throw new HttpException(404);
        $cfg = $ints->get($org, 'whatsapp');
        $mode = (string) ($r->query['hub_mode'] ?? $r->query['hub.mode'] ?? '');
        $token = (string) ($r->query['hub_verify_token'] ?? $r->query['hub.verify_token'] ?? '');
        if ($mode === 'subscribe' && $token !== '' && hash_equals((string) ($cfg['settings']['verify_token'] ?? ''), $token)) {
            return new Response((string) ($r->query['hub_challenge'] ?? $r->query['hub.challenge'] ?? ''), 200, ['Content-Type' => 'text/plain']);
        }
        throw new HttpException(403);
    }

    public function whatsapp(Request $r, string $key): Response
    {
        $ints = app()->make(IntegrationService::class);
        $org = $ints->byWebhookKey('whatsapp', $key);
        $counts = ['msgs' => 0, 'statuses' => 0];
        foreach ($r->body['entry'] ?? [] as $e) {
            foreach ($e['changes'] ?? [] as $c) {
                $counts['msgs'] += count($c['value']['messages'] ?? []);
                $counts['statuses'] += count($c['value']['statuses'] ?? []);
            }
        }
        if (!$org) {
            self::waLog('org=? 404', $counts);
            throw new HttpException(404);
        }
        $secret = (string) ($ints->get($org, 'whatsapp')['secrets']['app_secret'] ?? '');
        if (!WhatsApp::validSignature($secret, $r->header('X-Hub-Signature-256'), $r->raw())) {
            self::waLog("org=$org 401 firma inválida", $counts);
            return Response::json(['ok' => false], 401);
        }
        try {
            $n = app()->make(MessageService::class)->applyStatuses($org, $r->body);
            $inbox = app()->make(\App\Domain\Messaging\InboxService::class);
            $n += $inbox->applyStatuses($org, $r->body);
            $received = $inbox->ingest($org, $r->body);
        } catch (\Throwable $e) {
            self::waLog("org=$org 500 " . get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300), $counts);
            throw $e;
        }
        if ($received > 0) {
            try {
                app()->make(\App\Domain\Notifications\PushService::class)->notifyInbox($org, $inbox->touchedChats);
            } catch (\Throwable $e) {
                app()->log('Aviso de mensaje nuevo: ' . $e->getMessage()); // el mensaje ya quedó guardado
            }
        }
        self::waLog("org=$org 200 actualizados=$n nuevos=$received", $counts);
        return Response::json(['ok' => true, 'updated' => $n, 'received' => $received]);
    }

    /** Bitácora mínima del webhook de WhatsApp (sin contenido de mensajes). */
    private static function waLog(string $what, array $counts): void
    {
        $file = app()->basePath . '/storage/logs/whatsapp-webhook.log';
        if (is_file($file) && filesize($file) > 1_000_000) {
            @rename($file, $file . '.1');
        }
        @file_put_contents($file, gmdate('Y-m-d H:i:s') . " UTC $what mensajes={$counts['msgs']} estados={$counts['statuses']}\n", FILE_APPEND | LOCK_EX);
    }
}
