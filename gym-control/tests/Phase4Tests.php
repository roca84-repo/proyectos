<?php
declare(strict_types=1);

namespace Tests;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Domain\Classes\ClassService;
use App\Domain\Tenancy\TenantContext;

/** Utilidades de la Fase 4: clases, reservaciones y portal del socio. */
abstract class Phase4Case extends Phase3Case
{
    protected static array $p4 = [];

    protected function cs(): ClassService
    {
        return $this->app->make(ClassService::class);
    }

    /** Ejecuta con la empresa A como contexto (servicios de dominio directos). */
    protected function inOrg(int $org, callable $fn): mixed
    {
        $ctx = $this->app->make(TenantContext::class);
        $ctx->set($this->db->one('SELECT * FROM organizations WHERE id = ?', [$org]), [], true, null);
        try {
            return $fn();
        } finally {
            $ctx->clear();
        }
    }

    protected function setup4(): array
    {
        if (self::$p4) {
            return self::$p4;
        }
        $s3 = $this->setup3();
        $a = $this->owner('a');
        $a->post('/app/classes/activities', ['name' => 'CrossFit', 'default_capacity' => '2', 'default_minutes' => '60', 'color' => '#ef4444', 'status' => 'active']);
        $a->post('/app/classes/activities', ['name' => 'Yoga', 'default_capacity' => '10', 'default_minutes' => '60', 'status' => 'active']);
        $cf = (int) $this->db->value("SELECT id FROM activities WHERE name = 'CrossFit' AND organization_id = ?", [Fixtures::$f['orgA']]);
        $yoga = (int) $this->db->value("SELECT id FROM activities WHERE name = 'Yoga' AND organization_id = ?", [Fixtures::$f['orgA']]);
        $this->assertTrue($cf > 0 && $yoga > 0, 'Actividades creadas (' . json_encode($a->flash()) . ')');
        $a->post('/app/classes/instructors', ['name' => 'Coach Rita', 'phone' => '5512345678', 'status' => 'active']);
        $ins = (int) $this->db->value("SELECT id FROM instructors WHERE name = 'Coach Rita'");
        // Horario: mañana a las 07:00, cupo 2.
        $tz = new \DateTimeZone('America/Mexico_City');
        $tomorrow = new \DateTimeImmutable('tomorrow', $tz);
        $a->post('/app/classes/schedules', ['branch_id' => (string) $s3['branch1'], 'activity_id' => (string) $cf, 'instructor_id' => (string) $ins,
            'weekday' => $tomorrow->format('N'), 'start_time' => '07:00', 'minutes' => '60', 'capacity' => '2', 'starts_on' => today_local('America/Mexico_City'), 'status' => 'active']);
        $sched = (int) $this->db->value('SELECT id FROM class_schedules WHERE activity_id = ?', [$cf]);
        $this->assertTrue($sched > 0, 'Horario creado (' . json_encode($a->flash()) . ')');
        $session = (int) $this->db->value('SELECT id FROM class_sessions WHERE schedule_id = ? AND starts_at = ?',
            [$sched, $tomorrow->setTime(7, 0)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')]);
        $this->assertTrue($session > 0, 'El horario generó la clase de mañana');
        // Plan por sesiones (3 clases) solo de Yoga y CrossFit; socio con ese plan.
        $pack = $this->plan($a, 'Paquete 3 clases', 300, ['duration_type' => 'sessions', 'duration_days' => '30', 'session_limit' => '3', 'activity_ids' => [(string) $cf, (string) $yoga]]);
        $onlyYoga = $this->plan($a, 'Solo Yoga', 250, ['activity_ids' => [(string) $yoga]]);
        $mk = function (string $first, int $plan) use ($a) {
            $id = $this->member($a, $first, 'Clases');
            $a->post("/app/members/$id/memberships", ['membership_plan_id' => (string) $plan, 'starts_on' => today_local('America/Mexico_City')]);
            $rec = $this->rec($id);
            $this->openCash($a);
            $this->pay($a, $id, (float) $rec['balance'], 'cash', [(int) $rec['id']]);
            return $id;
        };
        self::$p4 = $s3 + ['cf' => $cf, 'yoga' => $yoga, 'ins' => $ins, 'sched' => $sched, 'session' => $session, 'pack' => $pack,
            'm_pack' => $mk('Paco', $pack), 'm_yoga' => $mk('Yolanda', $onlyYoga), 'm1' => $mk('Uno', $pack), 'm2' => $mk('Dos', $pack), 'm3' => $mk('Tres', $pack)];
        return self::$p4;
    }

    /** Sesión de CrossFit en la sucursal 1 a la hora indicada (UTC relativa a ahora). */
    protected function sessionAt(int $offsetSeconds, int $capacity = 5, int $minutes = 60): int
    {
        $s = $this->setup4();
        $start = time() + $offsetSeconds;
        return $this->db->insert('class_sessions', ['organization_id' => Fixtures::$f['orgA'], 'branch_id' => $s['branch1'], 'activity_id' => $s['cf'],
            'starts_at' => gmdate('Y-m-d H:i:s', $start), 'ends_at' => gmdate('Y-m-d H:i:s', $start + $minutes * 60), 'capacity' => $capacity,
            'status' => 'scheduled', 'created_at' => Database::now(), 'updated_at' => Database::now()]);
    }

    protected function portal(string $method, string $path, ?string $cred, array $body = [], array $query = []): Response
    {
        $this->app->resetRequestState();
        $server = ['REMOTE_ADDR' => '10.60.' . random_int(1, 250) . '.' . random_int(1, 250), 'HTTP_USER_AGENT' => 'Telefono', 'HTTP_HOST' => 'localhost'];
        if ($cred) {
            $server['HTTP_COOKIE'] = 'gc_cred=' . $cred;
        }
        return $this->app->handle(new Request($method, $path, $query, $body, $server));
    }

    protected function csrfFor(string $cred): string
    {
        return hash_hmac('sha256', 'portal-csrf|' . $cred, (string) $this->app->config('key'));
    }
}

final class ClassesTest extends Phase4Case
{
    public function testScheduleGeneratesSessionsIdempotently(): void
    {
        $s = $this->setup4();
        $before = (int) $this->db->value('SELECT COUNT(*) FROM class_sessions WHERE schedule_id = ?', [$s['sched']]);
        $this->assertTrue($before >= 3, 'Se generan varias semanas de clases');
        $this->cs()->generate(Fixtures::$f['orgA']);
        $this->assertSame($before, (int) $this->db->value('SELECT COUNT(*) FROM class_sessions WHERE schedule_id = ?', [$s['sched']]), 'Volver a generar no duplica');
        $this->assertSame('#ef4444', $this->db->value('SELECT color FROM activities WHERE id = ?', [$s['cf']]), 'Color de la actividad');
    }

    public function testScheduleWithSeveralWeekdays(): void
    {
        $s = $this->setup4();
        $a = $this->owner('a');
        $org = Fixtures::$f['orgA'];
        $tz = new \DateTimeZone('America/Mexico_City');
        $base = ['branch_id' => (string) $s['branch1'], 'activity_id' => (string) $s['yoga'], 'start_time' => '20:30', 'minutes' => '60',
            'capacity' => '1', 'starts_on' => today_local('America/Mexico_City'), 'status' => 'active'];
        $a->post('/app/classes/schedules', $base + ['weekdays' => []]);
        $this->assertSame(0, (int) $this->db->value("SELECT COUNT(*) FROM class_schedules WHERE organization_id = ? AND start_time = '20:30:00'", [$org]), 'Sin días no se crea');
        $a->post('/app/classes/schedules', $base + ['weekdays' => ['1', '3', '5']]);
        $rows = $this->db->all("SELECT * FROM class_schedules WHERE organization_id = ? AND start_time = '20:30:00' ORDER BY weekday", [$org]);
        $this->assertSame([1, 3, 5], array_map(fn ($r) => (int) $r['weekday'], $rows), 'Un registro por día marcado');
        $this->assertSame(1, count(array_unique(array_column($rows, 'group_key'))), 'Los tres días forman un solo horario');
        $ids = array_column($rows, 'id');
        $days = $this->db->all('SELECT starts_at FROM class_sessions WHERE schedule_id IN (' . implode(',', $ids) . ')');
        $wds = array_unique(array_map(fn ($r) => (int) (new \DateTimeImmutable($r['starts_at'], new \DateTimeZone('UTC')))->setTimezone($tz)->format('N'), $days));
        sort($wds);
        $this->assertSame([1, 3, 5], array_values($wds), 'Solo genera clases en Lun, Mié y Vie');
        $page = $a->get('/app/classes/schedules')->body;
        $this->assertTrue(str_contains($page, 'Lun, Mié y Vie'), 'El listado muestra un renglón con sus días');
        // Reserva en la próxima clase del miércoles; luego se quita el miércoles y se agregan martes y jueves.
        $wed = (int) $this->db->value("SELECT id FROM class_sessions WHERE schedule_id = ? AND status = 'scheduled' ORDER BY starts_at LIMIT 1", [$rows[1]['id']]);
        $a->post("/app/classes/sessions/$wed/book", ['member_id' => (string) $s['m3']]);
        $this->assertSame('booked', $this->db->value('SELECT status FROM class_bookings WHERE session_id = ? AND member_id = ?', [$wed, $s['m3']]), 'Reserva hecha');
        $a->post("/app/classes/schedules/{$rows[0]['id']}", array_merge($base, ['weekdays' => ['1', '2', '4', '5'], 'capacity' => '8']));
        $now = $this->db->all("SELECT * FROM class_schedules WHERE group_key = ? ORDER BY weekday", [$rows[0]['group_key']]);
        $active = array_map(fn ($r) => (int) $r['weekday'], array_filter($now, fn ($r) => $r['status'] === 'active'));
        $this->assertSame([1, 2, 4, 5], array_values($active), 'Se agregan Mar y Jue, se quita Mié');
        $this->assertSame('archived', $this->db->value('SELECT status FROM class_schedules WHERE id = ?', [$rows[1]['id']]), 'El miércoles queda archivado');
        $this->assertSame((int) $rows[0]['id'], (int) $now[0]['id'], 'El lunes conserva su registro');
        $this->assertSame(8, (int) $this->db->value('SELECT capacity FROM class_schedules WHERE id = ?', [$rows[0]['id']]), 'Los cambios comunes aplican a todos los días');
        $this->assertSame('scheduled', $this->db->value('SELECT status FROM class_sessions WHERE id = ?', [$wed]), 'La clase del miércoles con reserva se conserva');
        $this->assertSame(0, (int) $this->db->value("SELECT COUNT(*) FROM class_sessions WHERE schedule_id = ? AND status = 'scheduled' AND id <> ?", [$rows[1]['id'], $wed]), 'Las demás del miércoles se cancelan');
        $page = $a->get('/app/classes/schedules')->body;
        $this->assertTrue(str_contains($page, 'Lun, Mar, Jue y Vie'), 'El listado refleja los nuevos días');
        // Formato anterior (un solo día) sigue funcionando.
        $a->post('/app/classes/schedules', array_merge($base, ['start_time' => '21:45', 'weekday' => '6']));
        $this->assertSame(6, (int) $this->db->value("SELECT weekday FROM class_schedules WHERE organization_id = ? AND start_time = '21:45:00'", [$org]), 'Acepta un solo día');
    }

    public function testBookingWaitlistAndPromotion(): void
    {
        $s = $this->setup4();
        $a = $this->owner('a');
        $ses = $this->sessionAt(2 * 86400, 1);
        $a->post("/app/classes/sessions/$ses/book", ['member_id' => (string) $s['m1']]);
        $this->assertSame('booked', $this->db->value('SELECT status FROM class_bookings WHERE session_id = ? AND member_id = ?', [$ses, $s['m1']]), 'Primera reserva confirmada');
        $a->post("/app/classes/sessions/$ses/book", ['member_id' => (string) $s['m1']]);
        $this->assertTrue(str_contains(json_encode($a->flash(), JSON_UNESCAPED_UNICODE), 'Ya tienes lugar'), 'No se reserva dos veces');
        $a->post("/app/classes/sessions/$ses/book", ['member_id' => (string) $s['m2']]);
        $this->assertSame('waitlist', $this->db->value('SELECT status FROM class_bookings WHERE session_id = ? AND member_id = ?', [$ses, $s['m2']]), 'Clase llena → lista de espera');
        $this->assertSame(1, (int) $this->db->value('SELECT booked_count FROM class_sessions WHERE id = ?', [$ses]), 'El cupo no se excede');
        $bk = (int) $this->db->value('SELECT id FROM class_bookings WHERE session_id = ? AND member_id = ?', [$ses, $s['m1']]);
        $a->post("/app/classes/sessions/$ses/bookings/$bk/cancel");
        $this->assertSame('cancelled', $this->db->value('SELECT status FROM class_bookings WHERE id = ?', [$bk]), 'Cancelación en recepción sin penalización');
        $this->assertSame('booked', $this->db->value('SELECT status FROM class_bookings WHERE session_id = ? AND member_id = ?', [$ses, $s['m2']]), 'El primero de la lista entra solo');
        $this->assertSame(1, (int) $this->db->value('SELECT booked_count FROM class_sessions WHERE id = ?', [$ses]), 'Contador correcto');
        // Ampliar cupo y cancelar la clase.
        $a->post("/app/classes/sessions/$ses/book", ['member_id' => (string) $s['m3']]);
        $a->post("/app/classes/sessions/$ses", ['capacity' => '0']);
        $a->post("/app/classes/sessions/$ses", ['capacity' => '2']);
        $this->assertSame('booked', $this->db->value('SELECT status FROM class_bookings WHERE session_id = ? AND member_id = ?', [$ses, $s['m3']]), 'Al ampliar el cupo entra la lista de espera');
        $this->assertThrows(fn () => $this->db->query('UPDATE class_sessions SET booked_count = 3 WHERE id = ?', [$ses]), \PDOException::class, 'La base de datos impide superar el cupo');
        $a->post("/app/classes/sessions/$ses/cancel", ['reason' => 'Instructor enfermo']);
        $this->assertSame('cancelled', $this->db->value('SELECT status FROM class_sessions WHERE id = ?', [$ses]), 'Clase cancelada');
        $this->assertSame(0, (int) $this->db->value("SELECT COUNT(*) FROM class_bookings WHERE session_id = ? AND status IN ('booked','waitlist')", [$ses]), 'Sus reservas se cancelan');
    }

    public function testScenario3LastSpotConcurrency(): void
    {
        $s = $this->setup4();
        $this->inOrg(Fixtures::$f['orgA'], fn () => $this->cs()->saveRules(['waitlist' => false] + array_map(fn ($v) => is_bool($v) ? ($v ? '1' : '') : (string) $v, ClassService::DEFAULT_RULES)));
        $this->db->update('organizations', ['settings' => json_encode(['class_rules' => ['waitlist' => false] + ClassService::DEFAULT_RULES])], ['id' => Fixtures::$f['orgA']]);
        $ses = $this->sessionAt(3 * 86400, 1);
        $cfg = $this->app->config('db');
        $start = (string) (microtime(true) + 1.5);
        $procs = [];
        $pipes = [];
        foreach ([$s['m1'], $s['m2']] as $i => $m) {
            $procs[$i] = proc_open([PHP_BINARY, __DIR__ . '/class_booking_worker.php', $cfg['dsn'], $cfg['user'], (string) $cfg['pass'], (string) Fixtures::$f['orgA'], (string) $ses, (string) $m, $start],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
        }
        $out = [];
        foreach ($procs as $i => $p) {
            $out[] = trim(stream_get_contents($pipes[$i][1]) . stream_get_contents($pipes[$i][2]));
            proc_close($p);
        }
        sort($out);
        $this->assertSame(['booked', 'full'], $out, 'Escenario 3: uno obtiene el último lugar y el otro recibe «clase llena» (' . implode(' | ', $out) . ')');
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM class_bookings WHERE session_id = ? AND status = 'booked'", [$ses]), 'Solo una reserva');
        $this->assertSame(1, (int) $this->db->value('SELECT booked_count FROM class_sessions WHERE id = ?', [$ses]), 'Sin sobrecupo');
        $this->db->update('organizations', ['settings' => json_encode(['class_rules' => ClassService::DEFAULT_RULES])], ['id' => Fixtures::$f['orgA']]);
    }

    public function testPlanActivitiesAndSessionLimit(): void
    {
        $s = $this->setup4();
        $ses = $this->sessionAt(4 * 86400);
        $res = $this->inOrg(Fixtures::$f['orgA'], fn () => $this->cs()->eligibility($this->db->one('SELECT * FROM class_sessions WHERE id = ?', [$ses]), $s['m_yoga'], 'staff'));
        $this->assertTrue(!$res['ok'] && str_contains($res['reason'], 'no incluye esta actividad'), 'Un plan solo de Yoga no reserva CrossFit');
        $res = $this->inOrg(Fixtures::$f['orgA'], fn () => $this->cs()->eligibility($this->db->one('SELECT * FROM class_sessions WHERE id = ?', [$ses]), $s['none'], 'staff'));
        $this->assertTrue(!$res['ok'], 'Sin membresía no se reserva');
        // Paquete de 3: con 3 reservas pendientes ya no puede reservar una cuarta.
        foreach ([1, 2, 3] as $i) {
            $id = $this->sessionAt((4 + $i) * 86400);
            $this->inOrg(Fixtures::$f['orgA'], fn () => $this->cs()->book($id, $s['m_pack'], 'staff'));
        }
        $fourth = $this->sessionAt(9 * 86400);
        $this->assertThrows(fn () => $this->inOrg(Fixtures::$f['orgA'], fn () => $this->cs()->book($fourth, $s['m_pack'], 'staff')), \DomainException::class,
            'El paquete no permite reservar más clases de las que le quedan');
    }

    public function testAttendanceConsumptionAndRefund(): void
    {
        $s = $this->setup4();
        $ses = $this->sessionAt(10 * 60);
        $bk = $this->inOrg(Fixtures::$f['orgA'], fn () => $this->cs()->book($ses, $s['m1'], 'staff'))['booking_id'];
        $used = fn () => (int) $this->db->value("SELECT sessions_used FROM member_memberships WHERE member_id = ? AND status = 'active'", [$s['m1']]);
        $before = $used();
        $this->assertSame('booked', $this->db->value('SELECT status FROM class_bookings WHERE id = ?', [$bk]), 'Reservar no consume la sesión');
        $this->assertSame($before, $used(), 'Reserva y consumo son eventos separados');
        $ins = $this->as('instructor@a.test');
        $ins->post("/app/classes/sessions/$ses/bookings/$bk/attendance", ['attended' => '1']);
        $this->assertSame('attended', $this->db->value('SELECT status FROM class_bookings WHERE id = ?', [$bk]), 'El instructor marca asistencia');
        $this->assertSame($before + 1, $used(), 'La asistencia consume una sesión del paquete');
        $this->assertSame('attended', $this->db->value('SELECT reason FROM class_consumptions WHERE booking_id = ?', [$bk]), 'Queda el consumo');
        $ins->post("/app/classes/sessions/$ses/bookings/$bk/attendance", ['attended' => '1']);
        $this->assertSame($before + 1, $used(), 'Marcar dos veces no consume dos veces');
        $ins->post("/app/classes/sessions/$ses/bookings/$bk/attendance", ['attended' => '0']);
        $this->assertSame($before, $used(), 'Quitar la asistencia devuelve la sesión');
        $this->assertStatus(403, $ins->post("/app/classes/sessions/$ses/cancel", ['reason' => 'prueba']), 'El instructor no cancela clases');
        $this->assertThrows(fn () => $this->db->query('DELETE FROM class_consumptions WHERE booking_id = ?', [$bk]), \PDOException::class, 'Los consumos no se borran');
    }

    public function testCheckinMarksClassAttendance(): void
    {
        $s = $this->setup4();
        $ses = $this->sessionAt(15 * 60);
        $bk = $this->inOrg(Fixtures::$f['orgA'], fn () => $this->cs()->book($ses, $s['m2'], 'staff'))['booking_id'];
        $a = $this->owner('a');
        $this->useBranch($a, $s['branch1']);
        $this->db->update('organizations', ['settings' => json_encode(['duplicate_entry_minutes' => 0])], ['id' => Fixtures::$f['orgA']]);
        json_decode($a->post("/app/reception/members/{$s['m2']}/checkin")->body, true);
        $this->assertSame('attended', $this->db->value('SELECT status FROM class_bookings WHERE id = ?', [$bk]), 'Registrar la entrada al gimnasio marca la asistencia a su clase');
        $this->db->update('organizations', ['settings' => json_encode(['duplicate_entry_minutes' => 10])], ['id' => Fixtures::$f['orgA']]);
    }

    public function testNoShowPenaltyAndBlock(): void
    {
        $s = $this->setup4();
        $this->db->update('organizations', ['settings' => json_encode(['class_rules' => ['no_show_limit' => 1, 'block_days' => 5] + ClassService::DEFAULT_RULES])], ['id' => Fixtures::$f['orgA']]);
        $ses = $this->sessionAt(30 * 60);
        $bk = $this->inOrg(Fixtures::$f['orgA'], fn () => $this->cs()->book($ses, $s['m3'], 'staff'))['booking_id'];
        $this->db->update('class_sessions', ['starts_at' => gmdate('Y-m-d H:i:s', time() - 3 * 3600), 'ends_at' => gmdate('Y-m-d H:i:s', time() - 2 * 3600)], ['id' => $ses]);
        $before = (int) $this->db->value("SELECT sessions_used FROM member_memberships WHERE member_id = ? AND status = 'active'", [$s['m3']]);
        $r = $this->cs()->closeFinished();
        $this->assertTrue($r['sessions'] >= 1, 'La tarea cierra las clases terminadas');
        $this->assertSame('no_show', $this->db->value('SELECT status FROM class_bookings WHERE id = ?', [$bk]), 'Reserva sin asistencia → inasistencia');
        $this->assertSame('no_show', $this->db->value('SELECT reason FROM class_consumptions WHERE booking_id = ?', [$bk]), 'Penalización: consume la sesión');
        $this->assertSame($before + 1, (int) $this->db->value("SELECT sessions_used FROM member_memberships WHERE member_id = ? AND status = 'active'", [$s['m3']]), 'Contador actualizado');
        $this->assertTrue((bool) $this->db->value('SELECT booking_blocked_until FROM members WHERE id = ?', [$s['m3']]), 'Alcanzó el límite de inasistencias → reservas suspendidas');
        $this->assertSame(0, $this->cs()->closeFinished()['sessions'], 'No se cierra dos veces');
        $this->owner('a')->post("/app/classes/members/{$s['m3']}/unblock");
        $this->assertTrue(!$this->db->value('SELECT booking_blocked_until FROM members WHERE id = ?', [$s['m3']]), 'El gerente quita la suspensión');
        $this->db->update('organizations', ['settings' => json_encode(['class_rules' => ClassService::DEFAULT_RULES])], ['id' => Fixtures::$f['orgA']]);
    }

    public function testClassPagesAndPermissions(): void
    {
        $s = $this->setup4();
        $a = $this->owner('a');
        foreach (['/app/classes', "/app/classes/sessions/{$s['session']}", "/app/classes/sessions/{$s['session']}?q=Uno", '/app/classes/setup', '/app/classes/setup?tab=instructores',
            '/app/classes/setup?tab=reglas', '/app/classes/schedules', "/app/members/{$s['m1']}?tab=clases", '/app/reports/view?r=classes', "/app/membership-plans/{$s['pack']}/edit"] as $p) {
            $this->assertStatus(200, $a->get($p), "La página $p carga");
        }
        $recep = $this->as('recep@a.test');
        $this->assertStatus(200, $recep->get('/app/classes'), 'Recepción ve la agenda');
        $this->assertStatus(403, $recep->get('/app/classes/schedules'), 'Recepción no administra horarios');
        $this->assertStatus(404, $this->owner('b')->get("/app/classes/sessions/{$s['session']}"), 'Otra empresa no ve la clase');
        $a->post('/app/classes/rules', ['book_ahead_days' => '0'] + array_map(fn ($v) => is_bool($v) ? '1' : (string) $v, ClassService::DEFAULT_RULES));
        $this->assertTrue(str_contains(json_encode($a->flash(), JSON_UNESCAPED_UNICODE), 'al menos con un día'), 'Valida las reglas');
    }

    /** Eliminar actividades e instructores, solo con el permiso classes.delete. */
    public function testDeleteActivitiesAndInstructors(): void
    {
        $s = $this->setup4();
        $a = $this->owner('a');
        $org = Fixtures::$f['orgA'];
        $a->post('/app/classes/activities', ['name' => 'Spinning Borrar', 'default_capacity' => '5', 'default_minutes' => '45', 'status' => 'active']);
        $act = (int) $this->db->value("SELECT id FROM activities WHERE name = 'Spinning Borrar'");
        $a->post('/app/classes/instructors', ['name' => 'Coach Borrar', 'status' => 'active']);
        $ins = (int) $this->db->value("SELECT id FROM instructors WHERE name = 'Coach Borrar'");
        $tomorrow = new \DateTimeImmutable('tomorrow', new \DateTimeZone('America/Mexico_City'));
        $a->post('/app/classes/schedules', ['branch_id' => (string) $s['branch1'], 'activity_id' => (string) $act, 'instructor_id' => (string) $ins,
            'weekday' => $tomorrow->format('N'), 'start_time' => '09:00', 'minutes' => '45', 'capacity' => '5', 'starts_on' => today_local('America/Mexico_City'), 'status' => 'active']);
        $this->assertTrue((int) $this->db->value('SELECT COUNT(*) FROM class_sessions WHERE activity_id = ?', [$act]) > 0, 'La actividad tiene clases programadas');
        $page = $a->get('/app/classes/setup?tab=actividades')->body;
        $this->assertTrue(str_contains($page, "/app/classes/activities/$act/delete"), 'El dueño ve el botón para eliminar');
        // Recepción no tiene el permiso: ni botón ni acción.
        Fixtures::staff($this->app, $org, Fixtures::$f['branchA'], 'recep-cls@a.test', 'receptionist');
        $rec = $this->client('10.61.0.9');
        Fixtures::login($rec, $this->app, 'recep-cls@a.test');
        $this->assertStatus(403, $rec->post("/app/classes/instructors/$ins/delete"), 'Sin permiso no puede eliminar');
        // Rol personalizado que solo administra (classes.manage) pero sin classes.delete: ve la pantalla sin botón.
        $this->db->query("DELETE pr FROM permission_role pr JOIN permissions p ON p.id = pr.permission_id JOIN roles r ON r.id = pr.role_id
            WHERE p.`key` = 'classes.delete' AND r.organization_id = ? AND r.name = 'Administrador de sucursal'", [$org]);
        Fixtures::staff($this->app, $org, Fixtures::$f['branchA'], 'admin-cls@a.test', 'branch_admin');
        $adm = $this->client('10.61.0.10');
        Fixtures::login($adm, $this->app, 'admin-cls@a.test');
        $this->assertTrue(!str_contains($adm->get('/app/classes/setup?tab=instructores')->body, "/app/classes/instructors/$ins/delete"), 'Sin el permiso no aparece el botón');
        // Instructor: sus clases quedan sin instructor.
        $a->post("/app/classes/instructors/$ins/delete");
        $this->assertSame([0, 0], [(int) $this->db->value('SELECT COUNT(*) FROM instructors WHERE id = ?', [$ins]),
            (int) $this->db->value('SELECT COUNT(*) FROM class_sessions WHERE instructor_id = ?', [$ins])], 'Instructor eliminado y sus clases sin instructor');
        $this->assertTrue((int) $this->db->value('SELECT COUNT(*) FROM class_sessions WHERE activity_id = ?', [$act]) > 0, 'Las clases siguen existiendo');
        // Actividad sin reservaciones: se borra con horarios y clases.
        $a->post("/app/classes/activities/$act/delete");
        $this->assertSame([0, 0, 0], [(int) $this->db->value('SELECT COUNT(*) FROM activities WHERE id = ?', [$act]),
            (int) $this->db->value('SELECT COUNT(*) FROM class_schedules WHERE activity_id = ?', [$act]),
            (int) $this->db->value('SELECT COUNT(*) FROM class_sessions WHERE activity_id = ?', [$act])], 'Actividad, horarios y clases eliminados');
        // Actividad con reservaciones en su historial: no se borra.
        $ses = $this->sessionAt(86400 * 2);
        $a->post("/app/classes/sessions/$ses/book", ['member_id' => (string) $s['m1']]);
        $this->assertTrue((bool) $this->db->value('SELECT 1 FROM class_bookings WHERE session_id = ?', [$ses]), 'Reservación creada (' . json_encode($a->flash()) . ')');
        $a->post("/app/classes/activities/{$s['cf']}/delete");
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM activities WHERE id = ?', [$s['cf']]), 'Con historial de reservaciones no se elimina');
        $this->assertTrue(str_contains((string) json_encode($a->flash(), JSON_UNESCAPED_UNICODE), 'Inactiva'), 'Sugiere inactivarla');
        $this->assertTrue((bool) $this->db->value("SELECT 1 FROM audit_logs WHERE action IN ('activity.deleted','instructor.deleted') AND entity_id IN (?, ?)", [$act, $ins]), 'Queda en bitácora');
    }
}

final class PortalTest extends Phase4Case
{
    private function cred(int $member): string
    {
        return $this->credential($this->owner('a'), $member);
    }

    public function testPortalEntryAndPages(): void
    {
        $s = $this->setup4();
        $this->assertStatus(200, $this->portal('GET', '/portal', null), 'Sin enlace: pantalla de bienvenida');
        $cred = $this->cred($s['m1']);
        $enter = $this->portal('GET', '/portal/entrar', null, [], ['t' => $cred]);
        $this->assertTrue($enter->status === 303 && ($enter->cookies['gc_cred'][0] ?? '') === $cred && str_contains($enter->headers['Location'], 'instalar=1'), 'El enlace guarda el acceso y ofrece instalar la app');
        $home = $this->portal('GET', '/portal', $cred);
        $this->assertTrue(str_contains($home->body, 'Hola, Uno') && str_contains($home->body, 'Clases restantes'), 'Inicio con membresía y clases restantes');
        $this->assertTrue(!isset($home->headers['X-Session-Id']), 'El portal no crea sesión del sistema');
        $this->enableQr(Fixtures::$f['orgA'], false);
        $this->assertStatus(404, $this->portal('GET', '/portal/qr', $cred), 'QR de acceso desactivado: no aparece en el portal');
        $this->assertTrue(!str_contains($this->portal('GET', '/portal', $cred)->body, 'Mostrar mi QR'), 'Ni en el inicio');
        $install = $this->portal('GET', '/portal', $cred, [], ['instalar' => '1']);
        $this->assertTrue(str_contains($install->body, 'Agregar a inicio') && str_contains($install->body, 'apple-touch-icon'), 'Al entrar por primera vez ofrece instalar la app');
        $man = json_decode($this->portal('GET', '/portal/manifest', $cred)->body, true);
        $this->assertTrue(str_contains($man['start_url'], '/portal/entrar?t=' . $cred) && $man['display'] === 'standalone' && $man['icons'][0]['type'] === 'image/png', 'El acceso directo abre su portal');
        $icon = $this->portal('GET', '/portal/icon', $cred, [], ['s' => '192']);
        $this->assertTrue($icon->status === 200 && str_starts_with($icon->body, "\x89PNG"), 'Ícono de la app');
        $this->enableQr(Fixtures::$f['orgA']);
        foreach (['/portal/qr', '/portal/clases', '/portal/pagos', '/portal/asistencias', '/portal/perfil', '/portal/manifest', '/portal/sw'] as $p) {
            $this->assertStatus(200, $this->portal('GET', $p, $cred), "Portal: $p carga");
        }
        $this->assertTrue(str_starts_with(json_decode($this->portal('GET', '/portal/qr/code', $cred)->body, true)['code'], 'GC1.'), 'El portal muestra el QR dinámico');
        $this->assertStatus(404, $this->portal('GET', '/portal/entrar', null, [], ['t' => str_repeat('b', 48)]), 'Enlace falso');
        $this->assertStatus(401, $this->portal('GET', '/portal/pagos', str_repeat('c', 48)), 'Sin enlace válido no hay datos');
    }

    public function testPortalBookingRulesAndCsrf(): void
    {
        $s = $this->setup4();
        $cred = $this->cred($s['m2']);
        $ses = $this->sessionAt(2 * 86400 + 3600);
        $this->assertStatus(419, $this->portal('POST', "/portal/clases/$ses/reservar", $cred, []), 'Sin token: rechazado');
        $r = $this->portal('POST', "/portal/clases/$ses/reservar", $cred, ['_pt' => $this->csrfFor($cred)]);
        $this->assertTrue($r->status === 303 && str_contains(urldecode($r->headers['Location']), 'reservado'), 'El socio reserva desde el portal');
        $bk = (int) $this->db->value('SELECT id FROM class_bookings WHERE session_id = ? AND member_id = ?', [$ses, $s['m2']]);
        $this->assertSame('portal', $this->db->value('SELECT source FROM class_bookings WHERE id = ?', [$bk]), 'Origen: portal');
        $far = $this->sessionAt(20 * 86400);
        $r = $this->portal('POST', "/portal/clases/$far/reservar", $cred, ['_pt' => $this->csrfFor($cred)]);
        $this->assertTrue(str_contains(urldecode($r->headers['Location']), 'anticipación'), 'Respeta los días de anticipación');
        // Cancelación a tiempo vs. tardía.
        $r = $this->portal('POST', "/portal/reservas/$bk/cancelar", $cred, ['_pt' => $this->csrfFor($cred)]);
        $this->assertSame('cancelled', $this->db->value('SELECT status FROM class_bookings WHERE id = ?', [$bk]), 'Cancelación a tiempo, sin penalización');
        $soon = $this->sessionAt(30 * 60);
        $this->portal('POST', "/portal/clases/$soon/reservar", $cred, ['_pt' => $this->csrfFor($cred)]);
        $bk2 = (int) $this->db->value('SELECT id FROM class_bookings WHERE session_id = ? AND member_id = ?', [$soon, $s['m2']]);
        $used = (int) $this->db->value("SELECT sessions_used FROM member_memberships WHERE member_id = ? AND status = 'active'", [$s['m2']]);
        $this->portal('POST', "/portal/reservas/$bk2/cancelar", $cred, ['_pt' => $this->csrfFor($cred)]);
        $this->assertSame('late_cancel', $this->db->value('SELECT status FROM class_bookings WHERE id = ?', [$bk2]), 'Cancelar 30 min antes es cancelación tardía');
        $this->assertSame($used + 1, (int) $this->db->value("SELECT sessions_used FROM member_memberships WHERE member_id = ? AND status = 'active'", [$s['m2']]), 'La cancelación tardía consume la sesión');
        // Un socio no puede cancelar la reserva de otro.
        $other = $this->inOrg(Fixtures::$f['orgA'], fn () => $this->cs()->book($this->sessionAt(3 * 86400), $s['m3'], 'staff'))['booking_id'];
        $this->assertStatus(404, $this->portal('POST', "/portal/reservas/$other/cancelar", $cred, ['_pt' => $this->csrfFor($cred)]), 'No puede tocar reservas ajenas');
        // Saldo pendiente: no reserva desde el portal.
        $debtCred = $this->cred($s['debt']);
        $r = $this->portal('POST', '/portal/clases/' . $this->sessionAt(2 * 86400) . '/reservar', $debtCred, ['_pt' => $this->csrfFor($debtCred)]);
        $this->assertTrue(str_contains(urldecode($r->headers['Location']), 'saldo pendiente'), 'Con saldo pendiente debe pasar a recepción');
    }

    public function testPortalPrivacyAndProfile(): void
    {
        $s = $this->setup4();
        $cred = $this->cred($s['m1']);
        $mine = (int) $this->db->value('SELECT id FROM payments WHERE member_id = ? ORDER BY id DESC LIMIT 1', [$s['m1']]);
        $theirs = (int) $this->db->value('SELECT id FROM payments WHERE member_id = ? ORDER BY id DESC LIMIT 1', [$s['m2']]);
        $view = $this->portal('GET', "/portal/pagos/$mine/recibo", $cred);
        $this->assertTrue($view->status === 200 && str_contains($view->body, 'RECIBO DE PAGO') && str_contains($view->body, 'Volver'), 'Ve su recibo dentro de la app con botón para regresar');
        $pdf = $this->portal('GET', "/portal/pagos/$mine/recibo.pdf", $cred);
        $this->assertTrue($pdf->status === 200 && str_starts_with($pdf->body, '%PDF'), 'Descarga su recibo');
        $this->assertStatus(404, $this->portal('GET', "/portal/pagos/$theirs/recibo", $cred), 'No ve recibos de otro socio');
        $this->assertStatus(404, $this->portal('GET', "/portal/pagos/$theirs/recibo.pdf", $cred), 'No descarga recibos de otro socio');
        $pay = $this->portal('GET', '/portal/pagos', $cred);
        $this->assertTrue(!str_contains($pay->body, 'Dos Clases'), 'Solo ve sus pagos');
        $r = $this->portal('POST', '/portal/perfil', $cred, ['_pt' => $this->csrfFor($cred), 'phone' => '55 4444 1111', 'email' => 'UNO@Correo.mx', 'first_name' => 'Hacker']);
        $m = $this->db->one('SELECT * FROM members WHERE id = ?', [$s['m1']]);
        $this->assertTrue($m['phone'] === '55 4444 1111' && $m['email'] === 'uno@correo.mx' && $m['first_name'] === 'Uno', 'Actualiza sus datos de contacto, no su nombre');
        $this->assertTrue((bool) $this->db->value("SELECT id FROM audit_logs WHERE action = 'member.self_updated' AND origin = 'portal'"), 'Queda en la bitácora');
        $bad = $this->portal('POST', '/portal/perfil', $cred, ['_pt' => $this->csrfFor($cred), 'email' => 'no-es-correo']);
        $this->assertTrue(str_contains(urldecode($bad->headers['Location']), 'correo válido'), 'Valida el correo');
        // Cerrar sesión en el teléfono.
        $out = $this->portal('POST', '/portal/salir', $cred, ['_pt' => $this->csrfFor($cred)]);
        $this->assertTrue((int) ($out->cookies['gc_cred'][1] ?? 0) < 0, 'Cerrar sesión borra el acceso del teléfono');
    }
}
