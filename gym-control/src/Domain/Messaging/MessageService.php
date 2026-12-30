<?php
declare(strict_types=1);

namespace App\Domain\Messaging;

use App\Core\Database;
use App\Domain\Integrations\IntegrationService;

/**
 * Comunicaciones por WhatsApp: plantillas por empresa, consentimiento y preferencias del socio,
 * registro de cada mensaje con estado, reintentos, y cancelación de recordatorios de pago cuando el socio paga.
 *
 * Los mensajes se encolan (tabla messages) y los envía la tarea programada. Un dedupe_key por evento evita repetir avisos.
 * Este servicio trabaja con el id de empresa explícito: también corre desde el cron y los webhooks, sin sesión.
 */
final class MessageService
{
    /** key => [nombre, categoría de preferencia, variables del cuerpo, texto sugerido para Meta, lleva botón de pago] */
    public const TEMPLATES = [
        'welcome' => ['Bienvenida', 'general', ['nombre', 'gimnasio'],
            '¡Hola {{1}}! Te damos la bienvenida a {{2}}. Por aquí te avisaremos sobre tu membresía y tus pagos.', false],
        'expiry_reminder' => ['Recordatorio de vencimiento', 'billing', ['nombre', 'plan', 'fecha de vencimiento', 'gimnasio'],
            'Hola {{1}}, tu membresía {{2}} vence el {{3}}. En {{4}} te esperamos: toca «Pagar» para renovarla en línea.', true],
        'membership_expired' => ['Membresía vencida', 'billing', ['nombre', 'plan', 'fecha de vencimiento', 'gimnasio'],
            'Hola {{1}}, tu membresía {{2}} venció el {{3}}. En {{4}} te esperamos: renueva en línea con el botón «Pagar».', true],
        'payment_confirmation' => ['Confirmación de pago', 'billing', ['nombre', 'importe', 'folio', 'vigencia'],
            'Gracias {{1}}, recibimos tu pago de {{2}} (folio {{3}}). Tu membresía está vigente hasta el {{4}}. ¡Gracias por entrenar con nosotros!', false],
        'booking_confirmation' => ['Confirmación de reserva', 'classes', ['nombre', 'clase', 'fecha y hora'],
            'Hola {{1}}, tu lugar en {{2}} quedó reservado para el {{3}}. Si no puedes asistir, cancela desde tu app.', false],
        'class_reminder' => ['Recordatorio de clase', 'classes', ['nombre', 'clase', 'hora'],
            'Hola {{1}}, te recordamos tu clase de {{2}} hoy a las {{3}}. ¡Te esperamos!', false],
        'recovery' => ['Recuperación', 'marketing', ['nombre', 'gimnasio'],
            'Hola {{1}}, te extrañamos en {{2}}. Vuelve a entrenar: renueva en línea con el botón «Pagar».', true],
        'birthday' => ['Cumpleaños', 'marketing', ['nombre', 'gimnasio'],
            '¡Feliz cumpleaños, {{1}}! Todo el equipo de {{2}} te desea un gran año.', false],
    ];
    /** Texto sugerido cuando el gimnasio no usa la liga de pago: el socio pasa a Administración. */
    public const NO_LINK_BODIES = [
        'expiry_reminder' => 'Hola {{1}}, tu membresía {{2}} vence el {{3}}. Para renovarla, pasa a Administración de {{4}}. ¡Te esperamos!',
        'membership_expired' => 'Hola {{1}}, te informamos que tu membresía {{2}} venció el {{3}}. Para renovarla, pasa a Administración de {{4}}. ¡Te esperamos!',
        'recovery' => 'Hola {{1}}, te extrañamos en {{2}}. Vuelve a entrenar: pasa a Administración y reactiva tu membresía.',
    ];
    public const CATEGORIES = ['billing' => 'Pagos y vencimientos', 'classes' => 'Reservas y clases', 'marketing' => 'Promociones y felicitaciones', 'general' => 'Avisos generales'];
    public const DEFAULT_RULES = ['expiry_days' => [3, 0], 'expired_days' => 1, 'class_hours' => 2, 'window_from' => 9, 'window_to' => 20, 'birthday' => true, 'pay_link' => true];
    public const STATUS = ['queued' => 'En cola', 'sending' => 'Enviando', 'sent' => 'Enviado', 'delivered' => 'Entregado', 'read' => 'Leído', 'failed' => 'Falló', 'cancelled' => 'Cancelado'];
    private const MAX_ATTEMPTS = 4;

    public function __construct(private Database $db, private IntegrationService $integrations, private WhatsApp $wa)
    {
    }

    // ---------- Configuración ----------

    public function rules(int $orgId): array
    {
        $s = json_decode((string) $this->db->value('SELECT settings FROM organizations WHERE id = ?', [$orgId]), true) ?: [];
        return array_merge(self::DEFAULT_RULES, array_intersect_key($s['messaging'] ?? [], self::DEFAULT_RULES));
    }

    public function saveRules(int $orgId, array $d): void
    {
        $days = array_values(array_unique(array_filter(array_map('intval', preg_split('/[\s,]+/', (string) ($d['expiry_days'] ?? ''))), fn ($n) => $n >= 0 && $n <= 30)));
        rsort($days);
        $r = ['expiry_days' => array_slice($days, 0, 4), 'expired_days' => max(0, min(30, (int) ($d['expired_days'] ?? 1))),
            'class_hours' => max(0, min(24, (int) ($d['class_hours'] ?? 2))), 'window_from' => max(0, min(23, (int) ($d['window_from'] ?? 9))),
            'window_to' => max(1, min(24, (int) ($d['window_to'] ?? 20))), 'birthday' => !empty($d['birthday']), 'pay_link' => !empty($d['pay_link'])];
        if ($r['window_to'] <= $r['window_from']) {
            throw new \DomainException('El horario de envío debe terminar después de empezar.');
        }
        $s = json_decode((string) $this->db->value('SELECT settings FROM organizations WHERE id = ?', [$orgId]), true) ?: [];
        $old = $s['messaging'] ?? null;
        $s['messaging'] = $r;
        $this->db->update('organizations', ['settings' => json_encode($s), 'updated_at' => Database::now()], ['id' => $orgId]);
        app()->audit()->log('messaging.rules_updated', 'organization', $orgId, $old, $r);
    }

    /** Plantillas de la empresa (con las sugeridas para las que aún no configura). */
    public function templates(int $orgId): array
    {
        $rows = [];
        foreach ($this->db->all('SELECT * FROM message_templates WHERE organization_id = ?', [$orgId]) as $t) {
            $rows[$t['key']] = $t;
        }
        $out = [];
        $payLink = (bool) $this->rules($orgId)['pay_link'];
        foreach (self::TEMPLATES as $key => [$name, $cat, $vars, $body, $button]) {
            if ($button && !$payLink) {
                [$body, $button] = [self::NO_LINK_BODIES[$key] ?? $body, false];
            }
            $t = $rows[$key] ?? ['meta_name' => null, 'language' => 'es_MX', 'enabled' => 0];
            $out[$key] = ['key' => $key, 'name' => $name, 'category' => $cat, 'vars' => $vars, 'body' => $body, 'button' => $button,
                'meta_name' => $t['meta_name'], 'language' => $t['language'], 'enabled' => (bool) $t['enabled'] && $t['meta_name']];
        }
        return $out;
    }

    public function saveTemplate(int $orgId, string $key, ?string $metaName, string $language, bool $enabled): void
    {
        if (!isset(self::TEMPLATES[$key])) {
            throw new \DomainException('Tipo de mensaje desconocido.');
        }
        $metaName = trim((string) $metaName) ?: null;
        if ($metaName !== null && !preg_match('/^[a-z0-9_]{1,120}$/', $metaName)) {
            throw new \DomainException('El nombre de la plantilla en Meta solo lleva minúsculas, números y guion bajo (por ejemplo: recordatorio_vencimiento).');
        }
        if (!preg_match('/^[a-z]{2}(_[A-Z]{2})?$/', $language)) {
            throw new \DomainException('Idioma inválido (por ejemplo: es_MX).');
        }
        if ($enabled && !$metaName) {
            throw new \DomainException('Escribe el nombre de la plantilla aprobada en Meta antes de activarla.');
        }
        $this->db->query('INSERT INTO message_templates (organization_id, `key`, meta_name, language, enabled, updated_at) VALUES (?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE meta_name = VALUES(meta_name), language = VALUES(language), enabled = VALUES(enabled), updated_at = VALUES(updated_at)',
            [$orgId, $key, $metaName, $language, $enabled ? 1 : 0, Database::now()]);
    }

    // ---------- Consentimiento ----------

    /** Registra o retira el consentimiento del socio y sus preferencias por categoría. */
    public function setConsent(int $orgId, int $memberId, bool $optIn, string $source, ?array $prefs = null): void
    {
        $m = $this->db->one('SELECT * FROM members WHERE id = ? AND organization_id = ?', [$memberId, $orgId]) ?? throw new \App\Core\HttpException(404);
        $upd = [];
        if ((bool) $m['whatsapp_opt_in'] !== $optIn) {
            $upd += ['whatsapp_opt_in' => $optIn ? 1 : 0, 'whatsapp_opt_in_at' => Database::now(), 'whatsapp_opt_in_source' => mb_substr($source, 0, 20)];
        }
        if ($prefs !== null) {
            $clean = [];
            foreach (array_keys(self::CATEGORIES) as $c) {
                $clean[$c] = !empty($prefs[$c]);
            }
            $upd['comm_prefs'] = json_encode($clean);
        }
        if (!$upd) {
            return;
        }
        $this->db->update('members', $upd + ['updated_at' => Database::now()], ['id' => $memberId, 'organization_id' => $orgId]);
        if (isset($upd['whatsapp_opt_in'])) {
            app()->audit()->log($optIn ? 'member.whatsapp_opt_in' : 'member.whatsapp_opt_out', 'member', $memberId, null, ['source' => $source], $orgId);
            if (!$optIn) {
                $this->cancelPending($orgId, $memberId, null, 'El socio retiró su consentimiento');
            }
        }
    }

    public static function prefs(array $member): array
    {
        $p = json_decode((string) ($member['comm_prefs'] ?? ''), true);
        return array_merge(array_fill_keys(array_keys(self::CATEGORIES), true), is_array($p) ? $p : []);
    }

    // ---------- Encolar ----------

    /**
     * Encola un mensaje si se puede mandar (WhatsApp activo, plantilla activa, consentimiento, preferencia, número válido).
     * @param array{vars:array, button?:?string, at?:int, dedupe?:string, related?:array{0:string,1:int}} $o
     * @return int|null id del mensaje, o null si no aplica (o ya estaba encolado con el mismo dedupe)
     */
    public function enqueue(int $orgId, int $memberId, string $key, array $o): ?int
    {
        if (!isset(self::TEMPLATES[$key]) || !$this->integrations->enabled($orgId, 'whatsapp')) {
            return null;
        }
        $tpl = $this->templates($orgId)[$key];
        if (!$tpl['enabled']) {
            return null;
        }
        $m = $this->db->one('SELECT * FROM members WHERE id = ? AND organization_id = ?', [$memberId, $orgId]);
        if (!$m || !(int) $m['whatsapp_opt_in'] || in_array($m['status'], ['dropped'], true) || empty(self::prefs($m)[$tpl['category']])) {
            return null;
        }
        $phone = WhatsApp::normalize($m['whatsapp'] ?: $m['phone']);
        if (!$phone) {
            return null;
        }
        $vars = array_values(array_map(fn ($v) => mb_substr(trim((string) $v), 0, 200), $o['vars']));
        $preview = preg_replace_callback('/\{\{(\d+)\}\}/', fn ($x) => $vars[(int) $x[1] - 1] ?? '', $tpl['body']);
        $at = $this->inWindow($orgId, $o['at'] ?? time());
        try {
            return $this->db->insert('messages', ['organization_id' => $orgId, 'member_id' => $memberId, 'channel' => 'whatsapp', 'template_key' => $key,
                'to_phone' => $phone, 'params' => json_encode(['vars' => $vars, 'button' => $tpl['button'] ? ($o['button'] ?? null) : null, 'meta' => $o['meta'] ?? null], JSON_UNESCAPED_UNICODE),
                'preview' => mb_substr((string) $preview, 0, 1000), 'status' => 'queued', 'dedupe_key' => $o['dedupe'] ?? null,
                'scheduled_for' => gmdate('Y-m-d H:i:s', $at), 'related_type' => $o['related'][0] ?? null, 'related_id' => $o['related'][1] ?? null,
                'created_by' => auth()->id(), 'created_at' => Database::now(), 'updated_at' => Database::now()]);
        } catch (\PDOException $e) {
            if (str_contains($e->getMessage(), 'msg_dedupe_unique')) {
                return null;
            }
            throw $e;
        }
    }

    /** Ajusta la hora al horario de envío de la empresa (no se manda de madrugada). */
    private function inWindow(int $orgId, int $ts): int
    {
        $r = $this->rules($orgId);
        $tz = new \DateTimeZone((string) $this->db->value('SELECT timezone FROM organizations WHERE id = ?', [$orgId]) ?: 'America/Mexico_City');
        $local = (new \DateTimeImmutable('@' . $ts))->setTimezone($tz);
        $h = (int) $local->format('G');
        if ($h < $r['window_from']) {
            $local = $local->setTime($r['window_from'], 0);
        } elseif ($h >= $r['window_to']) {
            $local = $local->modify('+1 day')->setTime($r['window_from'], 0);
        }
        return max($ts, $local->getTimestamp());
    }

    /** Cancela los mensajes en cola de un socio (todos o solo ciertas plantillas). */
    public function cancelPending(int $orgId, int $memberId, ?array $keys, string $reason): int
    {
        $p = [$reason, Database::now(), $orgId, $memberId];
        $in = '';
        if ($keys) {
            $in = ' AND template_key IN (' . implode(',', array_fill(0, count($keys), '?')) . ')';
            $p = array_merge($p, $keys);
        }
        return $this->db->query("UPDATE messages SET status = 'cancelled', cancel_reason = ?, updated_at = ? WHERE organization_id = ? AND member_id = ?
            AND status = 'queued'$in", $p)->rowCount();
    }

    // ---------- Eventos del sistema ----------

    /**
     * El socio pagó: se cancelan sus recordatorios de pago pendientes (regla obligatoria) y se confirma el pago.
     * Nunca rompe el cobro: cualquier error queda en el log.
     */
    public function onPayment(int $orgId, int $memberId, int $paymentId): void
    {
        try {
            $this->cancelPending($orgId, $memberId, ['expiry_reminder', 'membership_expired', 'recovery'], 'El socio pagó');
            $p = $this->db->one('SELECT p.*, m.first_name FROM payments p JOIN members m ON m.id = p.member_id WHERE p.id = ? AND p.organization_id = ?', [$paymentId, $orgId]);
            if (!$p) {
                return;
            }
            $until = $this->db->value("SELECT MAX(ends_on) FROM member_memberships WHERE organization_id = ? AND member_id = ? AND status IN ('active','frozen')", [$orgId, $memberId]);
            $this->enqueue($orgId, $memberId, 'payment_confirmation', ['vars' => [$p['first_name'], money($p['amount']), $p['folio'], $until ? local_date($until) : 'tu próxima visita'],
                'dedupe' => 'pay:' . $paymentId, 'related' => ['payment', $paymentId]]);
        } catch (\Throwable $e) {
            app()->log('Mensajes: no se pudo procesar el pago ' . $paymentId . ': ' . $e->getMessage());
        }
    }

    public function onWelcome(int $orgId, int $memberId): void
    {
        try {
            $m = $this->db->one('SELECT first_name FROM members WHERE id = ? AND organization_id = ?', [$memberId, $orgId]);
            $org = (string) $this->db->value('SELECT name FROM organizations WHERE id = ?', [$orgId]);
            $m && $this->enqueue($orgId, $memberId, 'welcome', ['vars' => [$m['first_name'], $org], 'dedupe' => 'welcome:' . $memberId]);
        } catch (\Throwable $e) {
            app()->log('Mensajes: bienvenida ' . $memberId . ': ' . $e->getMessage());
        }
    }

    public function onBooking(int $orgId, int $bookingId): void
    {
        try {
            $b = $this->db->one("SELECT b.id, b.member_id, b.status, s.starts_at, a.name AS activity, m.first_name FROM class_bookings b JOIN class_sessions s ON s.id = b.session_id
                JOIN activities a ON a.id = s.activity_id JOIN members m ON m.id = b.member_id WHERE b.id = ? AND b.organization_id = ?", [$bookingId, $orgId]);
            if ($b && $b['status'] === 'booked') {
                $this->enqueue($orgId, (int) $b['member_id'], 'booking_confirmation', ['vars' => [$b['first_name'], $b['activity'], $this->localDt($orgId, $b['starts_at'], 'd/m/Y H:i')],
                    'dedupe' => 'book:' . $bookingId, 'related' => ['class_booking', $bookingId]]);
            }
        } catch (\Throwable $e) {
            app()->log('Mensajes: reserva ' . $bookingId . ': ' . $e->getMessage());
        }
    }

    private function localDt(int $orgId, string $utc, string $format): string
    {
        $tz = new \DateTimeZone((string) $this->db->value('SELECT timezone FROM organizations WHERE id = ?', [$orgId]) ?: 'America/Mexico_City');
        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone($tz)->format($format);
    }

    // ---------- Tareas programadas ----------

    /**
     * Agenda los avisos del día: vencimiento próximo, membresía vencida, recordatorio de clase y cumpleaños.
     * Idempotente: el dedupe_key impide duplicados aunque corra cada hora.
     * @param callable(int $orgId, int $memberId): ?string $payLink token de la liga de pago del socio (o null)
     */
    public function plan(int $orgId, callable $payLink): int
    {
        if (!$this->integrations->enabled($orgId, 'whatsapp')) {
            return 0;
        }
        $r = $this->rules($orgId);
        $org = $this->db->one('SELECT * FROM organizations WHERE id = ?', [$orgId]);
        $today = today_local($org['timezone']);
        $n = 0;
        // Vencimiento próximo (y hoy): solo si no tiene ya otra membresía que continúe después.
        foreach ($r['expiry_days'] as $d) {
            $date = (new \DateTimeImmutable($today))->modify("+$d days")->format('Y-m-d');
            foreach ($this->expiringOn($orgId, $date) as $mm) {
                $n += (int) (bool) $this->enqueue($orgId, (int) $mm['member_id'], 'expiry_reminder', ['vars' => [$mm['first_name'], $mm['plan'], local_date($mm['ends_on']), $org['name']],
                    'button' => $payLink($orgId, (int) $mm['member_id']), 'dedupe' => "exp:{$mm['id']}:{$mm['ends_on']}:$d", 'related' => ['membership', (int) $mm['id']],
                    'meta' => ['ends_on' => $mm['ends_on']]]);
            }
        }
        if ($r['expired_days'] > 0) {
            $date = (new \DateTimeImmutable($today))->modify("-{$r['expired_days']} days")->format('Y-m-d');
            foreach ($this->expiringOn($orgId, $date) as $mm) {
                $n += (int) (bool) $this->enqueue($orgId, (int) $mm['member_id'], 'membership_expired', ['vars' => [$mm['first_name'], $mm['plan'], local_date($mm['ends_on']), $org['name']],
                    'button' => $payLink($orgId, (int) $mm['member_id']), 'dedupe' => "expd:{$mm['id']}:{$mm['ends_on']}", 'related' => ['membership', (int) $mm['id']],
                    'meta' => ['ends_on' => $mm['ends_on']]]);
            }
        }
        if ($r['class_hours'] > 0) {
            $until = gmdate('Y-m-d H:i:s', time() + $r['class_hours'] * 3600);
            foreach ($this->db->all("SELECT b.id, b.member_id, s.starts_at, a.name AS activity, m.first_name FROM class_bookings b JOIN class_sessions s ON s.id = b.session_id
                JOIN activities a ON a.id = s.activity_id JOIN members m ON m.id = b.member_id
                WHERE b.organization_id = ? AND b.status = 'booked' AND s.status = 'scheduled' AND s.starts_at > UTC_TIMESTAMP() AND s.starts_at <= ?", [$orgId, $until]) as $b) {
                $n += (int) (bool) $this->enqueue($orgId, (int) $b['member_id'], 'class_reminder', ['vars' => [$b['first_name'], $b['activity'], $this->localDt($orgId, $b['starts_at'], 'H:i')],
                    'dedupe' => 'clsrem:' . $b['id'], 'related' => ['class_booking', (int) $b['id']]]);
            }
        }
        if ($r['birthday']) {
            foreach ($this->db->all("SELECT id, first_name FROM members WHERE organization_id = ? AND status IN ('active','expired') AND birth_date IS NOT NULL
                AND MONTH(birth_date) = ? AND DAY(birth_date) = ?", [$orgId, (int) substr($today, 5, 2), (int) substr($today, 8, 2)]) as $m) {
                $n += (int) (bool) $this->enqueue($orgId, (int) $m['id'], 'birthday', ['vars' => [$m['first_name'], $org['name']], 'dedupe' => 'bday:' . $m['id'] . ':' . substr($today, 0, 4)]);
            }
        }
        return $n;
    }

    /** Membresías que vencen en la fecha y que no tienen otra que continúe después. */
    private function expiringOn(int $orgId, string $date): array
    {
        return $this->db->all("SELECT mm.id, mm.member_id, mm.ends_on, p.name AS plan, m.first_name FROM member_memberships mm
            JOIN membership_plans p ON p.id = mm.membership_plan_id JOIN members m ON m.id = mm.member_id
            WHERE mm.organization_id = ? AND mm.status IN ('active','expired') AND mm.ends_on = ? AND m.status NOT IN ('dropped','suspended')
            AND NOT EXISTS (SELECT 1 FROM member_memberships n WHERE n.organization_id = mm.organization_id AND n.member_id = mm.member_id
                AND n.id <> mm.id AND n.status IN ('active','frozen') AND (n.ends_on IS NULL OR n.ends_on > mm.ends_on))", [$orgId, $date]);
    }

    /** Avisos que el personal puede mandar a mano desde la ficha del socio. */
    public const MANUAL = ['expiry_reminder', 'membership_expired', 'welcome', 'recovery', 'birthday'];

    /**
     * Avisos disponibles para enviar ahora a un socio, con el texto exacto que recibirá.
     * @return array<string, array{name:string, ok:bool, why:?string, preview:string, vars:list<string>, related:?int, meta:array}>
     */
    public function manualOptions(int $orgId, int $memberId): array
    {
        $m = $this->db->one('SELECT * FROM members WHERE id = ? AND organization_id = ?', [$memberId, $orgId]);
        if (!$m) {
            return [];
        }
        $org = (string) $this->db->value('SELECT name FROM organizations WHERE id = ?', [$orgId]);
        $mm = $this->db->one("SELECT mm.id, mm.ends_on, p.name AS plan FROM member_memberships mm JOIN membership_plans p ON p.id = mm.membership_plan_id
            WHERE mm.organization_id = ? AND mm.member_id = ? AND mm.status IN ('active','expired','frozen') AND mm.ends_on IS NOT NULL ORDER BY mm.ends_on DESC, mm.id DESC LIMIT 1",
            [$orgId, $memberId]);
        $today = today_local((string) $this->db->value('SELECT timezone FROM organizations WHERE id = ?', [$orgId]) ?: 'America/Mexico_City');
        $tpls = $this->templates($orgId);
        $out = [];
        foreach (self::MANUAL as $key) {
            $t = $tpls[$key];
            $vars = match ($key) {
                'expiry_reminder', 'membership_expired' => $mm ? [$m['first_name'], $mm['plan'], local_date($mm['ends_on']), $org] : null,
                default => [$m['first_name'], $org],
            };
            $why = null;
            if (!$t['meta_name']) {
                $why = 'Falta el nombre de la plantilla de Meta (Configuración › Integraciones).';
            } elseif ($vars === null) {
                $why = 'El socio no tiene una membresía con fecha de vencimiento.';
            } elseif ($key === 'expiry_reminder' && $mm['ends_on'] < $today) {
                $why = 'Su membresía ya venció: usa «Membresía vencida».';
            } elseif ($key === 'membership_expired' && $mm['ends_on'] >= $today) {
                $why = 'Su membresía sigue vigente: usa «Recordatorio de vencimiento».';
            }
            $vars ??= [];
            $out[$key] = ['name' => $t['name'], 'ok' => $why === null, 'why' => $why, 'vars' => array_map('strval', $vars),
                'preview' => preg_replace_callback('/\{\{(\d+)\}\}/', fn ($x) => $vars[(int) $x[1] - 1] ?? '', $t['body']),
                'related' => in_array($key, ['expiry_reminder', 'membership_expired'], true) && $mm ? (int) $mm['id'] : null,
                'meta' => $mm && in_array($key, ['expiry_reminder', 'membership_expired'], true) ? ['ends_on' => $mm['ends_on']] : []];
        }
        return $out;
    }

    /**
     * Envía ahora mismo un aviso elegido por el personal. Pasa por la misma cola, registro y seguimiento de estado
     * que los automáticos (aparece en Mensajes). Lanza DomainException con la razón si no se puede.
     */
    public function sendManual(int $orgId, int $memberId, string $key, ?callable $payLink = null): array
    {
        if (!in_array($key, self::MANUAL, true)) {
            throw new \DomainException('Ese aviso no se puede enviar a mano.');
        }
        if (!$this->integrations->enabled($orgId, 'whatsapp')) {
            throw new \DomainException('WhatsApp no está activo. Revísalo en Configuración › Integraciones.');
        }
        $m = $this->db->one('SELECT * FROM members WHERE id = ? AND organization_id = ?', [$memberId, $orgId]) ?? throw new \DomainException('El socio no existe.');
        if (!(int) $m['whatsapp_opt_in']) {
            throw new \DomainException('El socio no ha aceptado recibir mensajes de WhatsApp. Márcalo en «Avisos por WhatsApp» si ya te dio su permiso.');
        }
        $phone = WhatsApp::normalize($m['whatsapp'] ?: $m['phone']);
        if (!$phone) {
            throw new \DomainException('El socio no tiene un número de WhatsApp válido.');
        }
        $opt = $this->manualOptions($orgId, $memberId)[$key];
        if (!$opt['ok']) {
            throw new \DomainException($opt['why']);
        }
        $tpl = $this->templates($orgId)[$key];
        $now = Database::now();
        $id = $this->db->insert('messages', ['organization_id' => $orgId, 'member_id' => $memberId, 'channel' => 'whatsapp', 'template_key' => $key, 'to_phone' => $phone,
            'params' => json_encode(['vars' => $opt['vars'], 'button' => $tpl['button'] && $payLink ? $payLink($orgId, $memberId) : null,
                'meta' => $opt['meta'] + ['manual' => true]], JSON_UNESCAPED_UNICODE),
            'preview' => mb_substr($opt['preview'], 0, 1000), 'status' => 'sending', 'scheduled_for' => $now,
            'related_type' => $opt['related'] ? 'membership' : null, 'related_id' => $opt['related'], 'created_by' => auth()->id(), 'created_at' => $now, 'updated_at' => $now]);
        $this->sendOne($this->db->one('SELECT * FROM messages WHERE id = ?', [$id]));
        return $this->db->one('SELECT id, status, error, cancel_reason, to_phone, preview FROM messages WHERE id = ?', [$id]);
    }

    /** Envía los mensajes que ya tocan. Reintenta errores temporales con espera creciente. @return array{sent:int, failed:int, cancelled:int} */
    public function dispatch(int $limit = 40): array
    {
        $res = ['sent' => 0, 'failed' => 0, 'cancelled' => 0];
        $due = $this->db->all("SELECT id FROM messages WHERE status = 'queued' AND scheduled_for <= UTC_TIMESTAMP() AND (next_attempt_at IS NULL OR next_attempt_at <= UTC_TIMESTAMP())
            ORDER BY scheduled_for, id LIMIT " . max(1, min(200, $limit)));
        foreach ($due as $row) {
            // Reclama el mensaje: si otro proceso ya lo tomó, no se manda dos veces.
            if ($this->db->query("UPDATE messages SET status = 'sending', updated_at = ? WHERE id = ? AND status = 'queued'", [Database::now(), $row['id']])->rowCount() !== 1) {
                continue;
            }
            $m = $this->db->one('SELECT * FROM messages WHERE id = ?', [$row['id']]);
            $outcome = $this->sendOne($m);
            $res[$outcome]++;
        }
        return $res;
    }

    private function sendOne(array $m): string
    {
        $org = (int) $m['organization_id'];
        $cancel = function (string $why) use ($m): string {
            $this->db->update('messages', ['status' => 'cancelled', 'cancel_reason' => $why, 'updated_at' => Database::now()], ['id' => $m['id']]);
            return 'cancelled';
        };
        $member = $m['member_id'] ? $this->db->one('SELECT * FROM members WHERE id = ?', [$m['member_id']]) : null;
        if ($member && !(int) $member['whatsapp_opt_in']) {
            return $cancel('El socio retiró su consentimiento');
        }
        // Un recordatorio de pago ya no se manda si el socio renovó o pagó después de encolarlo.
        $params = json_decode((string) $m['params'], true) ?: [];
        if (in_array($m['template_key'], ['expiry_reminder', 'membership_expired'], true) && $m['related_id']) {
            $mm = $this->db->one('SELECT * FROM member_memberships WHERE id = ?', [$m['related_id']]);
            $was = (string) ($params['meta']['ends_on'] ?? ($mm['ends_on'] ?? ''));
            $renewed = $mm && $this->db->value("SELECT 1 FROM member_memberships WHERE organization_id = ? AND member_id = ? AND status IN ('active','frozen')
                AND (ends_on IS NULL OR ends_on > ?) LIMIT 1", [$org, $mm['member_id'], $was]);
            if (!$mm || $renewed || in_array($mm['status'], ['cancelled', 'replaced'], true)) {
                return $cancel('El socio ya renovó');
            }
        }
        $wa = $this->integrations->get($org, 'whatsapp');
        $tpl = $this->templates($org)[$m['template_key']] ?? null;
        $manual = !empty($params['meta']['manual']);
        if (!$wa['enabled'] || !$tpl || !$tpl['meta_name'] || (!$manual && !$tpl['enabled'])) {
            return $cancel('WhatsApp o la plantilla se desactivaron');
        }
        $r = $this->wa->sendTemplate($wa['secrets']['access_token'], (string) $wa['settings']['phone_number_id'], $m['to_phone'], (string) $tpl['meta_name'],
            (string) $tpl['language'], $params['vars'] ?? [], $tpl['button'] ? (string) ($params['button'] ?? '') : null);
        $attempts = (int) $m['attempts'] + 1;
        if ($r['ok']) {
            $this->db->update('messages', ['status' => 'sent', 'provider_message_id' => $r['id'], 'attempts' => $attempts, 'error' => null,
                'sent_at' => Database::now(), 'updated_at' => Database::now()], ['id' => $m['id']]);
            return 'sent';
        }
        if ($r['retry'] && $attempts < self::MAX_ATTEMPTS) {
            $this->db->update('messages', ['status' => 'queued', 'attempts' => $attempts, 'error' => mb_substr((string) $r['error'], 0, 500),
                'next_attempt_at' => gmdate('Y-m-d H:i:s', time() + 300 * 2 ** ($attempts - 1)), 'updated_at' => Database::now()], ['id' => $m['id']]);
            return 'failed';
        }
        $this->db->update('messages', ['status' => 'failed', 'attempts' => $attempts, 'error' => mb_substr((string) $r['error'], 0, 500), 'updated_at' => Database::now()], ['id' => $m['id']]);
        return 'failed';
    }

    /** Reintento manual de un mensaje fallido. */
    public function retry(int $orgId, int $id): void
    {
        $n = $this->db->query("UPDATE messages SET status = 'queued', next_attempt_at = NULL, attempts = 0, error = NULL, scheduled_for = UTC_TIMESTAMP(), updated_at = ?
            WHERE id = ? AND organization_id = ? AND status = 'failed'", [Database::now(), $id, $orgId])->rowCount();
        if (!$n) {
            throw new \DomainException('Solo se reintentan mensajes fallidos.');
        }
    }

    public function cancel(int $orgId, int $id, string $reason): void
    {
        $n = $this->db->query("UPDATE messages SET status = 'cancelled', cancel_reason = ?, updated_at = ? WHERE id = ? AND organization_id = ? AND status = 'queued'",
            [$reason, Database::now(), $id, $orgId])->rowCount();
        if (!$n) {
            throw new \DomainException('Solo se cancelan mensajes en cola.');
        }
    }

    /** Estados que reporta Meta (sent, delivered, read, failed) para los mensajes de la empresa. */
    public function applyStatuses(int $orgId, array $payload): int
    {
        $order = ['sent' => 1, 'delivered' => 2, 'read' => 3];
        $n = 0;
        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $ch) {
                foreach ($ch['value']['statuses'] ?? [] as $st) {
                    $msg = $this->db->one('SELECT id, status FROM messages WHERE provider_message_id = ? AND organization_id = ?', [(string) ($st['id'] ?? ''), $orgId]);
                    if (!$msg) {
                        $n += $this->applyTestStatus($orgId, $st, $order);
                        continue;
                    }
                    $new = (string) ($st['status'] ?? '');
                    if ($new === 'failed') {
                        $err = $st['errors'][0] ?? [];
                        $this->db->update('messages', ['status' => 'failed', 'error' => mb_substr(trim(($err['code'] ?? '') . ' ' . ($err['title'] ?? $err['message'] ?? '')), 0, 500),
                            'updated_at' => Database::now()], ['id' => $msg['id']]);
                        $n++;
                    } elseif (isset($order[$new]) && ($order[$msg['status']] ?? 0) < $order[$new]) {
                        $this->db->update('messages', ['status' => $new, 'updated_at' => Database::now()], ['id' => $msg['id']]);
                        $n++;
                    }
                }
            }
        }
        return $n;
    }

    /** Registra un mensaje de prueba enviado desde Integraciones para seguir su estado. */
    public function recordTest(int $orgId, string $to, string $template, ?string $messageId, ?string $error): void
    {
        $now = Database::now();
        $this->db->insert('whatsapp_test_sends', ['organization_id' => $orgId, 'provider_message_id' => $messageId,
            'phone_masked' => substr($to, 0, 2) . ' …' . substr($to, -4), 'template' => mb_substr($template, 0, 80),
            'status' => $messageId ? 'sent' : 'failed', 'error' => $error ? mb_substr($error, 0, 500) : null, 'created_at' => $now, 'updated_at' => $now]);
    }

    /** @return list<array<string,mixed>> Últimas pruebas con su estado en Meta. */
    public function recentTests(int $orgId, int $limit = 5): array
    {
        return $this->db->all('SELECT phone_masked, template, status, error, created_at, updated_at FROM whatsapp_test_sends WHERE organization_id = ? ORDER BY id DESC LIMIT ' . max(1, min(20, $limit)), [$orgId]);
    }

    private function applyTestStatus(int $orgId, array $st, array $order): int
    {
        $t = $this->db->one('SELECT id, status FROM whatsapp_test_sends WHERE provider_message_id = ? AND organization_id = ?', [(string) ($st['id'] ?? ''), $orgId]);
        if (!$t) {
            return 0;
        }
        $new = (string) ($st['status'] ?? '');
        if ($new === 'failed') {
            $err = $st['errors'][0] ?? [];
            $detail = $err['error_data']['details'] ?? '';
            $text = trim(($err['code'] ?? '') . ' ' . ($err['title'] ?? $err['message'] ?? '') . ($detail ? ' — ' . $detail : ''));
            $this->db->update('whatsapp_test_sends', ['status' => 'failed', 'error' => mb_substr($text, 0, 500), 'updated_at' => Database::now()], ['id' => $t['id']]);
            return 1;
        }
        if (isset($order[$new]) && ($order[$t['status']] ?? 0) < $order[$new]) {
            $this->db->update('whatsapp_test_sends', ['status' => $new, 'updated_at' => Database::now()], ['id' => $t['id']]);
            return 1;
        }
        return 0;
    }
}
