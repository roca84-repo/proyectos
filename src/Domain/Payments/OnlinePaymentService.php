<?php
declare(strict_types=1);

namespace App\Domain\Payments;

use App\Core\Database;
use App\Core\HttpException;
use App\Domain\Billing\BillingService;
use App\Domain\Identity\Auth;
use App\Domain\Integrations\IntegrationService;
use App\Domain\Memberships\MembershipService;
use App\Domain\Messaging\MessageService;
use App\Domain\Tenancy\TenantContext;

/**
 * Cobro en línea con Mercado Pago a partir de la liga personal del socio.
 * 1) El socio abre /pagar/{token}, elige un plan marcado «venta en línea» y se crea una preferencia de Checkout Pro.
 * 2) Mercado Pago avisa al webhook; se consulta el pago en su API (única fuente de verdad).
 * 3) Si está aprobado y el importe coincide: se renueva o vende la membresía y se registra el cobro (canal en línea), una sola vez.
 */
final class OnlinePaymentService
{
    public const LINK_DAYS = 15;

    public function __construct(private Database $db, private IntegrationService $integrations, private MercadoPago $mp, private MessageService $messages)
    {
    }

    // ---------- Liga del socio ----------

    /** Liga vigente del socio (la reutiliza si le quedan al menos 3 días) o una nueva. @return string token */
    public function linkFor(int $orgId, int $memberId, string $source): string
    {
        $existing = $this->db->one("SELECT token FROM payment_links WHERE organization_id = ? AND member_id = ? AND status = 'active'
            AND expires_at > ? ORDER BY id DESC LIMIT 1", [$orgId, $memberId, gmdate('Y-m-d H:i:s', time() + 3 * 86400)]);
        if ($existing) {
            return $existing['token'];
        }
        $this->db->one('SELECT id FROM members WHERE id = ? AND organization_id = ?', [$memberId, $orgId]) ?? throw new HttpException(404);
        $token = bin2hex(random_bytes(20));
        $this->db->insert('payment_links', ['organization_id' => $orgId, 'member_id' => $memberId, 'token' => $token, 'status' => 'active',
            'expires_at' => gmdate('Y-m-d H:i:s', time() + self::LINK_DAYS * 86400), 'source' => mb_substr($source, 0, 20), 'created_by' => auth()->id(),
            'created_at' => Database::now()]);
        return $token;
    }

    public static function url(string $token): string
    {
        return url('/pagar/' . $token);
    }

    /** Liga válida con su empresa y socio, o null. */
    public function link(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{40}$/', $token)) {
            return null;
        }
        $l = $this->db->one('SELECT * FROM payment_links WHERE token = ?', [$token]);
        if (!$l) {
            return null;
        }
        $org = $this->db->one('SELECT * FROM organizations WHERE id = ?', [$l['organization_id']]);
        $member = $this->db->one('SELECT * FROM members WHERE id = ? AND organization_id = ?', [$l['member_id'], $l['organization_id']]);
        if (!$org || $org['status'] !== 'active' || !$member || in_array($member['status'], ['dropped', 'suspended'], true)) {
            return null;
        }
        $l['expired'] = $l['status'] !== 'active' || strtotime($l['expires_at'] . ' UTC') < time();
        return $l + ['org' => $org, 'member' => $member];
    }

    /** Planes que se ofrecen en línea; el plan actual del socio va primero. */
    public function options(int $orgId, int $memberId): array
    {
        $current = $this->current($orgId, $memberId);
        $plans = $this->db->all("SELECT * FROM membership_plans WHERE organization_id = ? AND status = 'active' AND online_sale = 1 AND price > 0 ORDER BY price", [$orgId]);
        usort($plans, fn ($a, $b) => (($b['id'] == ($current['membership_plan_id'] ?? 0)) <=> ($a['id'] == ($current['membership_plan_id'] ?? 0))) ?: ((float) $a['price'] <=> (float) $b['price']));
        return array_map(fn ($p) => $p + ['current' => $current && (int) $p['id'] === (int) $current['membership_plan_id']], $plans);
    }

    /** Membresía más reciente del socio (activa, congelada o vencida). */
    public function current(int $orgId, int $memberId): ?array
    {
        return $this->db->one("SELECT mm.*, p.name AS plan FROM member_memberships mm JOIN membership_plans p ON p.id = mm.membership_plan_id
            WHERE mm.organization_id = ? AND mm.member_id = ? AND mm.status IN ('active','frozen','expired') ORDER BY COALESCE(mm.ends_on, '9999-12-31') DESC, mm.id DESC LIMIT 1",
            [$orgId, $memberId]);
    }

    // ---------- Pago ----------

    /** Crea la preferencia para el plan elegido. @return string URL de Mercado Pago */
    public function checkout(string $token, int $planId): string
    {
        $l = $this->link($token) ?? throw new HttpException(404);
        if ($l['expired']) {
            throw new \DomainException('Esta liga ya venció. Pide una nueva a tu gimnasio.');
        }
        $orgId = (int) $l['organization_id'];
        $cfg = $this->integrations->get($orgId, 'mercadopago');
        if (!$cfg['enabled']) {
            throw new \DomainException('Este gimnasio aún no recibe pagos en línea. Paga en recepción.');
        }
        $plan = null;
        foreach ($this->options($orgId, (int) $l['member_id']) as $p) {
            if ((int) $p['id'] === $planId) {
                $plan = $p;
            }
        }
        if (!$plan) {
            throw new \DomainException('Ese plan no está disponible en línea.');
        }
        $ref = bin2hex(random_bytes(16));
        $id = $this->db->insert('online_checkouts', ['organization_id' => $orgId, 'payment_link_id' => $l['id'], 'member_id' => $l['member_id'],
            'membership_plan_id' => $plan['id'], 'amount' => $plan['price'], 'external_reference' => $ref, 'status' => 'pending', 'created_at' => Database::now()]);
        $base = rtrim(url('/'), '/');
        $res = $this->mp->createPreference($cfg['secrets']['access_token'], [
            'test' => ($cfg['settings']['mode'] ?? '') === 'test',
            'title' => "{$plan['name']} · {$l['org']['name']}", 'amount' => (float) $plan['price'], 'reference' => $ref,
            'notification_url' => $base . '/webhooks/mercadopago/' . $cfg['webhook_key'], 'back_url' => $base . '/pagar/' . $token . '/resultado?ref=' . $ref,
            'payer_email' => $l['member']['email'] ?: null, 'descriptor' => $l['org']['name'],
            'expires_at' => (new \DateTimeImmutable('+2 days'))->format('Y-m-d\TH:i:s.vP'),
        ]);
        if (!$res['ok']) {
            $this->db->update('online_checkouts', ['status' => 'cancelled', 'result_note' => mb_substr((string) $res['error'], 0, 255), 'updated_at' => Database::now()], ['id' => $id]);
            $this->integrations->markResult($orgId, 'mercadopago', false, $res['error']);
            throw new \DomainException('No pudimos abrir Mercado Pago en este momento. Intenta de nuevo en unos minutos o paga en recepción.');
        }
        $this->db->update('online_checkouts', ['preference_id' => $res['id'], 'init_point' => $res['init_point'], 'updated_at' => Database::now()], ['id' => $id]);
        return $res['init_point'];
    }

    public function checkoutByRef(string $ref): ?array
    {
        return preg_match('/^[a-f0-9]{32}$/', $ref) ? $this->db->one('SELECT c.*, p.name AS plan FROM online_checkouts c JOIN membership_plans p ON p.id = c.membership_plan_id
            WHERE c.external_reference = ?', [$ref]) : null;
    }

    /**
     * Aviso de Mercado Pago. Valida la firma (si la empresa configuró la clave secreta), consulta el pago y lo aplica.
     * @return array{status:int, note:string}
     */
    public function notification(string $webhookKey, array $query, array $body, string $xSignature, string $xRequestId): array
    {
        $orgId = $this->integrations->byWebhookKey('mercadopago', $webhookKey);
        if (!$orgId) {
            return ['status' => 404, 'note' => 'Llave desconocida'];
        }
        $cfg = $this->integrations->get($orgId, 'mercadopago');
        $type = (string) ($query['type'] ?? $body['type'] ?? $query['topic'] ?? '');
        $dataId = (string) ($query['data.id'] ?? $query['data_id'] ?? $body['data']['id'] ?? $query['id'] ?? '');
        $secret = (string) ($cfg['secrets']['webhook_secret'] ?? '');
        if ($secret !== '' && !MercadoPago::validSignature($secret, $xSignature, $xRequestId, $dataId)) {
            app()->log("Mercado Pago: firma inválida en el aviso de la empresa $orgId");
            return ['status' => 401, 'note' => 'Firma inválida'];
        }
        if ($type !== 'payment' || $dataId === '' || empty($cfg['secrets']['access_token'])) {
            return ['status' => 200, 'note' => 'Ignorado'];
        }
        $pay = $this->mp->payment($cfg['secrets']['access_token'], $dataId);
        if (!$pay) {
            return ['status' => 500, 'note' => 'No se pudo consultar el pago'];  // Mercado Pago reintenta
        }
        return ['status' => 200, 'note' => $this->apply($orgId, $pay)];
    }

    /** Aplica el estado de un pago de Mercado Pago a su intento de cobro. Idempotente. */
    public function apply(int $orgId, array $pay): string
    {
        $ref = (string) ($pay['external_reference'] ?? '');
        $mpId = (string) ($pay['id'] ?? '');
        $c = $this->checkoutByRef($ref);
        if (!$c || (int) $c['organization_id'] !== $orgId || $mpId === '') {
            return 'Referencia ajena';
        }
        $status = (string) ($pay['status'] ?? '');
        return $this->db->transaction(function () use ($c, $pay, $mpId, $status, $orgId) {
            $c = $this->db->one('SELECT c.*, p.name AS plan FROM online_checkouts c JOIN membership_plans p ON p.id = c.membership_plan_id WHERE c.id = ? FOR UPDATE', [$c['id']]);
            $base = ['mp_payment_id' => $mpId, 'mp_status' => mb_substr($status, 0, 30), 'mp_status_detail' => mb_substr((string) ($pay['status_detail'] ?? ''), 0, 80), 'updated_at' => Database::now()];
            if ($c['payment_id']) {
                if (in_array($status, ['refunded', 'charged_back'], true) && $c['status'] !== 'refunded') {
                    $this->db->update('online_checkouts', ['status' => 'refunded', 'result_note' => 'Mercado Pago reporta devolución o contracargo: revisa y reversa el pago.'] + $base, ['id' => $c['id']]);
                    app()->audit()->log('online_payment.refunded', 'payment', (int) $c['payment_id'], null, ['mp_payment' => $mpId, 'status' => $status], $orgId, origin: 'webhook');
                    return 'Devolución registrada para revisión';
                }
                return 'Ya aplicado';
            }
            if ($status !== 'approved') {
                $map = ['rejected' => 'rejected', 'cancelled' => 'cancelled', 'refunded' => 'refunded', 'charged_back' => 'refunded'];
                $this->db->update('online_checkouts', ['status' => $map[$status] ?? 'pending'] + $base, ['id' => $c['id']]);
                return 'Estado ' . $status;
            }
            $amount = round((float) ($pay['transaction_amount'] ?? 0), 2);
            if (abs($amount - (float) $c['amount']) > 0.009 || strtoupper((string) ($pay['currency_id'] ?? 'MXN')) !== 'MXN') {
                $this->db->update('online_checkouts', ['status' => 'review', 'result_note' => "Importe de Mercado Pago ($amount) distinto al esperado ({$c['amount']})."] + $base, ['id' => $c['id']]);
                app()->audit()->log('online_payment.amount_mismatch', 'online_checkout', (int) $c['id'], null, ['mp' => $amount, 'expected' => $c['amount']], $orgId, origin: 'webhook');
                return 'Importe distinto: requiere revisión';
            }
            $result = $this->asSystem($orgId, (int) $c['member_id'], fn () => $this->register($orgId, $c, $mpId, $amount));
            $this->db->update('online_checkouts', ['status' => 'approved', 'payment_id' => $result['payment_id'], 'result_note' => $result['note']] + $base, ['id' => $c['id']]);
            $this->db->update('payment_links', ['status' => 'paid', 'used_at' => Database::now()], ['id' => $c['payment_link_id']]);
            $this->messages->onPayment($orgId, (int) $c['member_id'], $result['payment_id']);
            return 'Pago aplicado';
        });
    }

    /** Renueva o vende la membresía elegida y registra el cobro en línea aplicado a ese cargo. */
    private function register(int $orgId, array $c, string $mpId, float $amount): array
    {
        $memberships = app()->make(MembershipService::class);
        $billing = app()->make(BillingService::class);
        $planId = (int) $c['membership_plan_id'];
        $cur = $this->current($orgId, (int) $c['member_id']);
        $receivable = null;
        $note = '';
        try {
            if ($cur && (int) $cur['membership_plan_id'] === $planId && in_array($cur['status'], ['active', 'expired'], true)) {
                $receivable = $memberships->renew((int) $cur['id']);
                $note = 'Renovación del plan actual';
            } else {
                $today = today_local();
                $start = $cur && $cur['status'] === 'active' && $cur['ends_on'] && $cur['ends_on'] >= $today
                    ? (new \DateTimeImmutable($cur['ends_on']))->modify('+1 day')->format('Y-m-d') : $today;
                $receivable = $memberships->sell((int) $c['member_id'], $planId, $start)['receivable_id'];
                $note = $start > $today ? 'Plan nuevo; inicia el ' . local_date($start) : 'Plan nuevo desde hoy';
            }
        } catch (\DomainException $e) {
            // El cobro nunca se pierde: queda como anticipo del socio y el personal lo aplica.
            $note = 'Quedó como anticipo: ' . $e->getMessage();
        }
        $method = $this->onlineMethod($orgId);
        $res = $billing->payOnline((int) $c['member_id'], (int) tenant()->branchId(), $amount, $method, 'Mercado Pago ' . $mpId,
            $receivable ? [$receivable] : [], 'mp-' . $mpId, 'Pago en línea · ' . $c['plan']);
        return ['payment_id' => $res['payment_id'], 'note' => $note];
    }

    /** Método de pago «Mercado Pago» (tipo en línea); no aparece en la pantalla de cobro de recepción. */
    public function onlineMethod(int $orgId): int
    {
        $id = $this->db->value("SELECT id FROM payment_methods WHERE organization_id = ? AND kind = 'online' ORDER BY id LIMIT 1", [$orgId]);
        if ($id) {
            return (int) $id;
        }
        return $this->db->insert('payment_methods', ['organization_id' => $orgId, 'name' => 'Mercado Pago (en línea)', 'kind' => 'online',
            'requires_reference' => 0, 'is_active' => 0, 'sort_order' => 99]);
    }

    /**
     * Ejecuta como el propietario de la empresa, en la sucursal del socio (webhook sin sesión).
     * Restaura el contexto anterior al terminar.
     */
    private function asSystem(int $orgId, int $memberId, callable $fn): mixed
    {
        $ctx = app()->make(TenantContext::class);
        $auth = app()->make(Auth::class);
        $hadTenant = $ctx->has();
        $prevUser = $auth->user();
        $org = $this->db->one('SELECT * FROM organizations WHERE id = ?', [$orgId]);
        $branch = (int) $this->db->value('SELECT branch_id FROM members WHERE id = ?', [$memberId]);
        $owner = $this->db->one("SELECT u.* FROM users u JOIN role_user ru ON ru.user_id = u.id JOIN roles r ON r.id = ru.role_id
            WHERE u.organization_id = ? AND r.`key` = 'owner' ORDER BY u.status = 'active' DESC, u.id LIMIT 1", [$orgId])
            ?? throw new \RuntimeException("La empresa $orgId no tiene propietario");
        $ctx->set($org, [$branch], true, $branch);
        $auth->actingAs($owner);
        try {
            return $fn();
        } finally {
            $auth->actingAs($prevUser);
            if (!$hadTenant) {
                $ctx->clear();
            }
        }
    }
}
