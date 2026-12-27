<?php
declare(strict_types=1);

namespace App\Domain\Recovery;

use App\Core\Database;
use App\Core\HttpException;
use App\Domain\Tenancy\TenantDb;

/**
 * Recuperación de socios: cruza asistencias, pagos y vigencias para clasificar el riesgo de abandono,
 * crea tareas de seguimiento y registra cada contacto (fecha, responsable, medio, resultado y próxima acción).
 */
final class RecoveryService
{
    public const REASONS = ['expired' => 'Membresía vencida', 'expiring' => 'Vence pronto y viene poco', 'absent' => 'Dejó de venir', 'low' => 'Asiste poco', 'debt' => 'Saldo vencido'];
    public const RISK = ['high' => 'Alto', 'medium' => 'Medio', 'low' => 'Bajo'];
    public const CHANNELS = ['whatsapp' => 'WhatsApp', 'llamada' => 'Llamada', 'presencial' => 'En persona', 'correo' => 'Correo', 'sms' => 'SMS'];
    public const RESULTS = ['contactado' => 'Contactado', 'sin_respuesta' => 'Sin respuesta', 'renovara' => 'Dice que renovará', 'no_interesado' => 'No le interesa',
        'renovo' => 'Ya renovó', 'otro' => 'Otro'];

    public function __construct(private Database $db, private TenantDb $t)
    {
    }

    /**
     * Socios a recuperar con su clasificación. Datos por socio: días sin asistir, visitas en 30 días, vigencia, saldo y riesgo.
     * @param array{risk?:string, reason?:string, branch?:int} $f
     */
    public function candidates(array $f = []): array
    {
        $today = today_local();
        $since30 = gmdate('Y-m-d H:i:s', time() - 30 * 86400);
        $p = ['today2' => $today, 'since' => $since30, 'lost' => (new \DateTimeImmutable($today))->modify('-90 days')->format('Y-m-d')];
        $w = '';
        if (!empty($f['branch'])) {
            $w = ' AND m.branch_id = :b';
            $p['b'] = (int) $f['branch'];
        }
        $rows = $this->t->all("SELECT m.id, m.member_number, m.first_name, m.last_name, m.phone, m.whatsapp, m.whatsapp_opt_in, m.status, m.branch_id,
                (SELECT MAX(mm.ends_on) FROM member_memberships mm WHERE mm.organization_id = m.organization_id AND mm.member_id = m.id AND mm.status IN ('active','expired','frozen')) AS ends_on,
                (SELECT DATE(MAX(a.created_at)) FROM access_events a WHERE a.organization_id = m.organization_id AND a.member_id = m.id AND a.result IN ('granted','authorized')) AS last_visit,
                (SELECT COUNT(*) FROM access_events a WHERE a.organization_id = m.organization_id AND a.member_id = m.id AND a.result IN ('granted','authorized') AND a.created_at >= :since) AS visits30,
                (SELECT COALESCE(SUM(r.balance), 0) FROM receivables r WHERE r.organization_id = m.organization_id AND r.member_id = m.id AND r.status IN ('pending','partial') AND r.due_on < :today2) AS overdue,
                (SELECT t.id FROM recovery_tasks t WHERE t.organization_id = m.organization_id AND t.member_id = m.id AND t.status = 'open' LIMIT 1) AS open_task
            FROM members m WHERE m.organization_id = :org AND m.status IN ('active','expired')$w
            HAVING ends_on IS NOT NULL AND ends_on >= :lost", $p);
        $out = [];
        foreach ($rows as $r) {
            $c = $this->classify($r, $today);
            if (!$c) {
                continue;
            }
            if (!empty($f['risk']) && $c['risk'] !== $f['risk']) {
                continue;
            }
            if (!empty($f['reason']) && $c['reason'] !== $f['reason']) {
                continue;
            }
            $out[] = $r + $c;
        }
        $order = ['high' => 0, 'medium' => 1, 'low' => 2];
        usort($out, fn ($a, $b) => [$order[$a['risk']], -$a['score']] <=> [$order[$b['risk']], -$b['score']]);
        return $out;
    }

    /** Regla de clasificación. @return array{risk:string, reason:string, score:int, days_absent:?int, days_to_end:int}|null */
    public static function classify(array $r, string $today): ?array
    {
        $t = new \DateTimeImmutable($today);
        $toEnd = (int) $t->diff(new \DateTimeImmutable($r['ends_on']))->format('%r%a');
        $absent = $r['last_visit'] ? (int) (new \DateTimeImmutable($r['last_visit']))->diff($t)->format('%a') : null;
        $visits = (int) $r['visits30'];
        $score = 0;
        $reason = null;
        if ($toEnd < 0) {
            $reason = 'expired';
            $score = 60 + min(30, -$toEnd);
        } elseif ((float) $r['overdue'] > 0) {
            $reason = 'debt';
            $score = 55;
        } elseif ($absent === null || $absent >= 14) {
            $reason = 'absent';
            $score = 40 + min(40, (int) $absent);
        } elseif ($toEnd <= 7 && $visits < 4) {
            $reason = 'expiring';
            $score = 45 - $toEnd;
        } elseif ($visits <= 3 && $toEnd > 7) {
            $reason = 'low';
            $score = 20 + (3 - $visits) * 5;
        }
        if (!$reason) {
            return null;
        }
        $risk = $score >= 60 ? 'high' : ($score >= 40 ? 'medium' : 'low');
        return ['risk' => $risk, 'reason' => $reason, 'score' => $score, 'days_absent' => $absent, 'days_to_end' => $toEnd];
    }

    /** Crea tareas (una abierta por socio) para los socios indicados. @return int creadas */
    public function createTasks(array $memberIds, ?int $assignTo, int $dueDays = 2): int
    {
        if ($assignTo) {
            $this->t->one("SELECT id FROM users WHERE id = :id AND organization_id = :org AND status = 'active'", ['id' => $assignTo]) ?? throw new HttpException(422, 'Responsable inválido.');
        }
        $byId = [];
        foreach ($this->candidates() as $c) {
            $byId[(int) $c['id']] = $c;
        }
        $n = 0;
        foreach (array_unique(array_map('intval', $memberIds)) as $mid) {
            $c = $byId[$mid] ?? null;
            if (!$c || $c['open_task']) {
                continue;
            }
            tenant()->assertBranch((int) $c['branch_id']);
            try {
                $id = $this->t->insert('recovery_tasks', ['member_id' => $mid, 'branch_id' => $c['branch_id'], 'reason' => $c['reason'], 'risk' => $c['risk'],
                    'assigned_to' => $assignTo ?: auth()->id(), 'status' => 'open', 'due_on' => (new \DateTimeImmutable(today_local()))->modify("+$dueDays days")->format('Y-m-d'),
                    'created_by' => auth()->id(), 'created_at' => Database::now()]);
                app()->audit()->log('recovery.task_created', 'recovery_task', $id, null, ['member' => $mid, 'reason' => $c['reason'], 'risk' => $c['risk']]);
                $n++;
            } catch (\PDOException $e) {
                if (!str_contains($e->getMessage(), 'rt_one_open')) {
                    throw $e;
                }
            }
        }
        return $n;
    }

    public function tasks(array $f): array
    {
        $w = ['t.organization_id = :org'];
        $p = [];
        $status = $f['status'] ?? 'open';
        if (in_array($status, ['open', 'done', 'discarded'], true)) {
            $w[] = 't.status = :s';
            $p['s'] = $status;
        }
        if (!empty($f['mine'])) {
            $w[] = 't.assigned_to = :u';
            $p['u'] = auth()->id();
        }
        $rows = $this->t->all('SELECT t.*, m.member_number, m.first_name, m.last_name, m.phone, m.whatsapp, m.whatsapp_opt_in, u.name AS assigned_name,
                (SELECT COUNT(*) FROM recovery_contacts c WHERE c.organization_id = t.organization_id AND c.task_id = t.id) AS contacts,
                (SELECT c.result FROM recovery_contacts c WHERE c.organization_id = t.organization_id AND c.task_id = t.id ORDER BY c.id DESC LIMIT 1) AS last_result,
                (SELECT c.next_action FROM recovery_contacts c WHERE c.organization_id = t.organization_id AND c.task_id = t.id ORDER BY c.id DESC LIMIT 1) AS next_action,
                (SELECT c.next_action_on FROM recovery_contacts c WHERE c.organization_id = t.organization_id AND c.task_id = t.id ORDER BY c.id DESC LIMIT 1) AS next_action_on
            FROM recovery_tasks t JOIN members m ON m.id = t.member_id LEFT JOIN users u ON u.id = t.assigned_to
            WHERE ' . implode(' AND ', $w) . ' ORDER BY FIELD(t.risk, \'high\', \'medium\', \'low\'), COALESCE(next_action_on, t.due_on), t.id LIMIT 300', $p);
        return array_values(array_filter($rows, fn ($r) => tenant()->canUseBranch((int) $r['branch_id'])));
    }

    public function contacts(int $taskId): array
    {
        return $this->t->all('SELECT c.*, u.name AS user_name FROM recovery_contacts c JOIN users u ON u.id = c.user_id WHERE c.organization_id = :org AND c.task_id = :t ORDER BY c.id DESC', ['t' => $taskId]);
    }

    /** Registra un contacto. Si el resultado cierra el caso (renovó / no le interesa), la tarea se cierra. */
    public function logContact(int $taskId, array $d): void
    {
        if (!isset(self::CHANNELS[$d['channel'] ?? '']) || !isset(self::RESULTS[$d['result'] ?? ''])) {
            throw new HttpException(422, 'Medio o resultado inválido.');
        }
        $this->db->transaction(function () use ($taskId, $d) {
            $t = $this->t->one('SELECT * FROM recovery_tasks WHERE id = :id AND organization_id = :org FOR UPDATE', ['id' => $taskId]) ?? throw new HttpException(404);
            tenant()->assertBranch((int) $t['branch_id']);
            if ($t['status'] !== 'open') {
                throw new \DomainException('Esta tarea ya está cerrada.');
            }
            $this->t->insert('recovery_contacts', ['task_id' => $taskId, 'member_id' => $t['member_id'], 'contacted_at' => Database::now(), 'user_id' => auth()->id(),
                'channel' => $d['channel'], 'result' => $d['result'], 'notes' => trim((string) ($d['notes'] ?? '')) ?: null,
                'next_action' => trim((string) ($d['next_action'] ?? '')) ?: null, 'next_action_on' => ($d['next_action_on'] ?? '') ?: null]);
            if (in_array($d['result'], ['renovo', 'no_interesado'], true)) {
                $this->t->update('recovery_tasks', ['status' => 'done', 'outcome' => $d['result'], 'closed_at' => Database::now()], ['id' => $taskId]);
            }
            app()->audit()->log('recovery.contact', 'recovery_task', $taskId, null, ['channel' => $d['channel'], 'result' => $d['result']]);
        });
    }

    public function close(int $taskId, string $status, string $outcome): void
    {
        $t = $this->t->findOrFail('recovery_tasks', $taskId);
        tenant()->assertBranch((int) $t['branch_id']);
        if ($t['status'] !== 'open' || !in_array($status, ['done', 'discarded'], true)) {
            throw new \DomainException('Esta tarea ya está cerrada.');
        }
        $this->t->update('recovery_tasks', ['status' => $status, 'outcome' => mb_substr($outcome, 0, 20), 'closed_at' => Database::now()], ['id' => $taskId]);
    }

    /**
     * Tarea diaria: cierra como recuperadas las tareas abiertas cuyo socio ya pagó después de crearse.
     * @return int tareas cerradas
     */
    public function autoClose(int $orgId): int
    {
        return $this->db->query("UPDATE recovery_tasks t SET t.status = 'done', t.outcome = 'renovo', t.closed_at = UTC_TIMESTAMP()
            WHERE t.organization_id = ? AND t.status = 'open' AND EXISTS (SELECT 1 FROM payments p WHERE p.organization_id = t.organization_id
            AND p.member_id = t.member_id AND p.status = 'confirmed' AND p.paid_at >= t.created_at)", [$orgId])->rowCount();
    }

    /** Efectividad: tareas del periodo, contactadas, recuperadas (pagaron después de la tarea) e ingreso recuperado. */
    public function effectiveness(string $from, string $to): array
    {
        $tz = new \DateTimeZone(tenant()->organization()['timezone']);
        $a = (new \DateTimeImmutable("$from 00:00:00", $tz))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $b = (new \DateTimeImmutable("$to 00:00:00", $tz))->modify('+1 day')->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $base = 'FROM recovery_tasks t WHERE t.organization_id = :org AND t.created_at >= :a AND t.created_at < :b';
        $p = ['a' => $a, 'b' => $b];
        $total = (int) $this->t->value("SELECT COUNT(*) $base", $p);
        $contacted = (int) $this->t->value("SELECT COUNT(*) $base AND EXISTS (SELECT 1 FROM recovery_contacts c WHERE c.organization_id = t.organization_id AND c.task_id = t.id)", $p);
        $recovered = (int) $this->t->value("SELECT COUNT(*) $base AND EXISTS (SELECT 1 FROM payments p WHERE p.organization_id = t.organization_id
            AND p.member_id = t.member_id AND p.status = 'confirmed' AND p.paid_at >= t.created_at)", $p);
        $amount = (float) $this->t->value("SELECT COALESCE(SUM(p.amount), 0) FROM payments p JOIN recovery_tasks t ON t.member_id = p.member_id AND t.organization_id = p.organization_id
            WHERE t.organization_id = :org AND t.created_at >= :a AND t.created_at < :b AND p.status = 'confirmed' AND p.paid_at >= t.created_at
            AND p.paid_at <= DATE_ADD(t.created_at, INTERVAL 30 DAY)", $p);
        $byUser = $this->t->all("SELECT u.name, COUNT(DISTINCT t.id) tasks, COUNT(c.id) contacts,
                COUNT(DISTINCT CASE WHEN EXISTS (SELECT 1 FROM payments p WHERE p.organization_id = t.organization_id AND p.member_id = t.member_id AND p.status = 'confirmed' AND p.paid_at >= t.created_at) THEN t.id END) recovered
            FROM recovery_tasks t LEFT JOIN users u ON u.id = t.assigned_to LEFT JOIN recovery_contacts c ON c.task_id = t.id AND c.organization_id = t.organization_id
            WHERE t.organization_id = :org AND t.created_at >= :a AND t.created_at < :b GROUP BY u.name ORDER BY recovered DESC", $p);
        $byChannel = $this->t->all("SELECT c.channel, COUNT(*) n FROM recovery_contacts c WHERE c.organization_id = :org AND c.contacted_at >= :a AND c.contacted_at < :b GROUP BY c.channel ORDER BY n DESC", $p);
        return ['tasks' => $total, 'contacted' => $contacted, 'recovered' => $recovered, 'amount' => round($amount, 2),
            'rate' => $total ? round($recovered / $total * 100, 1) : 0.0, 'by_user' => $byUser, 'by_channel' => $byChannel];
    }
}
