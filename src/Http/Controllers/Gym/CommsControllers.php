<?php
declare(strict_types=1);

namespace App\Http\Controllers\Gym;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Domain\Integrations\IntegrationService;
use App\Domain\Messaging\MessageService;
use App\Domain\Messaging\WhatsApp;
use App\Domain\Payments\MercadoPago;
use App\Domain\Payments\OnlinePaymentService;

/** Configuración de WhatsApp Business y Mercado Pago de la empresa. */
final class IntegrationController extends GymController
{
    private function ints(): IntegrationService
    {
        return $this->service(IntegrationService::class);
    }

    public function index(Request $r): Response
    {
        $org = tenant()->id();
        $msg = $this->service(MessageService::class);
        return view('gym/settings_integrations', ['wa' => $this->ints()->get($org, 'whatsapp'), 'mp' => $this->ints()->get($org, 'mercadopago'),
            'templates' => $msg->templates($org), 'rules' => $msg->rules($org), 'tests' => $msg->recentTests($org),
            'onlinePlans' => $this->t()->all("SELECT name, price FROM membership_plans WHERE organization_id = :org AND status = 'active' AND online_sale = 1 ORDER BY price")]);
    }

    public function saveMercadoPago(Request $r): Response
    {
        $d = $this->validate($r, ['enabled' => 'nullable|in:1', 'test_mode' => 'nullable|in:1', 'access_token' => 'nullable|max:200|regex:/^[A-Za-z0-9_-]+$/', 'webhook_secret' => 'nullable|max:200|regex:/^[A-Za-z0-9_-]+$/']);
        $current = $this->ints()->get(tenant()->id(), 'mercadopago');
        $token = $d['access_token'] ?: ($current['secrets']['access_token'] ?? '');
        if (!empty($d['enabled']) && !$token) {
            throw new \DomainException('Captura el Access Token de producción para activar los pagos en línea.');
        }
        $test = !empty($d['test_mode']) || str_starts_with($token, 'TEST-');
        if ($test) {
            flash('warning', 'Modo de prueba activo: los pagos no son reales. Paga con una cuenta compradora de prueba de Mercado Pago.');
        }
        $this->ints()->save(tenant()->id(), 'mercadopago', !empty($d['enabled']), ['mode' => $test ? 'test' : 'production'],
            ['access_token' => $d['access_token'], 'webhook_secret' => $d['webhook_secret']]);
        return $this->test('mercadopago', 'Mercado Pago guardado.');
    }

    public function saveWhatsApp(Request $r): Response
    {
        $d = $this->validate($r, ['enabled' => 'nullable|in:1', 'phone_number_id' => 'nullable|max:30|regex:/^\d+$/', 'waba_id' => 'nullable|max:30|regex:/^\d+$/',
            'access_token' => 'nullable|max:500|regex:/^[A-Za-z0-9_-]+$/', 'app_secret' => 'nullable|max:100|regex:/^[A-Za-z0-9]+$/']);
        $current = $this->ints()->get(tenant()->id(), 'whatsapp');
        if (!empty($d['enabled']) && (!($d['access_token'] ?: ($current['secrets']['access_token'] ?? '')) || !$d['phone_number_id'])) {
            throw new \DomainException('Para activar WhatsApp captura el identificador del número y el token de acceso.');
        }
        $settings = ['phone_number_id' => $d['phone_number_id'], 'waba_id' => $d['waba_id'],
            'verify_token' => $current['settings']['verify_token'] ?? bin2hex(random_bytes(12))];
        $this->ints()->save(tenant()->id(), 'whatsapp', !empty($d['enabled']), $settings, ['access_token' => $d['access_token'], 'app_secret' => $d['app_secret']]);
        return $this->test('whatsapp', 'WhatsApp guardado.');
    }

    /** Prueba la conexión con las credenciales guardadas y deja el resultado a la vista. */
    private function test(string $provider, string $saved): Response
    {
        $org = tenant()->id();
        $cfg = $this->ints()->get($org, $provider);
        if (empty($cfg['secrets']['access_token'])) {
            flash('success', $saved);
            return redirect('/app/settings/integrations');
        }
        $res = $provider === 'mercadopago'
            ? $this->service(MercadoPago::class)->test($cfg['secrets']['access_token'])
            : $this->service(WhatsApp::class)->test($cfg['secrets']['access_token'], (string) ($cfg['settings']['phone_number_id'] ?? ''));
        $this->ints()->markResult($org, $provider, $res['ok'], $res['error']);
        $res['ok'] ? flash('success', $saved . ' Conexión verificada' . (($res['account'] ?? $res['phone'] ?? null) ? ': ' . ($res['account'] ?? $res['phone']) : '') . '.')
            : flash('error', $saved . ' Pero la prueba de conexión falló: ' . $res['error']);
        return redirect('/app/settings/integrations');
    }

    /**
     * Envía un mensaje de prueba real a un celular: la plantilla «hello_world» que Meta crea en toda cuenta
     * (ya aprobada, en inglés) o una plantilla configurada, con datos de ejemplo.
     */
    public function sendTest(Request $r): Response
    {
        $d = $this->validate($r, ['test_phone' => 'required|phone', 'test_template' => 'required|max:40']);
        $org = tenant()->id();
        $cfg = $this->ints()->get($org, 'whatsapp');
        if (empty($cfg['secrets']['access_token']) || empty($cfg['settings']['phone_number_id'])) {
            throw new \DomainException('Primero guarda el identificador del número y el token de WhatsApp.');
        }
        $to = WhatsApp::normalize($d['test_phone']) ?? throw new \DomainException('Celular no válido.');
        $key = $d['test_template'];
        if ($key === 'hello_world') {
            [$name, $lang, $params, $button] = ['hello_world', 'en_US', [], null];
        } else {
            $tpl = $this->service(MessageService::class)->templates($org)[$key] ?? throw new HttpException(422);
            if (empty($tpl['meta_name'])) {
                throw new \DomainException("Escribe primero el nombre en Meta de «{$tpl['name']}».");
            }
            $gym = (string) tenant()->organization()['name'];
            $sample = ['nombre' => 'Prueba', 'gimnasio' => $gym, 'plan' => 'Mensual', 'fecha de vencimiento' => local_date(today_local()), 'importe' => '$500.00',
                'folio' => 'PRUEBA', 'vigencia' => local_date(today_local()), 'clase' => 'CrossFit', 'fecha y hora' => local_date(today_local()) . ' 07:00', 'hora' => '07:00'];
            [$name, $lang, $params, $button] = [$tpl['meta_name'], $tpl['language'] ?: 'es_MX', array_map(fn ($v) => $sample[$v] ?? $v, $tpl['vars']), $tpl['button'] ? 'prueba' : null];
        }
        $res = $this->service(WhatsApp::class)->sendTemplate($cfg['secrets']['access_token'], (string) $cfg['settings']['phone_number_id'], $to, $name, $lang, $params, $button);
        app()->audit()->log('whatsapp.test_sent', 'integration', null, null, ['to' => substr($to, 0, 4) . '…' . substr($to, -4), 'template' => $name, 'ok' => $res['ok']]);
        $this->service(MessageService::class)->recordTest($org, $to, $name, $res['ok'] ? $res['id'] : null, $res['ok'] ? null : $res['error']);
        $res['ok'] ? flash('success', "Mensaje de prueba enviado a {$d['test_phone']} con la plantilla «{$name}». Revisa ese WhatsApp en unos segundos; abajo verás si Meta lo entregó.")
            : flash('error', 'Meta no envió el mensaje de prueba: ' . $res['error']);
        return redirect('/app/settings/integrations#prueba-wa');
    }

    public function retest(Request $r): Response
    {
        $p = (string) $r->input('provider');
        if (!in_array($p, IntegrationService::PROVIDERS, true)) {
            throw new HttpException(422);
        }
        return $this->test($p, '');
    }

    public function templates(Request $r): Response
    {
        $org = tenant()->id();
        $msg = $this->service(MessageService::class);
        foreach (array_keys(MessageService::TEMPLATES) as $key) {
            $t = (array) ($r->input('t')[$key] ?? []);
            $msg->saveTemplate($org, $key, (string) ($t['meta_name'] ?? ''), (string) ($t['language'] ?? 'es_MX') ?: 'es_MX', !empty($t['enabled']));
        }
        $msg->saveRules($org, (array) $r->input('rules'));
        flash('success', 'Plantillas y reglas de envío guardadas.');
        return redirect('/app/settings/integrations#plantillas');
    }
}

/** Registro de mensajes, liga de pago y consentimiento desde el expediente del socio. */
final class MessageController extends GymController
{
    public function index(Request $r): Response
    {
        $w = ['m.organization_id = :org'];
        $p = [];
        if (($s = (string) $r->input('status')) && isset(MessageService::STATUS[$s])) {
            $w[] = 'm.status = :s';
            $p['s'] = $s;
        }
        if (($k = (string) $r->input('template')) && isset(MessageService::TEMPLATES[$k])) {
            $w[] = 'm.template_key = :k';
            $p['k'] = $k;
        }
        if ($member = (int) $r->input('member')) {
            $w[] = 'm.member_id = :mem';
            $p['mem'] = $member;
        }
        $rows = $this->t()->all('SELECT m.*, CONCAT(mb.first_name, \' \', mb.last_name) AS member_name, mb.member_number FROM messages m
            LEFT JOIN members mb ON mb.id = m.member_id WHERE ' . implode(' AND ', $w) . ' ORDER BY m.id DESC LIMIT 300', $p);
        $counts = array_column($this->t()->all('SELECT status, COUNT(*) n FROM messages WHERE organization_id = :org AND created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 DAY) GROUP BY status'), 'n', 'status');
        return view('gym/messages/index', ['rows' => $rows, 'counts' => $counts, 'f' => ['status' => $s, 'template' => $k, 'member' => $member],
            'enabled' => $this->service(IntegrationService::class)->enabled(tenant()->id(), 'whatsapp')]);
    }

    public function retry(Request $r, int $id): Response
    {
        $this->service(MessageService::class)->retry(tenant()->id(), $id);
        flash('success', 'El mensaje se reintentará en el próximo envío.');
        return back('/app/messages');
    }

    public function cancel(Request $r, int $id): Response
    {
        $this->service(MessageService::class)->cancel(tenant()->id(), $id, 'Cancelado por ' . auth()->user()['name']);
        flash('success', 'Mensaje cancelado.');
        return back('/app/messages');
    }

    /** Genera (o reutiliza) la liga de pago del socio para compartirla. */
    public function payLink(Request $r, int $id): Response
    {
        $this->t()->findOrFail('members', $id);
        $token = $this->service(OnlinePaymentService::class)->linkFor(tenant()->id(), $id, 'staff');
        app()->audit()->log('payment_link.created', 'member', $id, null, ['source' => 'staff']);
        session()->flash('pay_link', OnlinePaymentService::url($token));
        return redirect("/app/members/$id?tab=cuentas");
    }

    /** Envía ahora un aviso de WhatsApp elegido en la ficha del socio (queda registrado en Mensajes). */
    public function sendNotice(Request $r, int $id): Response
    {
        $d = $this->validate($r, ['key' => 'required|in:' . implode(',', MessageService::MANUAL)]);
        $member = $this->t()->findOrFail('members', $id);
        $org = tenant()->id();
        $pay = $this->service(OnlinePaymentService::class);
        $res = $this->service(MessageService::class)->sendManual($org, $id, $d['key'], fn (int $o, int $m) => $pay->linkFor($o, $m, 'recordatorio'));
        $name = MessageService::TEMPLATES[$d['key']][0];
        app()->audit()->log('message.manual_sent', 'member', $id, null, ['template' => $d['key'], 'message_id' => $res['id'], 'status' => $res['status']]);
        if ($res['status'] === 'sent') {
            flash('success', "«{$name}» enviado por WhatsApp a {$member['first_name']} (+{$res['to_phone']}). Puedes seguir si se entregó en Mensajes.");
        } else {
            flash('error', "No se envió «{$name}»: " . ($res['error'] ?: $res['cancel_reason'] ?: 'Meta no respondió.') . ' Quedó registrado en Mensajes para reintentarlo.');
        }
        return redirect("/app/members/$id");
    }

    public function consent(Request $r, int $id): Response
    {
        $d = $this->validate($r, ['opt_in' => 'nullable|in:1', 'prefs' => 'nullable|array']);
        $this->t()->findOrFail('members', $id);
        $this->service(MessageService::class)->setConsent(tenant()->id(), $id, !empty($d['opt_in']), 'recepción', (array) $d['prefs']);
        flash('success', 'Preferencias de comunicación guardadas.');
        return redirect("/app/members/$id");
    }
}
