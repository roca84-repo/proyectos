<?php
declare(strict_types=1);

namespace App\Http\Controllers\Gym;

use App\Core\Request;
use App\Core\Response;
use App\Domain\Classes\ClassService;
use App\Domain\Members\MemberService;

/** Agenda de clases, detalle de sesión, reservas y asistencia. */
final class ClassController extends GymController
{
    private function c(): ClassService
    {
        return $this->service(ClassService::class);
    }

    private function weekStart(?string $date): \DateTimeImmutable
    {
        $tz = new \DateTimeZone(tenant()->organization()['timezone']);
        $d = is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && strtotime($date) ? new \DateTimeImmutable($date, $tz) : new \DateTimeImmutable('today', $tz);
        return $d->modify('-' . ((int) $d->format('N') - 1) . ' days');
    }

    public function index(Request $r): Response
    {
        $start = $this->weekStart($r->input('date'));
        $branch = (int) $r->input('branch_id') ?: tenant()->branchId();
        if ($branch) {
            tenant()->assertBranch($branch);
        }
        $sessions = $this->c()->sessions($start->format('Y-m-d'), $start->modify('+6 days')->format('Y-m-d'), $branch ?: null);
        $tz = new \DateTimeZone(tenant()->organization()['timezone']);
        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $days[$start->modify("+$i days")->format('Y-m-d')] = [];
        }
        foreach ($sessions as $s) {
            $local = (new \DateTimeImmutable($s['starts_at'], new \DateTimeZone('UTC')))->setTimezone($tz);
            $s['local_start'] = $local;
            $days[$local->format('Y-m-d')][] = $s;
        }
        return view('gym/classes/agenda', ['days' => $days, 'start' => $start, 'branch' => $branch, 'branches' => $this->allowedBranches(),
            'activities' => $this->c()->activities(true), 'instructors' => $this->c()->instructors(true), 'hasSchedules' => (bool) $this->c()->schedules()]);
    }

    public function show(Request $r, int $id): Response
    {
        $s = $this->c()->session($id);
        tenant()->assertBranch((int) $s['branch_id']);
        $q = mb_substr(trim((string) $r->input('q', '')), 0, 80);
        $found = [];
        if (mb_strlen($q) >= 2 && can('classes.create')) {
            foreach ($this->service(MemberService::class)->search(['q' => $q], 1, 8)['rows'] as $m) {
                $el = $this->c()->eligibility($s, (int) $m['id'], 'staff');
                $found[] = $m + ['eligible' => $el['ok'], 'why' => $el['reason'] ?? ($el['warning'] ?? null)];
            }
        }
        return view('gym/classes/session', ['s' => $s, 'roster' => $this->c()->roster($id), 'q' => $q, 'found' => $found,
            'instructors' => $this->c()->instructors(true), 'tz' => new \DateTimeZone(tenant()->organization()['timezone'])]);
    }

    public function store(Request $r): Response
    {
        $d = $this->validate($r, ['branch_id' => 'required|int', 'activity_id' => 'required|int', 'instructor_id' => 'nullable|int',
            'date' => 'required|date', 'start_time' => 'required|regex:/^\d{2}:\d{2}$/', 'minutes' => 'required|int|min:5|max:600',
            'capacity' => 'required|int|min:1|max:500', 'room' => 'nullable|max:60', 'notes' => 'nullable|max:500']);
        $id = $this->c()->createSession($d);
        flash('success', 'Sesión creada.');
        return redirect("/app/classes/sessions/$id");
    }

    public function update(Request $r, int $id): Response
    {
        $d = $this->validate($r, ['instructor_id' => 'nullable|int', 'capacity' => 'required|int|min:1|max:500', 'room' => 'nullable|max:60', 'notes' => 'nullable|max:500']);
        tenant()->assertBranch((int) $this->c()->session($id)['branch_id']);
        $this->c()->updateSession($id, $d);
        flash('success', 'Sesión actualizada.');
        return redirect("/app/classes/sessions/$id");
    }

    public function cancel(Request $r, int $id): Response
    {
        tenant()->assertBranch((int) $this->c()->session($id)['branch_id']);
        $n = $this->c()->cancelSession($id, (string) $r->input('reason', ''));
        flash('success', "Clase cancelada. $n reserva(s) quedaron canceladas; avisa a los socios.");
        return redirect("/app/classes/sessions/$id");
    }

    public function book(Request $r, int $id): Response
    {
        tenant()->assertBranch((int) $this->c()->session($id)['branch_id']);
        $res = $this->c()->book($id, (int) $r->input('member_id'), 'staff');
        flash('success', $res['status'] === 'waitlist' ? "Clase llena: quedó en lista de espera (lugar {$res['position']})." : 'Reserva registrada.'
            . ($res['warning'] ? ' Atención: ' . $res['warning'] : ''));
        return redirect("/app/classes/sessions/$id");
    }

    public function cancelBooking(Request $r, int $id, int $booking): Response
    {
        tenant()->assertBranch((int) $this->c()->session($id)['branch_id']);
        $this->c()->cancel($booking, 'staff');
        flash('success', 'Reserva cancelada sin penalización.');
        return redirect("/app/classes/sessions/$id");
    }

    public function attendance(Request $r, int $id, int $booking): Response
    {
        tenant()->assertBranch((int) $this->c()->session($id)['branch_id']);
        $this->c()->setAttendance($booking, (bool) $r->input('attended'));
        return redirect("/app/classes/sessions/$id");
    }

    public function unblock(Request $r, int $member): Response
    {
        $this->c()->unblock($member);
        flash('success', 'El socio ya puede reservar de nuevo.');
        return redirect("/app/members/$member?tab=clases");
    }
}

/** Actividades, instructores y reglas de reservación. */
final class ClassSetupController extends GymController
{
    private function c(): ClassService
    {
        return $this->service(ClassService::class);
    }

    public function index(Request $r): Response
    {
        return view('gym/classes/setup', ['activities' => $this->c()->activities(), 'instructors' => $this->c()->instructors(),
            'actUsage' => $this->c()->usage('activity'), 'insUsage' => $this->c()->usage('instructor'),
            'rules' => $this->c()->rules(), 'users' => $this->t()->all("SELECT id, name, email FROM users WHERE organization_id = :org AND status = 'active' ORDER BY name"),
            'tab' => $r->input('tab', 'actividades')]);
    }

    public function saveActivity(Request $r, ?int $id = null): Response
    {
        $d = $this->validate($r, ['name' => 'required|max:80', 'description' => 'nullable|max:500', 'color' => 'nullable|max:7',
            'default_capacity' => 'required|int|min:1|max:500', 'default_minutes' => 'required|int|min:5|max:600', 'status' => 'required|in:active,inactive']);
        $this->c()->saveActivity($id, $d);
        flash('success', $id ? 'Actividad actualizada.' : 'Actividad creada.');
        return redirect('/app/classes/setup?tab=actividades');
    }

    public function updateActivity(Request $r, int $id): Response
    {
        return $this->saveActivity($r, $id);
    }

    public function saveInstructor(Request $r, ?int $id = null): Response
    {
        $d = $this->validate($r, ['name' => 'required|max:120', 'phone' => 'nullable|max:30', 'email' => 'nullable|email|max:190',
            'user_id' => 'nullable|int', 'status' => 'required|in:active,inactive']);
        $this->c()->saveInstructor($id, $d);
        flash('success', $id ? 'Instructor actualizado.' : 'Instructor agregado.');
        return redirect('/app/classes/setup?tab=instructores');
    }

    public function updateInstructor(Request $r, int $id): Response
    {
        return $this->saveInstructor($r, $id);
    }

    public function deleteActivity(Request $r, int $id): Response
    {
        $a = $this->c()->deleteActivity($id);
        flash('success', "Actividad «{$a['name']}» eliminada" . ($a['schedules'] ? " junto con {$a['schedules']} horario" . ($a['schedules'] === 1 ? '' : 's') : '') . '.');
        return redirect('/app/classes/setup?tab=actividades');
    }

    public function deleteInstructor(Request $r, int $id): Response
    {
        $i = $this->c()->deleteInstructor($id);
        flash('success', "Instructor «{$i['name']}» eliminado." . ($i['sessions'] ? " Sus {$i['sessions']} clases quedaron sin instructor." : ''));
        return redirect('/app/classes/setup?tab=instructores');
    }

    public function saveRules(Request $r): Response
    {
        $this->c()->saveRules($r->body);
        flash('success', 'Reglas de reservación guardadas.');
        return redirect('/app/classes/setup?tab=reglas');
    }
}

/** Horarios recurrentes. */
final class ScheduleController extends GymController
{
    private function c(): ClassService
    {
        return $this->service(ClassService::class);
    }

    private function rules(): array
    {
        return ['branch_id' => 'required|int', 'activity_id' => 'required|int', 'instructor_id' => 'nullable|int', 'weekdays' => 'required|array',
            'start_time' => 'required|regex:/^\d{2}:\d{2}$/', 'minutes' => 'required|int|min:5|max:600', 'capacity' => 'required|int|min:1|max:500',
            'room' => 'nullable|max:60', 'starts_on' => 'required|date', 'ends_on' => 'nullable|date', 'status' => 'required|in:active,inactive'];
    }

    public function index(Request $r): Response
    {
        $branch = (int) $r->input('branch_id') ?: null;
        return view('gym/classes/schedules', ['schedules' => $this->c()->scheduleGroups($branch), 'branches' => $this->allowedBranches(),
            'activities' => $this->c()->activities(true), 'instructors' => $this->c()->instructors(true), 'branch' => $branch]);
    }

    /** Días elegidos (casillas); acepta también el campo anterior «weekday» de un solo día. */
    private function input(Request $r): array
    {
        $data = $r->all();
        if (empty($data['weekdays']) && !empty($data['weekday'])) {
            $data['weekdays'] = [(string) $data['weekday']];
        }
        return app()->make(\App\Core\Validator::class)->validate($data, $this->rules());
    }

    public function store(Request $r): Response
    {
        $d = $this->input($r);
        $this->c()->saveScheduleGroup(null, $d);
        flash('success', count(array_unique($d['weekdays'])) > 1
            ? 'Horario creado para ' . count(array_unique($d['weekdays'])) . ' días. Las clases de las próximas 3 semanas ya están en la agenda.'
            : 'Horario creado. Las clases de las próximas 3 semanas ya están en la agenda.');
        return redirect('/app/classes/schedules');
    }

    public function update(Request $r, int $id): Response
    {
        $this->c()->saveScheduleGroup($id, $this->input($r));
        flash('success', 'Horario actualizado. Las clases que ya tienen reservas conservan su hora y su día.');
        return redirect('/app/classes/schedules');
    }
}
