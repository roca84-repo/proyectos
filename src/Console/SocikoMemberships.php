<?php
declare(strict_types=1);

namespace App\Console;

use App\Core\Database;
use App\Domain\Members\MemberService;

/**
 * Migra desde Sociko los planes y el historial de membresías de los socios que ya existen en GYM CONTROL.
 * Respeta las fechas de inicio y vigencia de Sociko. No crea cargos ni pagos: lo cobrado ya quedó en Sociko.
 * Es idempotente: una membresía con el mismo plan e inicio no se vuelve a crear.
 *
 * Archivo JSON: [{"name":"Abel Lazo","memberships":[{"plan":"Semanal","starts_on":"2026-12-15","ends_on":"2026-12-21","source":"venta","sociko":"…"}]}]
 */
final class SocikoMemberships
{
    /** Planes de Sociko: nombre => [precio, tipo de duración]. */
    public const PLANS = [
        'Estudiante' => [380, 'monthly'], 'Mensual' => [450, 'monthly'], 'Mensual con inscripción' => [500, 'monthly'],
        'Quincenal' => [250, 'biweekly'], 'Semanal' => [150, 'weekly'], 'Visita' => [50, 'daily'],
    ];

    /** Nombres que cambiaron en Sociko después de importar a los socios. */
    private const ALIASES = ['emili lopez ramirez' => 'emili ramirez', 'devani' => 'devani sin apellido', 'emiliano' => 'emiliano sin apellido'];

    public function __construct(private Database $db, private \Closure $out)
    {
    }

    /** @return array{plans_created:list<string>, created:int, existing:int, members:int, missing:list<string>, without:list<string>} */
    public function run(int $orgId, array $data, bool $write): array
    {
        $org = $this->db->one('SELECT * FROM organizations WHERE id = ?', [$orgId]) ?? throw new \RuntimeException('Empresa no encontrada.');
        $owner = (int) $this->db->value("SELECT u.id FROM users u JOIN role_user ru ON ru.user_id = u.id JOIN roles r ON r.id = ru.role_id
            WHERE u.organization_id = ? AND r.organization_id = ? AND r.`key` = 'owner' ORDER BY u.id LIMIT 1", [$orgId, $orgId])
            ?: (int) $this->db->value('SELECT id FROM users WHERE organization_id = ? ORDER BY id LIMIT 1', [$orgId]);
        $today = today_local($org['timezone']);
        $res = ['plans_created' => [], 'created' => 0, 'existing' => 0, 'members' => 0, 'missing' => [], 'without' => []];

        // Planes
        $plans = [];
        foreach ($this->db->all('SELECT * FROM membership_plans WHERE organization_id = ?', [$orgId]) as $p) {
            $plans[self::key($p['name'])] = $p;
        }
        foreach (self::PLANS as $name => [$price, $type]) {
            if (isset($plans[self::key($name)])) {
                continue;
            }
            $res['plans_created'][] = $name;
            if ($write) {
                $id = $this->db->insert('membership_plans', ['organization_id' => $orgId, 'name' => $name, 'price' => $price, 'duration_type' => $type,
                    'all_branches' => 1, 'status' => 'active', 'created_at' => Database::now(), 'updated_at' => Database::now()]);
                $plans[self::key($name)] = $this->db->one('SELECT * FROM membership_plans WHERE id = ?', [$id]);
            } else {
                $plans[self::key($name)] = ['id' => 0, 'name' => $name, 'price' => $price, 'duration_type' => $type];
            }
        }

        // Socios
        $members = [];
        foreach ($this->db->all('SELECT id, branch_id, first_name, last_name, status FROM members WHERE organization_id = ?', [$orgId]) as $m) {
            $members[self::key(trim($m['first_name'] . ' ' . $m['last_name']))][] = $m;
        }
        $tenant = tenant();
        $tenant->set($org, [], true, null);
        try {
            foreach ($data as $row) {
                $k = self::key((string) $row['name']);
                $k = self::ALIASES[$k] ?? $k;
                $found = $members[$k] ?? [];
                if (count($found) !== 1) {
                    $res['missing'][] = $row['name'] . (count($found) > 1 ? ' (nombre repetido)' : '');
                    continue;
                }
                $m = $found[0];
                if (!$row['memberships']) {
                    $res['without'][] = $row['name'];
                    continue;
                }
                $res['members']++;
                foreach ($row['memberships'] as $ms) {
                    $plan = $plans[self::key($ms['plan'])] ?? throw new \RuntimeException("Plan desconocido: {$ms['plan']}");
                    if ($plan['id'] && $this->db->value('SELECT id FROM member_memberships WHERE organization_id = ? AND member_id = ? AND membership_plan_id = ? AND starts_on = ?',
                        [$orgId, $m['id'], $plan['id'], $ms['starts_on']])) {
                        $res['existing']++;
                        continue;
                    }
                    $res['created']++;
                    if (!$write) {
                        continue;
                    }
                    $this->db->transaction(function () use ($orgId, $m, $plan, $ms, $owner, $today) {
                        $snap = ['id' => (int) $plan['id'], 'name' => $plan['name'], 'price' => $plan['price'], 'duration_type' => $plan['duration_type'],
                            'duration_days' => $plan['duration_days'], 'access_limit' => $plan['access_limit'], 'session_limit' => $plan['session_limit'],
                            'schedule_rules' => [], 'all_branches' => 1, 'branch_ids' => [], 'included_classes' => $plan['included_classes'],
                            'freeze_policy' => json_decode((string) $plan['freeze_policy'], true) ?: [], 'renewal_policy' => json_decode((string) $plan['renewal_policy'], true) ?: [],
                            'source' => 'sociko'];
                        $id = $this->db->insert('member_memberships', ['organization_id' => $orgId, 'member_id' => $m['id'], 'membership_plan_id' => $plan['id'],
                            'branch_id' => $m['branch_id'], 'plan_snapshot' => json_encode($snap, JSON_UNESCAPED_UNICODE),
                            'status' => $ms['ends_on'] >= $today ? 'active' : 'expired', 'starts_on' => $ms['starts_on'], 'ends_on' => $ms['ends_on'],
                            'access_limit' => $plan['access_limit'], 'session_limit' => $plan['session_limit'], 'created_by' => $owner,
                            'created_at' => Database::now(), 'updated_at' => Database::now()]);
                        $note = 'Importado de Sociko' . ($ms['source'] === 'migrado' ? ' (vigencia migrada; inicio calculado)' : '') . ': ' . $ms['sociko'];
                        $this->db->insert('membership_periods', ['organization_id' => $orgId, 'member_membership_id' => $id, 'type' => 'initial',
                            'starts_on' => $ms['starts_on'], 'ends_on' => $ms['ends_on'], 'price' => $plan['price'], 'receivable_id' => null,
                            'notes' => mb_substr($note, 0, 255), 'created_by' => $owner, 'created_at' => Database::now()]);
                    });
                }
                if ($write && !in_array($m['status'], ['suspended', 'dropped'], true)) {
                    app()->make(MemberService::class)->recomputeStatus((int) $m['id'], true);
                }
            }
        } finally {
            $tenant->clear();
        }
        if ($write) {
            app()->audit()->log('sociko.memberships_imported', 'organization', $orgId, null,
                ['plans' => $res['plans_created'], 'memberships' => $res['created'], 'members' => $res['members']], $orgId, null, $owner, 'console');
        }
        return $res;
    }

    private static function key(string $s): string
    {
        $s = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $s)));
        return strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
    }
}
