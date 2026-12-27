<?php
declare(strict_types=1);

namespace App\Domain\Messaging;

use App\Core\Database;
use App\Domain\Tenancy\TenantDb;
use App\Domain\Integrations\IntegrationService;
use App\Domain\Payments\OnlinePaymentService;

/**
 * Avisos por WhatsApp sin costo: el personal abre una liga wa.me con el mensaje listo y lo envía
 * desde el WhatsApp del gimnasio. Aquí se arman las listas del día y se registra a quién se avisó.
 */
final class NoticeService
{
    public const KINDS = ['por_vencer' => 'Por vencer', 'vencidos' => 'Vencidos', 'cumple' => 'Cumpleaños'];

    public const DEFAULTS = [
        'por_vencer' => "Hola {nombre} 👋, te recordamos que tu membresía en {gimnasio} vence el {fecha}. Renueva a tiempo para no perder tu acceso. ¡Te esperamos!{liga}",
        'vencidos' => "Hola {nombre}, tu membresía en {gimnasio} venció el {fecha}. ¡Te extrañamos! Renueva y sigue entrenando con nosotros 💪{liga}",
        'cumple' => "¡Feliz cumpleaños, {nombre}! 🎉 Todo el equipo de {gimnasio} te desea un gran día.",
    ];

    /** Días que un aviso cuenta como "ya avisado" para ocultarlo de la lista. */
    public const QUIET_DAYS = ['por_vencer' => 7, 'vencidos' => 7];

    private const MONTHS = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

    public function __construct(private Database $db, private TenantDb $t, private IntegrationService $integrations, private OnlinePaymentService $online)
    {
    }

    public function templates(): array
    {
        $saved = json_decode((string) $this->t->value('SELECT notice_templates FROM organizations WHERE id = :org'), true) ?: [];
        $out = [];
        foreach (self::DEFAULTS as $k => $d) {
            $out[$k] = trim((string) ($saved[$k] ?? '')) !== '' ? (string) $saved[$k] : $d;
        }
        return $out;
    }

    public function saveTemplates(array $in): void
    {
        $data = [];
        foreach (self::DEFAULTS as $k => $d) {
            $v = trim(str_replace("\r\n", "\n", (string) ($in[$k] ?? '')));
            $data[$k] = mb_substr($v !== '' ? $v : $d, 0, 1000);
        }
        $this->db->update('organizations', ['notice_templates' => json_encode($data, JSON_UNESCAPED_UNICODE)], ['id' => tenant()->id()]);
        app()->audit()->log('notices.templates_saved', 'organization', tenant()->id(), null, null);
    }

    /** La liga de pago solo se incluye si Mercado Pago está activo y no está en modo de prueba. */
    public function payLinksAvailable(): bool
    {
        $mp = $this->integrations->get(tenant()->id(), 'mercadopago');
        return $mp['enabled'] && ($mp['settings']['mode'] ?? '') !== 'test';
    }

    /**
     * Lista del día para un tipo de aviso.
     * @return array{rows:array, hidden:int}
     */
    public function list(string $kind, int $days, bool $all): array
    {
        $today = today_local();
        $branches = tenant()->hasAllBranches() ? '' : ' AND m.branch_id IN (' . (implode(',', array_map('intval', tenant()->allowedBranchIds())) ?: '0') . ')';
        $base = "SELECT m.id, m.member_number, m.first_name, m.last_name, m.phone, m.whatsapp, m.birth_date, m.status, x.ends_on,
                (SELECT MAX(n.created_at) FROM member_notices n WHERE n.organization_id = m.organization_id AND n.member_id = m.id AND n.kind = '$kind') AS last_notice
            FROM members m
            LEFT JOIN (SELECT member_id, MAX(ends_on) AS ends_on FROM member_memberships WHERE organization_id = :org2 AND status IN ('active','frozen','expired') GROUP BY member_id) x
              ON x.member_id = m.id
            WHERE m.organization_id = :org AND m.status NOT IN ('dropped','suspended')" . $branches;
        $d = new \DateTimeImmutable($today);
        $prm = ['org2' => tenant()->id()];
        if ($kind === 'por_vencer') {
            $sql = $base . " AND x.ends_on BETWEEN '" . $today . "' AND '" . $d->modify("+$days days")->format('Y-m-d') . "' ORDER BY x.ends_on, m.first_name";
        } elseif ($kind === 'vencidos') {
            $sql = $base . " AND x.ends_on BETWEEN '" . $d->modify("-$days days")->format('Y-m-d') . "' AND '" . $d->modify('-1 day')->format('Y-m-d') . "' ORDER BY x.ends_on DESC, m.first_name";
        } else {
            $sql = $base . " AND m.birth_date IS NOT NULL AND DATE_FORMAT(m.birth_date, '%m-%d') = '" . $d->format('m-d') . "' ORDER BY m.first_name";
        }
        $rows = $this->t->all($sql, $prm);
        // Cumpleaños: avisado hoy (día local). Los demás: en los últimos días configurados.
        $since = $kind === 'cumple'
            ? (new \DateTimeImmutable($today . ' 00:00:00', new \DateTimeZone(tenant()->organization()['timezone'] ?? 'America/Mexico_City')))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')
            : gmdate('Y-m-d H:i:s', time() - self::QUIET_DAYS[$kind] * 86400);
        $hidden = 0;
        if (!$all) {
            $rows = array_values(array_filter($rows, function ($r) use ($since, &$hidden) {
                if ($r['last_notice'] && $r['last_notice'] >= $since) {
                    $hidden++;
                    return false;
                }
                return true;
            }));
        }
        return ['rows' => $rows, 'hidden' => $hidden];
    }

    /** Cuenta pendiente de avisar por tipo (para las pestañas). */
    public function counts(int $soonDays, int $expiredDays): array
    {
        return ['por_vencer' => count($this->list('por_vencer', $soonDays, false)['rows']),
            'vencidos' => count($this->list('vencidos', $expiredDays, false)['rows']),
            'cumple' => count($this->list('cumple', 0, false)['rows'])];
    }

    /** Registra el aviso y regresa la liga wa.me con el mensaje armado. */
    public function send(int $memberId, string $kind): string
    {
        if (!isset(self::KINDS[$kind])) {
            throw new \DomainException('Tipo de aviso inválido.');
        }
        $m = $this->t->one('SELECT * FROM members WHERE id = :id AND organization_id = :org', ['id' => $memberId]) ?? throw new \App\Core\HttpException(404);
        tenant()->assertBranch((int) $m['branch_id']);
        $phone = WhatsApp::normalize($m['whatsapp'] ?: $m['phone']);
        if (!$phone) {
            throw new \DomainException("{$m['first_name']} no tiene un celular válido registrado.");
        }
        $ends = $this->t->value("SELECT MAX(ends_on) FROM member_memberships WHERE organization_id = :org AND member_id = :m AND status IN ('active','frozen','expired')", ['m' => $memberId]);
        $link = '';
        if ($kind !== 'cumple' && $this->payLinksAvailable()) {
            $link = "\n\nRenueva aquí: " . OnlinePaymentService::url($this->online->linkFor(tenant()->id(), $memberId, 'aviso'));
        }
        $text = strtr($this->templates()[$kind], [
            '{nombre}' => trim((string) $m['first_name']), '{gimnasio}' => (string) tenant()->organization()['name'],
            '{fecha}' => $ends ? self::longDate((string) $ends) : '', '{liga}' => $link,
        ]);
        $this->t->insert('member_notices', ['member_id' => $memberId, 'kind' => $kind, 'sent_by' => auth()->id(), 'created_at' => Database::now()]);
        return 'https://wa.me/' . $phone . '?text=' . rawurlencode($text);
    }

    public static function longDate(string $ymd): string
    {
        $d = new \DateTimeImmutable($ymd);
        return (int) $d->format('j') . ' de ' . self::MONTHS[(int) $d->format('n') - 1];
    }
}
