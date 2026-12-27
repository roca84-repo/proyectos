<?php
declare(strict_types=1);

namespace App\Domain\Classes;

use App\Core\Database;
use App\Core\HttpException;
use App\Domain\Memberships\MembershipService;
use App\Domain\Tenancy\TenantDb;

/**
 * Clases y reservaciones.
 *
 * Tres eventos separados:
 *  1. Reserva   → class_bookings.status (booked / waitlist / cancelled / late_cancel / no_show / attended / session_cancelled)
 *  2. Asistencia → class_bookings.attended_at
 *  3. Consumo   → class_consumptions (solo planes por sesiones; por asistencia o como penalización)
 *
 * Sin sobrecupo: cada reserva bloquea la fila de la sesión (SELECT … FOR UPDATE) y la base de datos
 * impide además que booked_count supere capacity (CHECK).
 */
final class ClassService
{
    public const DEFAULT_RULES = [
        'book_ahead_days' => 7,          // con cuántos días de anticipación se puede reservar
        'book_close_minutes' => 0,       // minutos antes del inicio en que se cierra la reserva (portal)
        'cancel_limit_minutes' => 120,   // cancelar después de esto es cancelación tardía
        'late_cancel_consumes' => true,  // la cancelación tardía consume la sesión
        'no_show_consumes' => true,      // la inasistencia consume la sesión
        'no_show_limit' => 3,            // inasistencias en 30 días que bloquean reservas (0 = nunca)
        'block_days' => 7,               // días de bloqueo
        'waitlist' => true,              // lista de espera cuando la clase está llena
        'auto_attend_on_checkin' => true, // al registrar la entrada al gimnasio se marca la asistencia
        'max_active_bookings' => 0,      // reservas futuras simultáneas por socio (0 = sin límite)
    ];

    public const STATUS = [
        'booked' => 'Reservada', 'waitlist' => 'En lista de espera', 'cancelled' => 'Cancelada', 'late_cancel' => 'Cancelación tardía',
        'attended' => 'Asistió', 'no_show' => 'No asistió', 'session_cancelled' => 'Clase cancelada',
    ];

    public function __construct(private Database $db, private TenantDb $t, private MembershipService $ms)
    {
    }

    // ---------- Reglas ----------

    public function rules(?array $org = null): array
    {
        $s = json_decode((string) (($org ?? tenant()->organization())['settings'] ?? '{}'), true) ?: [];
        return array_merge(self::DEFAULT_RULES, array_intersect_key($s['class_rules'] ?? [], self::DEFAULT_RULES));
    }

    public function saveRules(array $d): void
    {
        $r = [];
        foreach (self::DEFAULT_RULES as $k => $def) {
            if (is_bool($def)) {
                $r[$k] = !empty($d[$k]);
                continue;
            }
            $v = (int) ($d[$k] ?? $def);
            $max = ['book_ahead_days' => 60, 'book_close_minutes' => 1440, 'cancel_limit_minutes' => 2880, 'no_show_limit' => 50, 'block_days' => 90, 'max_active_bookings' => 50][$k];
            if ($v < 0 || $v > $max) {
                throw new \DomainException('Valor fuera de rango en las reglas de reservación.');
            }
            $r[$k] = $v;
        }
        if ($r['book_ahead_days'] < 1) {
            throw new \DomainException('Debe poder reservarse al menos con un día de anticipación.');
        }
        $org = $this->db->one('SELECT settings FROM organizations WHERE id = ?', [tenant()->id()]);
        $s = json_decode((string) $org['settings'], true) ?: [];
        $old = $s['class_rules'] ?? null;
        $s['class_rules'] = $r;
        $this->db->update('organizations', ['settings' => json_encode($s), 'updated_at' => Database::now()], ['id' => tenant()->id()]);
        tenant()->refreshOrganization();
        app()->audit()->log('classes.rules_updated', 'organization', tenant()->id(), $old, $r);
    }

    // ---------- Catálogos ----------

    public function activities(bool $activeOnly = false): array
    {
        return $this->t->all('SELECT * FROM activities WHERE organization_id = :org' . ($activeOnly ? " AND status = 'active'" : '') . ' ORDER BY name');
    }

    public function instructors(bool $activeOnly = false): array
    {
        return $this->t->all('SELECT i.*, u.email AS user_email FROM instructors i LEFT JOIN users u ON u.id = i.user_id WHERE i.organization_id = :org'
            . ($activeOnly ? " AND i.status = 'active'" : '') . ' ORDER BY i.name');
    }

    public function saveActivity(?int $id, array $d): int
    {
        $row = ['name' => trim($d['name']), 'description' => trim((string) ($d['description'] ?? '')) ?: null,
            'color' => preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($d['color'] ?? '')) ? $d['color'] : '#2563eb',
            'default_capacity' => (int) $d['default_capacity'], 'default_minutes' => (int) $d['default_minutes'],
            'status' => $d['status'] ?? 'active', 'updated_at' => Database::now()];
        $dup = $this->t->value('SELECT id FROM activities WHERE organization_id = :org AND name = :n AND id <> :id', ['n' => $row['name'], 'id' => $id ?? 0]);
        if ($dup) {
            throw new \DomainException('Ya existe una actividad con ese nombre.');
        }
        if ($id) {
            $old = $this->t->findOrFail('activities', $id);
            $this->t->update('activities', $row, ['id' => $id]);
            app()->audit()->log('activity.updated', 'activity', $id, array_intersect_key($old, $row), $row);
            return $id;
        }
        $id = $this->t->insert('activities', $row + ['created_at' => Database::now()]);
        app()->audit()->log('activity.created', 'activity', $id, null, $row);
        return $id;
    }

    public function saveInstructor(?int $id, array $d): int
    {
        $userId = (int) ($d['user_id'] ?? 0) ?: null;
        if ($userId && !$this->t->value('SELECT id FROM users WHERE id = :u AND organization_id = :org', ['u' => $userId])) {
            throw new \DomainException('Usuario no válido.');
        }
        $row = ['name' => trim($d['name']), 'phone' => trim((string) ($d['phone'] ?? '')) ?: null, 'email' => trim((string) ($d['email'] ?? '')) ?: null,
            'user_id' => $userId, 'status' => $d['status'] ?? 'active', 'updated_at' => Database::now()];
        if ($id) {
            $old = $this->t->findOrFail('instructors', $id);
            $this->t->update('instructors', $row, ['id' => $id]);
            app()->audit()->log('instructor.updated', 'instructor', $id, array_intersect_key($old, $row), $row);
            return $id;
        }
        $id = $this->t->insert('instructors', $row + ['created_at' => Database::now()]);
        app()->audit()->log('instructor.created', 'instructor', $id, null, $row);
        return $id;
    }

    /**
     * Elimina una actividad junto con sus horarios y clases programadas. Si ya tiene reservaciones
     * no se borra (se perdería el historial de asistencias y consumos): se pide inactivarla.
     */
    public function deleteActivity(int $id): array
    {
        $a = $this->t->findOrFail('activities', $id);
        $booked = (int) $this->t->value('SELECT COUNT(*) FROM class_bookings b JOIN class_sessions s ON s.organization_id = b.organization_id AND s.id = b.session_id
            WHERE b.organization_id = :org AND s.activity_id = :a', ['a' => $id]);
        if ($booked) {
            throw new \DomainException("«{$a['name']}» tiene $booked reservaci" . ($booked === 1 ? 'ón' : 'ones') . ' en su historial y no se puede eliminar. '
                . 'Para que ya no aparezca, edítala y márcala como Inactiva.');
        }
        $counts = $this->db->transaction(function () use ($id) {
            $sessions = $this->t->query('DELETE FROM class_sessions WHERE organization_id = :org AND activity_id = :a', ['a' => $id])->rowCount();
            $schedules = $this->t->query('DELETE FROM class_schedules WHERE organization_id = :org AND activity_id = :a', ['a' => $id])->rowCount();
            $this->t->query('DELETE FROM membership_plan_activities WHERE organization_id = :org AND activity_id = :a', ['a' => $id]);
            $this->t->query('DELETE FROM activities WHERE organization_id = :org AND id = :a', ['a' => $id]);
            return ['sessions' => $sessions, 'schedules' => $schedules];
        });
        app()->audit()->log('activity.deleted', 'activity', $id, ['name' => $a['name']] + $counts, null);
        return $a + $counts;
    }

    /** Elimina un instructor: sus horarios y clases (también las pasadas) quedan «sin instructor». */
    public function deleteInstructor(int $id): array
    {
        $i = $this->t->findOrFail('instructors', $id);
        $counts = $this->db->transaction(function () use ($id) {
            $schedules = $this->t->query('UPDATE class_schedules SET instructor_id = NULL WHERE organization_id = :org AND instructor_id = :i', ['i' => $id])->rowCount();
            $sessions = $this->t->query('UPDATE class_sessions SET instructor_id = NULL WHERE organization_id = :org AND instructor_id = :i', ['i' => $id])->rowCount();
            $this->t->query('DELETE FROM instructors WHERE organization_id = :org AND id = :i', ['i' => $id]);
            return ['sessions' => $sessions, 'schedules' => $schedules];
        });
        app()->audit()->log('instructor.deleted', 'instructor', $id, ['name' => $i['name']] + $counts, null);
        return $i + $counts;
    }

    /** Uso de cada actividad/instructor para avisar antes de eliminar. */
    public function usage(string $kind): array
    {
        $col = $kind === 'activity' ? 'activity_id' : 'instructor_id';
        $rows = $this->t->all("SELECT $col AS id, COUNT(*) AS sessions, SUM(starts_at >= UTC_TIMESTAMP()) AS upcoming FROM class_sessions
            WHERE organization_id = :org AND $col IS NOT NULL GROUP BY $col");
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['id']] = ['sessions' => (int) $r['sessions'], 'upcoming' => (int) $r['upcoming'], 'bookings' => 0];
        }
        if ($kind === 'activity') {
            foreach ($this->t->all('SELECT s.activity_id AS id, COUNT(*) AS n FROM class_bookings b JOIN class_sessions s ON s.organization_id = b.organization_id AND s.id = b.session_id
                WHERE b.organization_id = :org GROUP BY s.activity_id') as $r) {
                $out[(int) $r['id']]['bookings'] = (int) $r['n'];
            }
        }
        return $out;
    }

    // ---------- Horarios y sesiones ----------

    private function checkRefs(array $d): void
    {
        tenant()->assertBranch((int) $d['branch_id']);
        $this->t->findOrFail('activities', (int) $d['activity_id']);
        if (!empty($d['instructor_id'])) {
            $this->t->findOrFail('instructors', (int) $d['instructor_id']);
        }
    }

    public function schedules(?int $branchId = null): array
    {
        $p = [];
        $w = '';
        if ($branchId) {
            $w = ' AND s.branch_id = :b';
            $p['b'] = $branchId;
        }
        return $this->t->all("SELECT s.*, a.name AS activity, a.color, i.name AS instructor, b.name AS branch FROM class_schedules s
            JOIN activities a ON a.id = s.activity_id JOIN branches b ON b.id = s.branch_id LEFT JOIN instructors i ON i.id = s.instructor_id
            WHERE s.organization_id = :org AND s.status <> 'archived' $w ORDER BY s.status, s.weekday, s.start_time", $p);
    }

    /**
     * Horarios agrupados: un renglón por horario con todos sus días (cada día es un registro con el mismo group_key).
     * @return list<array> cada grupo trae los datos comunes + 'weekdays' (int[]) + 'id' de su primer día.
     */
    public function scheduleGroups(?int $branchId = null): array
    {
        $groups = [];
        foreach ($this->schedules($branchId) as $row) {
            $key = $row['group_key'] ?: 'id' . $row['id'];
            if (!isset($groups[$key])) {
                $groups[$key] = $row + ['weekdays' => []];
            }
            $groups[$key]['weekdays'][] = (int) $row['weekday'];
        }
        foreach ($groups as &$g) {
            sort($g['weekdays']);
        }
        unset($g);
        $groups = array_values($groups);
        usort($groups, fn ($a, $b) => [$a['status'] !== 'active', $a['weekdays'][0], $a['start_time']] <=> [$b['status'] !== 'active', $b['weekdays'][0], $b['start_time']]);
        return $groups;
    }

    /**
     * Crea o edita un horario con uno o varios días de la semana.
     * Al editar ($id = cualquier día del grupo): los días que siguen se actualizan, los nuevos se crean y los que se quitan
     * se archivan (sus clases futuras sin reservas se cancelan; las que tienen reservas se conservan).
     * @return string group_key
     */
    public function saveScheduleGroup(?int $id, array $d): string
    {
        $days = array_values(array_unique(array_map('intval', (array) ($d['weekdays'] ?? []))));
        sort($days);
        if ($days === [] || array_filter($days, fn ($n) => $n < 1 || $n > 7)) {
            throw new \DomainException('Selecciona al menos un día de la semana.');
        }
        $existing = [];
        if ($id) {
            $base = $this->t->findOrFail('class_schedules', $id);
            if ($base['status'] === 'archived') {
                throw new HttpException(404, 'Horario no encontrado.');
            }
            $group = $base['group_key'];
            if ($group) {
                $rows = $this->t->all("SELECT * FROM class_schedules WHERE organization_id = :org AND group_key = :g AND status <> 'archived' ORDER BY id", ['g' => $group]);
            } else {
                $group = bin2hex(random_bytes(16));
                $rows = [$base];
            }
            foreach ($rows as $row) {
                $existing[(int) $row['weekday']][] = $row;
            }
        } else {
            $group = bin2hex(random_bytes(16));
        }
        $this->db->transaction(function () use ($days, $existing, $d, $group) {
            foreach ($existing as $wd => $rows) {
                foreach ($rows as $i => $row) {
                    if ($i === 0 && in_array($wd, $days, true)) {
                        $this->saveSchedule((int) $row['id'], ['weekday' => $wd] + $d, $group, false);
                    } else {
                        $this->archiveSchedule($row);
                    }
                }
            }
            foreach ($days as $wd) {
                if (!isset($existing[$wd])) {
                    $this->saveSchedule(null, ['weekday' => $wd] + $d, $group, false);
                }
            }
        });
        $this->generate((int) tenant()->id());
        return $group;
    }

    /** Quita un día de un horario: deja de generar clases y cancela las futuras que no tienen reservas. */
    private function archiveSchedule(array $old): void
    {
        $row = ['status' => 'archived', 'updated_at' => Database::now()];
        $this->t->update('class_schedules', $row, ['id' => $old['id']]);
        app()->audit()->log('class_schedule.removed', 'class_schedule', (int) $old['id'], ['status' => $old['status'], 'weekday' => $old['weekday']], $row);
        $this->applyScheduleChange((int) $old['id'], $old, ['status' => 'archived'] + $old);
    }

    public function saveSchedule(?int $id, array $d, ?string $group = null, bool $generate = true): int
    {
        $this->checkRefs($d);
        if (!empty($d['ends_on']) && $d['ends_on'] < $d['starts_on']) {
            throw new \DomainException('La fecha de fin no puede ser anterior al inicio.');
        }
        $row = ['branch_id' => (int) $d['branch_id'], 'activity_id' => (int) $d['activity_id'], 'instructor_id' => (int) ($d['instructor_id'] ?? 0) ?: null,
            'weekday' => (int) $d['weekday'], 'start_time' => $d['start_time'], 'minutes' => (int) $d['minutes'], 'capacity' => (int) $d['capacity'],
            'room' => trim((string) ($d['room'] ?? '')) ?: null, 'starts_on' => $d['starts_on'], 'ends_on' => ($d['ends_on'] ?? '') ?: null,
            'status' => $d['status'] ?? 'active', 'updated_at' => Database::now()];
        if ($id) {
            $old = $this->t->findOrFail('class_schedules', $id);
            $this->t->update('class_schedules', $row + ($group ? ['group_key' => $group] : []), ['id' => $id]);
            app()->audit()->log('class_schedule.updated', 'class_schedule', $id, array_intersect_key($old, $row), $row);
            $this->applyScheduleChange($id, $old, $row);
        } else {
            $id = $this->t->insert('class_schedules', $row + ['group_key' => $group ?? bin2hex(random_bytes(16)), 'created_at' => Database::now()]);
            app()->audit()->log('class_schedule.created', 'class_schedule', $id, null, $row);
        }
        if ($generate) {
            $this->generate((int) tenant()->id());
        }
        return $id;
    }

    /**
     * Cambios en un horario: las sesiones futuras sin reservas se regeneran; las que tienen reservas conservan su hora
     * y solo se actualizan instructor, salón y cupo (sin bajar de lo ya reservado).
     */
    private function applyScheduleChange(int $id, array $old, array $new): void
    {
        $now = Database::now();
        $timeChanged = $old['weekday'] != $new['weekday'] || substr((string) $old['start_time'], 0, 5) !== substr((string) $new['start_time'], 0, 5)
            || $old['minutes'] != $new['minutes'] || $old['branch_id'] != $new['branch_id'] || $old['activity_id'] != $new['activity_id'] || $new['status'] !== 'active';
        foreach ($this->t->all("SELECT * FROM class_sessions WHERE organization_id = :org AND schedule_id = :s AND starts_at > :now AND status = 'scheduled'", ['s' => $id, 'now' => $now]) as $ses) {
            $hasBookings = (bool) $this->t->value("SELECT 1 FROM class_bookings WHERE organization_id = :org AND session_id = :id AND status IN ('booked','waitlist') LIMIT 1", ['id' => $ses['id']]);
            if ($timeChanged && !$hasBookings) {
                // Se desliga del horario y se cancela; generate() crea la nueva.
                $this->t->update('class_sessions', ['status' => 'cancelled', 'schedule_id' => null, 'cancelled_reason' => 'Horario modificado', 'updated_at' => $now], ['id' => $ses['id']]);
                continue;
            }
            $this->t->update('class_sessions', ['instructor_id' => $new['instructor_id'], 'room' => $new['room'],
                'capacity' => max((int) $new['capacity'], (int) $ses['booked_count']), 'updated_at' => $now], ['id' => $ses['id']]);
        }
    }

    /** Genera las sesiones de los próximos días a partir de los horarios activos. Idempotente. */
    public function generate(int $orgId, int $days = 21): int
    {
        $org = $this->db->one('SELECT * FROM organizations WHERE id = ?', [$orgId]);
        $tz = new \DateTimeZone($org['timezone']);
        $utc = new \DateTimeZone('UTC');
        $today = new \DateTimeImmutable('today', $tz);
        $created = 0;
        $schedules = $this->db->all("SELECT * FROM class_schedules WHERE organization_id = ? AND status = 'active'", [$orgId]);
        for ($i = 0; $i <= $days; $i++) {
            $day = $today->modify("+$i days");
            $date = $day->format('Y-m-d');
            foreach ($schedules as $s) {
                if ((int) $day->format('N') !== (int) $s['weekday'] || $date < $s['starts_on'] || ($s['ends_on'] && $date > $s['ends_on'])) {
                    continue;
                }
                $start = new \DateTimeImmutable($date . ' ' . $s['start_time'], $tz);
                if ($start->getTimestamp() < time()) {
                    continue;
                }
                $n = $this->db->query('INSERT IGNORE INTO class_sessions (organization_id, branch_id, activity_id, instructor_id, schedule_id, starts_at, ends_at, capacity, room, status, created_at, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, \'scheduled\', ?, ?)', [$orgId, $s['branch_id'], $s['activity_id'], $s['instructor_id'], $s['id'],
                    $start->setTimezone($utc)->format('Y-m-d H:i:s'), $start->modify('+' . (int) $s['minutes'] . ' minutes')->setTimezone($utc)->format('Y-m-d H:i:s'),
                    $s['capacity'], $s['room'], Database::now(), Database::now()])->rowCount();
                $created += $n;
            }
        }
        return $created;
    }

    /** Sesión individual (no recurrente), p. ej. un entrenamiento personalizado. */
    public function createSession(array $d): int
    {
        $this->checkRefs($d);
        $tz = new \DateTimeZone(tenant()->organization()['timezone']);
        $start = new \DateTimeImmutable($d['date'] . ' ' . $d['start_time'], $tz);
        if ($start->getTimestamp() < time()) {
            throw new \DomainException('La sesión debe ser en el futuro.');
        }
        $utc = new \DateTimeZone('UTC');
        $row = ['branch_id' => (int) $d['branch_id'], 'activity_id' => (int) $d['activity_id'], 'instructor_id' => (int) ($d['instructor_id'] ?? 0) ?: null,
            'starts_at' => $start->setTimezone($utc)->format('Y-m-d H:i:s'), 'ends_at' => $start->modify('+' . (int) $d['minutes'] . ' minutes')->setTimezone($utc)->format('Y-m-d H:i:s'),
            'capacity' => (int) $d['capacity'], 'room' => trim((string) ($d['room'] ?? '')) ?: null, 'notes' => trim((string) ($d['notes'] ?? '')) ?: null,
            'status' => 'scheduled', 'created_at' => Database::now(), 'updated_at' => Database::now()];
        $id = $this->t->insert('class_sessions', $row);
        app()->audit()->log('class_session.created', 'class_session', $id, null, $row);
        return $id;
    }

    public function updateSession(int $id, array $d): void
    {
        $this->db->transaction(function () use ($id, $d) {
            $s = $this->lockSession($id);
            if ($s['status'] !== 'scheduled') {
                throw new \DomainException('La clase está cancelada.');
            }
            if (!empty($d['instructor_id'])) {
                $this->t->findOrFail('instructors', (int) $d['instructor_id']);
            }
            $cap = (int) $d['capacity'];
            if ($cap < (int) $s['booked_count']) {
                throw new \DomainException("No se puede bajar el cupo a $cap: ya hay {$s['booked_count']} reservas.");
            }
            $row = ['instructor_id' => (int) ($d['instructor_id'] ?? 0) ?: null, 'capacity' => $cap, 'room' => trim((string) ($d['room'] ?? '')) ?: null,
                'notes' => trim((string) ($d['notes'] ?? '')) ?: null, 'updated_at' => Database::now()];
            $this->t->update('class_sessions', $row, ['id' => $id]);
            app()->audit()->log('class_session.updated', 'class_session', $id, array_intersect_key($s, $row), $row);
            // Si se amplió el cupo, entra la lista de espera.
            for ($i = (int) $s['booked_count']; $i < $cap; $i++) {
                if (!$this->promote($id)) {
                    break;
                }
            }
        });
    }

    public function cancelSession(int $id, string $reason): int
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw new \DomainException('Escribe el motivo de la cancelación.');
        }
        return $this->db->transaction(function () use ($id, $reason) {
            $s = $this->lockSession($id);
            if ($s['status'] === 'cancelled') {
                throw new \DomainException('La clase ya estaba cancelada.');
            }
            if (strtotime($s['starts_at'] . ' UTC') < time()) {
                throw new \DomainException('La clase ya empezó; no se puede cancelar.');
            }
            $n = $this->t->query("UPDATE class_bookings SET status = 'session_cancelled', cancelled_at = :now, updated_at = :now2
                WHERE organization_id = :org AND session_id = :id AND status IN ('booked','waitlist')", ['now' => Database::now(), 'now2' => Database::now(), 'id' => $id])->rowCount();
            $this->t->update('class_sessions', ['status' => 'cancelled', 'booked_count' => 0, 'cancelled_reason' => mb_substr($reason, 0, 255), 'updated_at' => Database::now()], ['id' => $id]);
            app()->audit()->log('class_session.cancelled', 'class_session', $id, null, ['reason' => $reason, 'bookings_affected' => $n]);
            return $n;
        });
    }

    private function lockSession(int $id): array
    {
        $s = $this->t->one('SELECT * FROM class_sessions WHERE id = :id AND organization_id = :org FOR UPDATE', ['id' => $id]);
        if (!$s) {
            throw new HttpException(404, 'Clase no encontrada.');
        }
        return $s;
    }

    public function session(int $id): array
    {
        $s = $this->t->one('SELECT s.*, a.name AS activity, a.color, i.name AS instructor, b.name AS branch FROM class_sessions s
            JOIN activities a ON a.id = s.activity_id JOIN branches b ON b.id = s.branch_id LEFT JOIN instructors i ON i.id = s.instructor_id
            WHERE s.id = :id AND s.organization_id = :org', ['id' => $id]);
        if (!$s) {
            throw new HttpException(404, 'Clase no encontrada.');
        }
        return $s;
    }

    /** Sesiones entre dos fechas locales (agenda). */
    public function sessions(string $from, string $to, ?int $branchId = null, ?int $memberId = null): array
    {
        $tz = new \DateTimeZone(tenant()->organization()['timezone']);
        $utc = new \DateTimeZone('UTC');
        $p = ['a' => (new \DateTimeImmutable("$from 00:00:00", $tz))->setTimezone($utc)->format('Y-m-d H:i:s'),
            'b' => (new \DateTimeImmutable("$to 23:59:59", $tz))->setTimezone($utc)->format('Y-m-d H:i:s')];
        $w = '';
        if ($branchId) {
            $w .= ' AND s.branch_id = :br';
            $p['br'] = $branchId;
        } elseif (!tenant()->hasAllBranches()) {
            $w .= ' AND s.branch_id IN (' . (implode(',', tenant()->allowedBranchIds()) ?: '0') . ')';
        }
        $mine = '';
        if ($memberId) {
            $mine = ', (SELECT status FROM class_bookings x WHERE x.session_id = s.id AND x.member_id = :m) AS my_status,
                (SELECT id FROM class_bookings x WHERE x.session_id = s.id AND x.member_id = :m2) AS my_booking';
            $p['m'] = $memberId;
            $p['m2'] = $memberId;
        }
        return $this->t->all("SELECT s.*, a.name AS activity, a.color, i.name AS instructor, b.name AS branch,
                (SELECT COUNT(*) FROM class_bookings w WHERE w.session_id = s.id AND w.status = 'waitlist') AS waitlist_count $mine
            FROM class_sessions s JOIN activities a ON a.id = s.activity_id JOIN branches b ON b.id = s.branch_id LEFT JOIN instructors i ON i.id = s.instructor_id
            WHERE s.organization_id = :org AND s.starts_at BETWEEN :a AND :b $w ORDER BY s.starts_at, a.name", $p);
    }

    public function roster(int $sessionId): array
    {
        return $this->t->all("SELECT k.*, m.member_number, m.first_name, m.last_name, m.photo_path, m.phone,
                (SELECT reason FROM class_consumptions c WHERE c.booking_id = k.id) AS consumed
            FROM class_bookings k JOIN members m ON m.id = k.member_id
            WHERE k.organization_id = :org AND k.session_id = :s
            ORDER BY FIELD(k.status, 'attended','booked','waitlist','no_show','late_cancel','cancelled','session_cancelled'), k.waitlist_at, k.booked_at, m.first_name",
            ['s' => $sessionId]);
    }

    // ---------- Reservas ----------

    /**
     * ¿Puede este socio reservar esta sesión? Regresa la membresía con la que reservaría.
     * Portal: reglas completas. Recepción: puede reservar fuera de la ventana de anticipación y con saldo pendiente.
     */
    public function eligibility(array $s, int $memberId, string $source): array
    {
        $member = $this->t->findOrFail('members', $memberId);
        $rules = $this->rules();
        $tz = new \DateTimeZone(tenant()->organization()['timezone']);
        $start = (new \DateTimeImmutable($s['starts_at'], new \DateTimeZone('UTC')))->setTimezone($tz);
        if ($s['status'] !== 'scheduled') {
            return ['ok' => false, 'reason' => 'La clase fue cancelada.'];
        }
        if (strtotime($s['ends_at'] . ' UTC') < time()) {
            return ['ok' => false, 'reason' => 'La clase ya terminó.'];
        }
        if ($source === 'portal') {
            if ($start->getTimestamp() - $rules['book_close_minutes'] * 60 < time()) {
                return ['ok' => false, 'reason' => 'La reservación para esta clase ya cerró.'];
            }
            if ($start->getTimestamp() > time() + $rules['book_ahead_days'] * 86400) {
                return ['ok' => false, 'reason' => "Solo puedes reservar con {$rules['book_ahead_days']} día(s) de anticipación."];
            }
            if ($member['booking_blocked_until'] && $member['booking_blocked_until'] >= today_local()) {
                return ['ok' => false, 'reason' => 'Tus reservas están suspendidas hasta el ' . local_date($member['booking_blocked_until']) . ' por inasistencias. Acude a recepción.'];
            }
            if ($rules['max_active_bookings'] > 0) {
                $active = (int) $this->t->value("SELECT COUNT(*) FROM class_bookings k JOIN class_sessions s ON s.id = k.session_id
                    WHERE k.organization_id = :org AND k.member_id = :m AND k.status IN ('booked','waitlist') AND s.starts_at > :now", ['m' => $memberId, 'now' => Database::now()]);
                if ($active >= $rules['max_active_bookings']) {
                    return ['ok' => false, 'reason' => "Puedes tener máximo {$rules['max_active_bookings']} reservas activas."];
                }
            }
        }
        $right = $this->ms->accessRight($memberId, (int) $s['branch_id'], $start);
        if ($right['color'] === 'red' || ($right['color'] === 'yellow' && $source === 'portal')) {
            return ['ok' => false, 'reason' => $source === 'portal' && $right['color'] === 'yellow'
                ? 'Tienes un saldo pendiente. Acude a recepción para reservar.' : implode('. ', $right['reasons'])];
        }
        $mm = $right['membership'];
        $planId = (int) $mm['membership_plan_id'];
        $limited = (bool) $this->t->value('SELECT 1 FROM membership_plan_activities WHERE organization_id = :org AND membership_plan_id = :p LIMIT 1', ['p' => $planId]);
        if ($limited && !$this->t->value('SELECT 1 FROM membership_plan_activities WHERE organization_id = :org AND membership_plan_id = :p AND activity_id = :a', ['p' => $planId, 'a' => $s['activity_id']])) {
            return ['ok' => false, 'reason' => 'Tu plan no incluye esta actividad.'];
        }
        if ($mm['session_limit'] !== null) {
            $pending = (int) $this->t->value("SELECT COUNT(*) FROM class_bookings k WHERE k.organization_id = :org AND k.member_membership_id = :mm
                AND k.status IN ('booked','waitlist') AND k.session_id <> :s AND NOT EXISTS (SELECT 1 FROM class_consumptions c WHERE c.booking_id = k.id)", ['mm' => $mm['id'], 's' => $s['id']]);
            if ((int) $mm['sessions_used'] + $pending >= (int) $mm['session_limit']) {
                return ['ok' => false, 'reason' => 'Ya no te quedan sesiones disponibles en tu paquete (contando tus reservas pendientes).'];
            }
        }
        return ['ok' => true, 'membership' => $mm, 'warning' => $right['color'] === 'yellow' ? implode('. ', $right['reasons']) : null];
    }

    /**
     * Reserva. Bloquea la sesión: dos reservas simultáneas del último lugar nunca entran las dos.
     * @return array{status:string, booking_id:int, position?:int, warning?:?string}
     */
    public function book(int $sessionId, int $memberId, string $source): array
    {
        $rules = $this->rules();
        return $this->db->transaction(function () use ($sessionId, $memberId, $source, $rules) {
            $s = $this->lockSession($sessionId);
            $existing = $this->t->one('SELECT * FROM class_bookings WHERE organization_id = :org AND session_id = :s AND member_id = :m FOR UPDATE', ['s' => $sessionId, 'm' => $memberId]);
            if ($existing && in_array($existing['status'], ['booked', 'waitlist', 'attended'], true)) {
                throw new \DomainException($existing['status'] === 'waitlist' ? 'Ya estás en la lista de espera de esta clase.' : 'Ya tienes lugar en esta clase.');
            }
            $el = $this->eligibility($s, $memberId, $source);
            if (!$el['ok']) {
                throw new \DomainException($el['reason']);
            }
            $now = Database::now();
            $full = (int) $s['booked_count'] >= (int) $s['capacity'];
            if ($full && !$rules['waitlist']) {
                throw new \DomainException('La clase está llena.');
            }
            $status = $full ? 'waitlist' : 'booked';
            $row = ['member_membership_id' => $el['membership']['id'], 'status' => $status, 'booked_at' => $full ? null : $now, 'waitlist_at' => $full ? $now : null,
                'cancelled_at' => null, 'attended_at' => null, 'source' => $source, 'created_by' => auth()->id(), 'updated_at' => $now];
            if ($existing) {
                $this->t->update('class_bookings', $row, ['id' => $existing['id']]);
                $id = (int) $existing['id'];
            } else {
                $id = $this->t->insert('class_bookings', $row + ['session_id' => $sessionId, 'member_id' => $memberId, 'created_at' => $now]);
            }
            if (!$full) {
                $this->t->query('UPDATE class_sessions SET booked_count = booked_count + 1, updated_at = :now WHERE id = :id AND organization_id = :org', ['now' => $now, 'id' => $sessionId]);
            }
            app()->audit()->log($full ? 'class_booking.waitlisted' : 'class_booking.booked', 'class_booking', $id, null,
                ['session_id' => $sessionId, 'member_id' => $memberId, 'source' => $source], origin: $source === 'portal' ? 'portal' : 'web');
            $out = ['status' => $status, 'booking_id' => $id, 'warning' => $el['warning'] ?? null];
            if (!$full) {
                app()->make(\App\Domain\Messaging\MessageService::class)->onBooking(tenant()->id(), $id);
            }
            if ($full) {
                $out['position'] = (int) $this->t->value("SELECT COUNT(*) FROM class_bookings WHERE organization_id = :org AND session_id = :s AND status = 'waitlist' AND waitlist_at <= :at", ['s' => $sessionId, 'at' => $now]);
            }
            return $out;
        });
    }

    /** Cancela una reserva o sale de la lista de espera. Si libera un lugar, entra el primero de la lista. */
    public function cancel(int $bookingId, string $source, ?int $memberId = null): string
    {
        $rules = $this->rules();
        return $this->db->transaction(function () use ($bookingId, $source, $memberId, $rules) {
            $b = $this->t->one('SELECT * FROM class_bookings WHERE id = :id AND organization_id = :org', ['id' => $bookingId]);
            if (!$b || ($memberId !== null && (int) $b['member_id'] !== $memberId)) {
                throw new HttpException(404, 'Reserva no encontrada.');
            }
            $s = $this->lockSession((int) $b['session_id']);
            $b = $this->t->one('SELECT * FROM class_bookings WHERE id = :id AND organization_id = :org FOR UPDATE', ['id' => $bookingId]);
            if (!in_array($b['status'], ['booked', 'waitlist'], true)) {
                throw new \DomainException('Esta reserva ya no se puede cancelar.');
            }
            $start = strtotime($s['starts_at'] . ' UTC');
            if ($source === 'portal' && $start < time()) {
                throw new \DomainException('La clase ya empezó.');
            }
            $now = Database::now();
            if ($b['status'] === 'waitlist') {
                $this->t->update('class_bookings', ['status' => 'cancelled', 'cancelled_at' => $now, 'updated_at' => $now], ['id' => $bookingId]);
                app()->audit()->log('class_booking.waitlist_left', 'class_booking', $bookingId, null, ['source' => $source]);
                return 'cancelled';
            }
            // Recepción puede cancelar sin penalización (por ejemplo, por una causa justificada).
            $late = $source === 'portal' && $start - $rules['cancel_limit_minutes'] * 60 < time();
            $status = $late ? 'late_cancel' : 'cancelled';
            $this->t->update('class_bookings', ['status' => $status, 'cancelled_at' => $now, 'updated_at' => $now], ['id' => $bookingId]);
            $this->t->query('UPDATE class_sessions SET booked_count = booked_count - 1, updated_at = :now WHERE id = :id AND organization_id = :org', ['now' => $now, 'id' => $s['id']]);
            if ($late && $rules['late_cancel_consumes']) {
                $this->consume($b, 'late_cancel');
            }
            app()->audit()->log('class_booking.' . $status, 'class_booking', $bookingId, null, ['source' => $source], origin: $source === 'portal' ? 'portal' : 'web');
            if ($start > time()) {
                $this->promote((int) $s['id']);
            }
            return $status;
        });
    }

    /** Pasa al primero de la lista de espera que siga siendo elegible. Debe llamarse con la sesión bloqueada. */
    private function promote(int $sessionId): bool
    {
        $s = $this->t->one('SELECT * FROM class_sessions WHERE id = :id AND organization_id = :org', ['id' => $sessionId]);
        if ((int) $s['booked_count'] >= (int) $s['capacity']) {
            return false;
        }
        foreach ($this->t->all("SELECT * FROM class_bookings WHERE organization_id = :org AND session_id = :s AND status = 'waitlist' ORDER BY waitlist_at, id", ['s' => $sessionId]) as $w) {
            $el = $this->eligibility($s, (int) $w['member_id'], 'staff');
            if (!$el['ok']) {
                $this->t->update('class_bookings', ['status' => 'cancelled', 'cancelled_at' => Database::now(), 'updated_at' => Database::now()], ['id' => $w['id']]);
                app()->audit()->log('class_booking.waitlist_dropped', 'class_booking', $w['id'], null, ['reason' => $el['reason']]);
                continue;
            }
            $this->t->update('class_bookings', ['status' => 'booked', 'booked_at' => Database::now(), 'member_membership_id' => $el['membership']['id'], 'updated_at' => Database::now()], ['id' => $w['id']]);
            // Pasó de la lista de espera a reservado: se le avisa.
            app()->make(\App\Domain\Messaging\MessageService::class)->onBooking(tenant()->id(), (int) $w['id']);
            $this->t->query('UPDATE class_sessions SET booked_count = booked_count + 1, updated_at = :now WHERE id = :id AND organization_id = :org', ['now' => Database::now(), 'id' => $sessionId]);
            app()->audit()->log('class_booking.promoted', 'class_booking', $w['id'], null, ['session_id' => $sessionId]);
            return true;
        }
        return false;
    }

    // ---------- Asistencia y consumo ----------

    /** Marca (o desmarca) la asistencia de una reserva. */
    public function setAttendance(int $bookingId, bool $attended): void
    {
        $this->db->transaction(function () use ($bookingId, $attended) {
            $b = $this->t->one('SELECT * FROM class_bookings WHERE id = :id AND organization_id = :org FOR UPDATE', ['id' => $bookingId]);
            if (!$b) {
                throw new HttpException(404);
            }
            $s = $this->session((int) $b['session_id']);
            if ($s['status'] !== 'scheduled') {
                throw new \DomainException('La clase fue cancelada.');
            }
            if (strtotime($s['starts_at'] . ' UTC') > time() + 3600) {
                throw new \DomainException('La asistencia se toma a partir de una hora antes de la clase.');
            }
            $now = Database::now();
            if ($attended) {
                if (!in_array($b['status'], ['booked', 'no_show'], true)) {
                    throw new \DomainException('Solo se marca asistencia de reservas confirmadas.');
                }
                $this->t->update('class_bookings', ['status' => 'attended', 'attended_at' => $now, 'updated_at' => $now], ['id' => $bookingId]);
                $this->consume($b, 'attended');
                app()->audit()->log('class_booking.attended', 'class_booking', $bookingId);
            } else {
                if ($b['status'] !== 'attended') {
                    return;
                }
                $this->t->update('class_bookings', ['status' => 'booked', 'attended_at' => null, 'updated_at' => $now], ['id' => $bookingId]);
                $this->refund($b, 'Asistencia desmarcada');
                app()->audit()->log('class_booking.attendance_removed', 'class_booking', $bookingId);
            }
        });
    }

    /** Al registrar la entrada al gimnasio: si tiene una clase reservada por empezar en esa sucursal, se marca su asistencia. */
    public function autoAttend(int $memberId, int $branchId): ?int
    {
        if (!$this->rules()['auto_attend_on_checkin']) {
            return null;
        }
        $id = $this->t->value("SELECT k.id FROM class_bookings k JOIN class_sessions s ON s.id = k.session_id
            WHERE k.organization_id = :org AND k.member_id = :m AND k.status = 'booked' AND s.branch_id = :b AND s.status = 'scheduled'
              AND s.starts_at BETWEEN :a AND :z ORDER BY s.starts_at LIMIT 1",
            ['m' => $memberId, 'b' => $branchId, 'a' => gmdate('Y-m-d H:i:s', time() - 20 * 60), 'z' => gmdate('Y-m-d H:i:s', time() + 60 * 60)]);
        if ($id) {
            $this->setAttendance((int) $id, true);
        }
        return $id ? (int) $id : null;
    }

    /** Registra el consumo de una sesión del paquete (solo planes por sesiones; una vez por reserva). */
    private function consume(array $b, string $reason): void
    {
        if (!$b['member_membership_id']) {
            return;
        }
        $mm = $this->t->one('SELECT * FROM member_memberships WHERE id = :id AND organization_id = :org FOR UPDATE', ['id' => $b['member_membership_id']]);
        if (!$mm || $mm['session_limit'] === null || $this->t->value('SELECT 1 FROM class_consumptions WHERE booking_id = :b AND organization_id = :org', ['b' => $b['id']])) {
            return;
        }
        $this->t->insert('class_consumptions', ['booking_id' => $b['id'], 'member_membership_id' => $mm['id'], 'reason' => $reason, 'created_at' => Database::now()]);
        $this->t->update('member_memberships', ['sessions_used' => min((int) $mm['session_limit'], (int) $mm['sessions_used'] + 1), 'updated_at' => Database::now()], ['id' => $mm['id']]);
    }

    /** Devuelve una sesión consumida por error (el consumo queda en el historial; se descuenta del contador). */
    private function refund(array $b, string $why): void
    {
        $c = $this->t->one('SELECT * FROM class_consumptions WHERE booking_id = :b AND organization_id = :org', ['b' => $b['id']]);
        if (!$c) {
            return;
        }
        $mm = $this->t->one('SELECT * FROM member_memberships WHERE id = :id AND organization_id = :org FOR UPDATE', ['id' => $c['member_membership_id']]);
        $this->t->update('member_memberships', ['sessions_used' => max(0, (int) $mm['sessions_used'] - 1), 'updated_at' => Database::now()], ['id' => $mm['id']]);
        app()->audit()->log('class_consumption.refunded', 'class_booking', $b['id'], null, ['reason' => $why]);
    }

    /**
     * Tarea periódica: cierra las clases terminadas. Reservas sin asistencia → inasistencia (con su penalización),
     * lista de espera → cancelada, y bloqueo de reservas si el socio acumula inasistencias.
     */
    public function closeFinished(): array
    {
        $out = ['sessions' => 0, 'no_shows' => 0, 'blocked' => 0];
        $due = $this->db->all("SELECT s.id, s.organization_id FROM class_sessions s WHERE s.status = 'scheduled' AND s.closed_at IS NULL AND s.ends_at < ?",
            [gmdate('Y-m-d H:i:s', time() - 30 * 60)]);
        foreach ($due as $row) {
            $org = $this->db->one('SELECT * FROM organizations WHERE id = ?', [$row['organization_id']]);
            $ctx = tenant();
            $had = $ctx->has() ? [$ctx->organization(), $ctx->allowedBranchIds(), $ctx->hasAllBranches(), $ctx->branchId()] : null;
            $ctx->set($org, [], true, null);
            try {
                $rules = $this->rules($org);
                $this->db->transaction(function () use ($row, $rules, &$out) {
                    $this->lockSession((int) $row['id']);
                    $now = Database::now();
                    foreach ($this->t->all("SELECT * FROM class_bookings WHERE organization_id = :org AND session_id = :s AND status = 'booked'", ['s' => $row['id']]) as $b) {
                        $this->t->update('class_bookings', ['status' => 'no_show', 'updated_at' => $now], ['id' => $b['id']]);
                        if ($rules['no_show_consumes']) {
                            $this->consume($b, 'no_show');
                        }
                        $out['no_shows']++;
                        if ($rules['no_show_limit'] > 0) {
                            $count = (int) $this->t->value("SELECT COUNT(*) FROM class_bookings WHERE organization_id = :org AND member_id = :m AND status = 'no_show' AND updated_at >= :since",
                                ['m' => $b['member_id'], 'since' => gmdate('Y-m-d H:i:s', time() - 30 * 86400)]);
                            if ($count >= $rules['no_show_limit']) {
                                $until = (new \DateTimeImmutable(today_local()))->modify('+' . $rules['block_days'] . ' days')->format('Y-m-d');
                                $this->t->update('members', ['booking_blocked_until' => $until], ['id' => $b['member_id']]);
                                app()->audit()->log('member.booking_blocked', 'member', $b['member_id'], null, ['until' => $until, 'no_shows' => $count], origin: 'cron');
                                $out['blocked']++;
                            }
                        }
                    }
                    $this->t->query("UPDATE class_bookings SET status = 'cancelled', cancelled_at = :now, updated_at = :now2 WHERE organization_id = :org AND session_id = :s AND status = 'waitlist'",
                        ['now' => $now, 'now2' => $now, 's' => $row['id']]);
                    $this->t->update('class_sessions', ['closed_at' => $now], ['id' => $row['id']]);
                    $out['sessions']++;
                });
            } finally {
                $had ? $ctx->set(...$had) : $ctx->clear();
            }
        }
        return $out;
    }

    public function unblock(int $memberId): void
    {
        $this->t->findOrFail('members', $memberId);
        $this->t->update('members', ['booking_blocked_until' => null], ['id' => $memberId]);
        app()->audit()->log('member.booking_unblocked', 'member', $memberId);
    }

    public function planActivities(int $planId): array
    {
        return array_map('intval', array_column($this->t->all('SELECT activity_id FROM membership_plan_activities WHERE organization_id = :org AND membership_plan_id = :p', ['p' => $planId]), 'activity_id'));
    }

    public function setPlanActivities(int $planId, array $ids): void
    {
        $valid = array_map('intval', array_column($this->activities(), 'id'));
        $ids = array_values(array_intersect($valid, array_map('intval', $ids)));
        $this->t->query('DELETE FROM membership_plan_activities WHERE organization_id = :org AND membership_plan_id = :p', ['p' => $planId]);
        foreach ($ids as $a) {
            $this->t->insert('membership_plan_activities', ['membership_plan_id' => $planId, 'activity_id' => $a]);
        }
    }
}
