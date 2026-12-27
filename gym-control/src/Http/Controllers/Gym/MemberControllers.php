<?php
declare(strict_types=1);

namespace App\Http\Controllers\Gym;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Domain\Billing\BillingService;
use App\Domain\Members\DuplicateMember;
use App\Domain\Members\MemberService;
use App\Domain\Memberships\MembershipService;

final class MemberController extends GymController
{
    private function m(): MemberService
    {
        return $this->service(MemberService::class);
    }

    public function index(Request $r): Response
    {
        $f = ['q' => $r->input('q'), 'status' => $r->input('status'), 'branch_id' => $r->input('branch_id'), 'expiring' => $r->input('expiring'), 'debt' => $r->input('debt'),
            'vig' => in_array($r->input('vig'), ['vigentes', 'por_vencer', 'vencidos', 'sin'], true) ? $r->input('vig') : '',
            'sort' => in_array($r->input('sort'), ['vence', 'cumple'], true) ? $r->input('sort') : ''];
        $page = max(1, (int) $r->input('page', 1));
        $res = $this->m()->search($f, $page);
        return view('gym/members/index', ['members' => $res['rows'], 'total' => $res['total'], 'page' => $page, 'per' => 25, 'filters' => $f,
            'counts' => $res['counts'], 'withBirth' => $res['with_birth'],
            'branches' => $this->staff()->branches()]);
    }

    public function create(Request $r): Response
    {
        return view('gym/members/form', ['member' => null, 'branches' => $this->allowedBranches(), 'duplicates' => session()->getFlash('duplicates', [])]);
    }

    public function store(Request $r): Response
    {
        $d = $this->data($r);
        try {
            $id = $this->m()->create($d, $r->input('allow_duplicate') === '1');
        } catch (DuplicateMember $e) {
            return $this->duplicateBack($r, $e);
        }
        if ($r->input('whatsapp_opt_in') === '1') {
            $msg = $this->service(\App\Domain\Messaging\MessageService::class);
            $msg->setConsent(tenant()->id(), $id, true, 'alta');
            $msg->onWelcome(tenant()->id(), $id);
        }
        flash('success', 'Socio registrado. Ahora puedes venderle una membresía.');
        return redirect("/app/members/$id");
    }

    public function show(Request $r, int $id): Response
    {
        $member = $this->m()->find($id);
        $ms = $this->service(MembershipService::class);
        $billing = $this->service(BillingService::class);
        $memberships = $ms->forMember($id);
        foreach ($memberships as &$mm) {
            $mm['periods'] = $ms->periods((int) $mm['id']);
            $mm['snapshot'] = json_decode((string) $mm['plan_snapshot'], true) ?: [];
        }
        unset($mm);
        return view('gym/members/show', [
            'member' => $member,
            'memberships' => $memberships,
            'access' => $ms->accessRight($id, (int) (tenant()->branchId() ?? $member['branch_id'])),
            'receivables' => $this->t()->all('SELECT * FROM receivables WHERE organization_id = :org AND member_id = :m ORDER BY id DESC LIMIT 50', ['m' => $id]),
            'payments' => $this->t()->all('SELECT p.*, pm.name AS method_name FROM payments p JOIN payment_methods pm ON pm.id = p.payment_method_id
                WHERE p.organization_id = :org AND p.member_id = :m ORDER BY p.id DESC LIMIT 50', ['m' => $id]),
            'balance' => $billing->memberBalance($id),
            'notes' => $this->t()->all('SELECT n.*, u.name AS user_name FROM member_notes n JOIN users u ON u.id = n.user_id WHERE n.organization_id = :org AND n.member_id = :m ORDER BY n.id DESC', ['m' => $id]),
            'documents' => $this->t()->all('SELECT * FROM member_documents WHERE organization_id = :org AND member_id = :m ORDER BY id DESC', ['m' => $id]),
            'history' => can('audit.view') ? $this->t()->all("SELECT a.action, a.created_at, a.new_values, u.name AS user_name FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id
                WHERE a.organization_id = :org AND ((a.entity_type = 'member' AND a.entity_id = :m) OR (a.entity_type = 'member_membership' AND a.entity_id IN
                (SELECT CAST(id AS CHAR) FROM member_memberships WHERE member_id = :m2))) ORDER BY a.id DESC LIMIT 40", ['m' => (string) $id, 'm2' => $id]) : [],
            'plans' => $ms->plans(true),
            'credential' => $this->service(\App\Domain\Access\AccessService::class)->activeLink($id),
            'classBookings' => $this->t()->all("SELECT k.*, s.starts_at, a.name AS activity, b.name AS branch, (SELECT reason FROM class_consumptions c WHERE c.booking_id = k.id) AS consumed
                FROM class_bookings k JOIN class_sessions s ON s.id = k.session_id JOIN activities a ON a.id = s.activity_id JOIN branches b ON b.id = s.branch_id
                WHERE k.organization_id = :org AND k.member_id = :m ORDER BY s.starts_at DESC LIMIT 50", ['m' => $id]),
            'devices' => $this->t()->all('SELECT * FROM member_devices WHERE organization_id = :org AND member_id = :m AND revoked_at IS NULL ORDER BY id DESC', ['m' => $id]),
            'accessEvents' => $this->t()->all('SELECT e.*, b.name AS branch_name FROM access_events e JOIN branches b ON b.id = e.branch_id
                WHERE e.organization_id = :org AND e.member_id = :m ORDER BY e.id DESC LIMIT 30', ['m' => $id]),
            'tab' => $r->input('tab', 'resumen'),
        ]);
    }

    public function edit(Request $r, int $id): Response
    {
        return view('gym/members/form', ['member' => $this->m()->find($id), 'branches' => $this->allowedBranches(), 'duplicates' => session()->getFlash('duplicates', [])]);
    }

    public function update(Request $r, int $id): Response
    {
        $this->m()->find($id);
        try {
            $this->m()->update($id, $this->data($r), $r->input('allow_duplicate') === '1');
        } catch (DuplicateMember $e) {
            return $this->duplicateBack($r, $e);
        }
        flash('success', 'Datos del socio actualizados.');
        return redirect("/app/members/$id");
    }

    public function status(Request $r, int $id): Response
    {
        $d = $this->validate($r, ['status' => 'required|in:suspended,inactive,dropped,reactivate', 'reason' => 'required|max:255']);
        if ($d['status'] === 'dropped' && !can('members.delete')) {
            throw new HttpException(403);
        }
        $this->m()->setManualStatus($id, $d['status'] === 'reactivate' ? null : $d['status'], $d['reason']);
        flash('success', 'Estado del socio actualizado.');
        return redirect("/app/members/$id");
    }

    public function photo(Request $r, int $id): Response
    {
        $this->m()->setPhoto($id, $r->files['photo'] ?? []);
        flash('success', 'Fotografía actualizada.');
        return redirect("/app/members/$id");
    }

    public function photoShow(Request $r, int $id): Response
    {
        $m = $this->m()->find($id);
        return $this->privateFile($m['photo_path']);
    }

    public function note(Request $r, int $id): Response
    {
        $d = $this->validate($r, ['body' => 'required|max:2000']);
        $this->m()->addNote($id, $d['body']);
        return redirect("/app/members/$id?tab=notas");
    }

    public function document(Request $r, int $id): Response
    {
        $this->m()->addDocument($id, $r->files['document'] ?? []);
        flash('success', 'Documento agregado.');
        return redirect("/app/members/$id?tab=documentos");
    }

    public function documentShow(Request $r, int $id, int $doc): Response
    {
        $d = $this->t()->one('SELECT * FROM member_documents WHERE id = :d AND member_id = :m AND organization_id = :org', ['d' => $doc, 'm' => $id]) ?? throw new HttpException(404);
        return $this->privateFile($d['path'], $d['original_name']);
    }

    public function importForm(Request $r): Response
    {
        return view('gym/members/import', ['branches' => $this->allowedBranches(), 'result' => session()->getFlash('import_result')]);
    }

    public function import(Request $r): Response
    {
        $d = $this->validate($r, ['branch_id' => 'required|int']);
        $f = $r->files['file'] ?? null;
        if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || $f['size'] > 5 * 1024 * 1024) {
            throw new \DomainException('Selecciona un archivo CSV de hasta 5 MB.');
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
        if (!in_array($mime, ['text/plain', 'text/csv', 'application/csv', 'application/vnd.ms-excel'], true)) {
            throw new \DomainException('El archivo debe ser CSV. En Excel: Archivo → Guardar como → CSV UTF-8.');
        }
        $res = $this->m()->import($f['tmp_name'], $d['branch_id']);
        session()->flash('import_result', $res);
        return redirect('/app/members/import');
    }

    public function template(Request $r): Response
    {
        return $this->csv('plantilla-socios.csv', MemberService::IMPORT_COLUMNS, [['Ana', 'López Pérez', '9931234567', '9931234567', 'ana@correo.com', '15/04/1990', '', 'Juan López', '9937654321', '']]);
    }

    public function export(Request $r): Response
    {
        $rep = $this->service(\App\Domain\Reports\ReportService::class)->run('members', ['branch_id' => $r->input('branch_id'), 'status' => $r->input('status')]);
        app()->audit()->log('members.exported', 'member', null, null, ['rows' => count($rep['rows'])]);
        return $this->sheet('socios-' . today_local() . '.xlsx', $rep['columns'], $rep['rows']);
    }

    private function data(Request $r): array
    {
        $d = $this->validate($r, MemberService::RULES + ['branch_id' => 'required|int']);
        $d['branch_id'] = (int) $d['branch_id'];
        return $d;
    }

    private function duplicateBack(Request $r, DuplicateMember $e): Response
    {
        session()->flash('duplicates', $e->matches);
        session()->flash('old', $r->body);
        flash('warning', $e->getMessage());
        return back('/app/members/create');
    }


    protected function privateFile(?string $path, ?string $downloadName = null): Response
    {
        $file = $path ? app()->basePath . '/storage/app/private/' . $path : null;
        if (!$file || !is_file($file) || str_contains($path, '..')) {
            throw new HttpException(404);
        }
        $h = ['Content-Type' => (new \finfo(FILEINFO_MIME_TYPE))->file($file), 'Cache-Control' => 'private, max-age=600'];
        if ($downloadName) {
            $h['Content-Disposition'] = 'inline; filename="' . str_replace('"', '', $downloadName) . '"';
        }
        return new Response((string) file_get_contents($file), 200, $h);
    }
}

final class MembershipPlanController extends GymController
{
    private function ms(): MembershipService
    {
        return $this->service(MembershipService::class);
    }

    public function index(Request $r): Response
    {
        return view('gym/plans/index', ['plans' => $this->ms()->plans()]);
    }

    public function create(Request $r): Response
    {
        return view('gym/plans/form', ['plan' => null, 'branches' => $this->staff()->branches(),
            'activities' => $this->service(\App\Domain\Classes\ClassService::class)->activities(true), 'planActivities' => []]);
    }

    public function store(Request $r): Response
    {
        $id = $this->ms()->savePlan(null, $this->data($r, null));
        $this->service(\App\Domain\Classes\ClassService::class)->setPlanActivities($id, (array) $r->input('activity_ids', []));
        flash('success', 'Plan creado.');
        return redirect('/app/membership-plans');
    }

    public function edit(Request $r, int $id): Response
    {
        $cs = $this->service(\App\Domain\Classes\ClassService::class);
        return view('gym/plans/form', ['plan' => $this->ms()->plan($id), 'branches' => $this->staff()->branches(),
            'activities' => $cs->activities(true), 'planActivities' => $cs->planActivities($id)]);
    }

    public function update(Request $r, int $id): Response
    {
        $this->ms()->plan($id);
        $this->ms()->savePlan($id, $this->data($r, $id));
        $this->service(\App\Domain\Classes\ClassService::class)->setPlanActivities($id, (array) $r->input('activity_ids', []));
        flash('success', 'Plan actualizado. Las membresías ya vendidas conservan su precio y condiciones.');
        return redirect('/app/membership-plans');
    }

    private function data(Request $r, ?int $id): array
    {
        $d = $this->validate($r, [
            'name' => 'required|max:120|unique:membership_plans,name,' . ($id ?? 'NULL') . ',organization_id,' . tenant()->id(),
            'description' => 'nullable|max:500', 'price' => 'required|numeric|min:0|max:999999',
            'duration_type' => 'required|in:' . implode(',', array_keys(MembershipService::TYPES)),
            'duration_days' => 'nullable|int|min:1|max:3650', 'access_limit' => 'nullable|int|min:1|max:10000', 'session_limit' => 'nullable|int|min:1|max:10000',
            'included_classes' => 'nullable|max:500', 'status' => 'required|in:active,inactive', 'branch_ids' => 'nullable|array',
            'from' => 'nullable|time', 'to' => 'nullable|time', 'days' => 'nullable|array',
            'freeze_allowed' => 'nullable|in:1', 'freeze_max_days' => 'nullable|int|min:1|max:365', 'freeze_max_times' => 'nullable|int|min:1|max:12',
            'early_days' => 'nullable|int|min:0|max:365', 'online_sale' => 'nullable|in:1',
        ]);
        if ($d['duration_type'] === 'custom' && !$d['duration_days']) {
            throw new \App\Core\ValidationException(['duration_days' => 'Indica la duración en días.'], $r->all());
        }
        if ($d['duration_type'] === 'visits' && !$d['access_limit']) {
            throw new \App\Core\ValidationException(['access_limit' => 'Indica el número de visitas.'], $r->all());
        }
        if ($d['duration_type'] === 'sessions' && !$d['session_limit']) {
            throw new \App\Core\ValidationException(['session_limit' => 'Indica el número de sesiones.'], $r->all());
        }
        if (($d['from'] && !$d['to']) || (!$d['from'] && $d['to']) || ($d['from'] && $d['from'] >= $d['to'])) {
            throw new \App\Core\ValidationException(['from' => 'Indica un horario válido (inicio antes del fin).'], $r->all());
        }
        $validDays = array_keys(app()->config('labels.weekday'));
        foreach ($d['branch_ids'] as $b) {
            $this->t()->findOrFail('branches', (int) $b);
        }
        return $d + [
            'schedule_rules' => array_filter(['days' => array_values(array_intersect($d['days'], $validDays)), 'from' => $d['from'], 'to' => $d['to']]),
            'freeze_policy' => ['allowed' => !empty($d['freeze_allowed']), 'max_days' => $d['freeze_max_days'], 'max_times' => $d['freeze_max_times']],
            'renewal_policy' => array_filter(['early_days' => $d['early_days']], fn ($v) => $v !== null),
        ];
    }
}

final class MembershipController extends GymController
{
    private function ms(): MembershipService
    {
        return $this->service(MembershipService::class);
    }

    private function back(int $memberId, string $msg): Response
    {
        flash('success', $msg);
        return redirect("/app/members/$memberId?tab=membresias");
    }

    private function memberOf(int $membershipId): int
    {
        return (int) $this->ms()->find($membershipId)['member_id'];
    }

    public function sell(Request $r, int $memberId): Response
    {
        $d = $this->validate($r, ['membership_plan_id' => 'required|int', 'starts_on' => 'required|date', 'discount' => 'nullable|numeric|min:0',
            'discount_reason' => 'nullable|max:255', 'charge_now' => 'nullable|in:1']);
        if ((float) $d['discount'] > 0 && !$d['discount_reason']) {
            throw new \App\Core\ValidationException(['discount_reason' => 'Indica el motivo del descuento.'], $r->all());
        }
        $res = $this->ms()->sell($memberId, $d['membership_plan_id'], $d['starts_on'], (float) $d['discount'], $d['discount_reason']);
        if (!empty($d['charge_now']) && can('payments.create')) {
            return redirect("/app/payments/create?member_id=$memberId&receivable_id={$res['receivable_id']}");
        }
        return $this->back($memberId, 'Membresía vendida. El cargo quedó en cuentas por cobrar.');
    }

    public function renew(Request $r, int $id): Response
    {
        $d = $this->validate($r, ['discount' => 'nullable|numeric|min:0', 'discount_reason' => 'nullable|max:255', 'charge_now' => 'nullable|in:1']);
        $rec = $this->ms()->renew($id, (float) $d['discount'], $d['discount_reason']);
        $mid = $this->memberOf($id);
        if (!empty($d['charge_now']) && can('payments.create')) {
            return redirect("/app/payments/create?member_id=$mid&receivable_id=$rec");
        }
        return $this->back($mid, 'Membresía renovada.');
    }

    public function changePlan(Request $r, int $id): Response
    {
        $d = $this->validate($r, ['membership_plan_id' => 'required|int', 'discount' => 'nullable|numeric|min:0', 'discount_reason' => 'nullable|max:255']);
        $mid = $this->memberOf($id);
        $this->ms()->changePlan($id, $d['membership_plan_id'], (float) $d['discount'], $d['discount_reason']);
        return $this->back($mid, 'Plan cambiado. La membresía anterior quedó en el historial.');
    }

    public function freeze(Request $r, int $id): Response
    {
        $d = $this->validate($r, ['days' => 'required|int|min:1|max:365', 'reason' => 'required|max:255']);
        $this->ms()->freeze($id, $d['days'], $d['reason']);
        return $this->back($this->memberOf($id), 'Membresía congelada.');
    }

    public function unfreeze(Request $r, int $id): Response
    {
        $this->ms()->unfreeze($id);
        return $this->back($this->memberOf($id), 'Membresía reactivada; la vigencia se extendió por los días congelados.');
    }

    public function cancel(Request $r, int $id): Response
    {
        $d = $this->validate($r, ['reason' => 'required|max:255', 'cancel_charges' => 'nullable|in:1']);
        $mid = $this->memberOf($id);
        $this->ms()->cancel($id, $d['reason'], !empty($d['cancel_charges']));
        return $this->back($mid, 'Membresía cancelada.');
    }
}
