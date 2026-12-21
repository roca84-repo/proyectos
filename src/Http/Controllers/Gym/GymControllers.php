<?php
declare(strict_types=1);

namespace App\Http\Controllers\Gym;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Domain\Identity\AccountService;
use App\Domain\Saas\PlanLimits;
use App\Domain\Saas\SubscriptionService;
use App\Domain\Saas\SupportService;
use App\Domain\Tenancy\OrganizationService;
use App\Domain\Tenancy\StaffService;
use App\Domain\Tenancy\TenantDb;
use App\Http\Controllers\Controller;

abstract class GymController extends Controller
{
    protected function staff(): StaffService
    {
        return $this->service(StaffService::class);
    }

    protected function allowedBranches(): array
    {
        return array_values(array_filter($this->staff()->branches(), fn ($b) => tenant()->canUseBranch((int) $b['id'])));
    }

    protected function t(): TenantDb
    {
        return $this->service(TenantDb::class);
    }

    /** Exportación en Excel nativo (.xlsx). */
    protected function sheet(string $filename, array $header, array $rows): Response
    {
        return new Response(\App\Support\Xlsx::build($header, $rows, preg_replace('/[-_]\d{4}-\d{2}-\d{2}$/', '', pathinfo($filename, PATHINFO_FILENAME))), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"', 'Cache-Control' => 'private, no-store',
        ]);
    }

    /** Respuesta CSV con BOM (plantilla de importación). */
    protected function csv(string $filename, array $header, array $rows): Response
    {
        $fh = fopen('php://temp', 'w+');
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, $header);
        foreach ($rows as $row) {
            // Evita inyección de fórmulas al abrir en Excel.
            fputcsv($fh, array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v, $row));
        }
        rewind($fh);
        return new Response((string) stream_get_contents($fh), 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ]);
    }
}

final class DashboardController extends GymController
{
    public function index(Request $r): Response
    {
        $orgId = tenant()->id();
        $limits = $this->service(PlanLimits::class);
        $org = tenant()->organization();
        $sub = db()->one('SELECT s.*, p.name AS plan_name FROM saas_subscriptions s JOIN saas_plans p ON p.id = s.saas_plan_id WHERE s.id = ?', [$org['current_subscription_id']]);
        return view('gym/dashboard', [
            'sub' => $sub,
            'features' => $limits->features($orgId),
            'usage' => $limits->usage($orgId),
            'branches' => $this->staff()->branches(),
            'recent' => can('audit.view') ? $this->t()->all(
                'SELECT a.action, a.entity_type, a.created_at, u.name AS user_name FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id
                 WHERE a.organization_id = :org ORDER BY a.id DESC LIMIT 8') : [],
            'locked' => (int) $this->t()->value('SELECT COUNT(*) FROM users WHERE organization_id = :org AND locked_until > UTC_TIMESTAMP()'),
            'withoutMfa' => (int) $this->t()->value("SELECT COUNT(*) FROM users WHERE organization_id = :org AND status = 'active' AND mfa_enabled_at IS NULL"),
            'kpi' => $this->service(\App\Domain\Reports\ReportService::class)->dashboard($r->input('all') ? null : tenant()->branchId()),
            'cls' => can('classes.view') ? $this->service(\App\Domain\Reports\ReportService::class)->classesToday($r->input('all') ? null : tenant()->branchId()) : null,
            'att' => can('access.view') ? $this->service(\App\Domain\Reports\ReportService::class)->attendanceDashboard($r->input('all') ? null : tenant()->branchId()) : null,
            'shop' => $this->shopKpi($r->input('all') ? null : tenant()->branchId()),
            'allBranches' => (bool) $r->input('all'),
        ]);
    }

    /** Ventas de mostrador de hoy y productos bajo su mínimo (solo si la empresa ya tiene productos). */
    private function shopKpi(?int $branch): ?array
    {
        if ((!can('pos.view') && !can('inventory.view')) || !$this->t()->value('SELECT 1 FROM products WHERE organization_id = :org LIMIT 1')) {
            return null;
        }
        $tz = new \DateTimeZone(tenant()->organization()['timezone'] ?? 'America/Mexico_City');
        $start = (new \DateTimeImmutable(today_local() . ' 00:00:00', $tz))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $p = ['s' => $start];
        $w = '';
        if ($branch) {
            $w = ' AND branch_id = :b';
            $p['b'] = $branch;
        }
        $sales = $this->t()->one("SELECT COUNT(*) n, COALESCE(SUM(total - refunded), 0) amount FROM sales WHERE organization_id = :org AND created_at >= :s$w", $p);
        $inv = $this->service(\App\Domain\Inventory\InventoryService::class);
        $low = 0;
        foreach ($branch ? [$branch] : tenant()->allowedBranchIds() as $b) {
            $low += $inv->lowStockCount((int) $b);
        }
        return ['sales' => (int) $sales['n'], 'amount' => (float) $sales['amount'], 'low' => $low];
    }

    public function switchBranch(Request $r): Response
    {
        $id = (int) $r->input('branch_id');
        tenant()->assertBranch($id);
        session()->put('branch_id', $id);
        return back('/app');
    }

    public function search(Request $r): Response
    {
        $q = mb_substr((string) $r->input('q', ''), 0, 80);
        $results = [];
        if (mb_strlen($q) >= 2 || ctype_digit($q)) {
            $like = '%' . $q . '%';
            if (can('members.view')) {
                foreach (app()->make(\App\Domain\Members\MemberService::class)->search(['q' => $q], 1, 15)['rows'] as $m) {
                    $results[] = ['type' => 'Socio', 'title' => '#' . $m['member_number'] . ' ' . $m['first_name'] . ' ' . $m['last_name'],
                        'subtitle' => trim(($m['phone'] ?? '') . ' ' . label('member_status', $m['status'])), 'url' => "/app/members/{$m['id']}"];
                }
            }
            if (can('users.view')) {
                foreach ($this->t()->all('SELECT id, name, email FROM users WHERE organization_id = :org AND (name LIKE :q OR email LIKE :q2) LIMIT 10', ['q' => $like, 'q2' => $like]) as $u) {
                    $results[] = ['type' => 'Usuario', 'title' => $u['name'], 'subtitle' => $u['email'], 'url' => can('users.update') ? "/app/users/{$u['id']}/edit" : '/app/users'];
                }
            }
            if (can('branches.view')) {
                foreach ($this->t()->all('SELECT id, name, city FROM branches WHERE organization_id = :org AND deleted_at IS NULL AND name LIKE :q LIMIT 10', ['q' => $like]) as $b) {
                    $results[] = ['type' => 'Sucursal', 'title' => $b['name'], 'subtitle' => $b['city'], 'url' => can('branches.update') ? "/app/branches/{$b['id']}/edit" : '/app/branches'];
                }
            }
        }
        return view('gym/search', ['q' => $q, 'results' => $results]);
    }
}

final class BranchController extends GymController
{
    private const RULES = [
        'name' => 'required|max:120', 'street' => 'nullable|max:200', 'city' => 'nullable|max:100', 'state' => 'nullable|max:100',
        'postal_code' => 'nullable|postal', 'phone' => 'nullable|phone', 'manager_user_id' => 'nullable|int',
        'status' => 'required|in:active,inactive',
    ];

    public function index(Request $r): Response
    {
        return view('gym/branches/index', ['branches' => $this->staff()->branches()]);
    }

    public function create(Request $r): Response
    {
        return view('gym/branches/form', ['branch' => null, 'managers' => $this->managers()]);
    }

    public function store(Request $r): Response
    {
        $d = $this->data($r);
        $this->staff()->createBranch($d);
        flash('success', 'Sucursal creada.');
        return redirect('/app/branches');
    }

    public function edit(Request $r, int $id): Response
    {
        return view('gym/branches/form', ['branch' => $this->t()->findOrFail('branches', $id), 'managers' => $this->managers()]);
    }

    public function update(Request $r, int $id): Response
    {
        $this->t()->findOrFail('branches', $id);
        $this->staff()->updateBranch($id, $this->data($r, $id));
        flash('success', 'Sucursal actualizada.');
        return redirect('/app/branches');
    }

    public function deactivate(Request $r, int $id): Response
    {
        $this->staff()->deactivateBranch($id);
        flash('success', 'Sucursal desactivada.');
        return redirect('/app/branches');
    }

    private function data(Request $r, ?int $id = null): array
    {
        $rules = self::RULES;
        $rules['name'] .= '|unique:branches,name,' . ($id ?? 'NULL') . ',organization_id,' . tenant()->id();
        $d = $this->validate($r, $rules);
        $hours = [];
        foreach (array_keys(app()->config('labels.weekday')) as $day) {
            $open = $r->body['hours'][$day]['open'] ?? '';
            $close = $r->body['hours'][$day]['close'] ?? '';
            if ($open === '' && $close === '') {
                continue;
            }
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $open) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $close) || $open >= $close) {
                throw new \App\Core\ValidationException(['hours' => 'Revisa el horario de ' . app()->config("labels.weekday.$day") . ': la apertura debe ser antes del cierre.'], $r->all());
            }
            $hours[$day] = [[$open, $close]];
        }
        $d['opening_hours'] = $hours;
        return $d;
    }

    private function managers(): array
    {
        return $this->t()->all("SELECT id, name FROM users WHERE organization_id = :org AND status = 'active' ORDER BY name");
    }
}

final class UserController extends GymController
{
    public function index(Request $r): Response
    {
        $filters = ['q' => $r->input('q'), 'status' => $r->input('status'), 'branch_id' => $r->input('branch_id')];
        $all = $this->staff()->users($filters);
        $page = max(1, (int) $r->input('page', 1));
        $per = 25;
        return view('gym/users/index', [
            'users' => array_slice($all, ($page - 1) * $per, $per), 'total' => count($all), 'page' => $page, 'per' => $per,
            'filters' => $filters, 'branches' => $this->staff()->branches(),
        ]);
    }

    public function export(Request $r): Response
    {
        $rows = array_map(fn ($u) => [$u['name'], $u['email'], $u['phone'], label('user_status', $u['status']), $u['roles'], $u['branches'],
            $u['mfa_enabled_at'] ? 'Sí' : 'No', local_dt($u['last_login_at'])], $this->staff()->users());
        app()->audit()->log('users.exported', 'user', null, null, ['rows' => count($rows)]);
        return $this->sheet('usuarios-' . today_local() . '.xlsx', ['Nombre', 'Correo', 'Teléfono', 'Estado', 'Roles', 'Sucursales', 'MFA', 'Último acceso'], $rows);
    }

    public function create(Request $r): Response
    {
        return view('gym/users/form', $this->formData(null));
    }

    public function store(Request $r): Response
    {
        $d = $this->validate($r, [
            'name' => 'required|max:150', 'email' => 'required|email|unique:users,email', 'phone' => 'nullable|phone',
            'password' => 'required|password|confirmed', 'role_ids' => 'required|array', 'branch_ids' => 'required|array',
        ]);
        $this->staff()->createUser($d, auth()->user());
        flash('success', 'Usuario creado.');
        return redirect('/app/users');
    }

    public function edit(Request $r, int $id): Response
    {
        $user = $this->t()->findOrFail('users', $id);
        return view('gym/users/form', $this->formData($user) + [
            'sessions' => app()->make(AccountService::class)->sessions($id),
        ]);
    }

    public function update(Request $r, int $id): Response
    {
        $this->t()->findOrFail('users', $id);
        $d = $this->validate($r, [
            'name' => 'required|max:150', 'email' => "required|email|unique:users,email,$id", 'phone' => 'nullable|phone',
            'role_ids' => 'required|array', 'branch_ids' => 'required|array',
            'password' => 'nullable|password|confirmed',
        ]);
        $this->staff()->updateUser($id, $d, auth()->user());
        if (!empty($d['password'])) {
            $this->staff()->setUserPassword($id, $d['password'], auth()->user());
        }
        flash('success', !empty($d['password']) ? 'Usuario actualizado y contraseña cambiada. Se cerraron sus sesiones.' : 'Usuario actualizado.');
        return redirect('/app/users');
    }

    public function status(Request $r, int $id): Response
    {
        $d = $this->validate($r, ['status' => 'required|in:active,disabled']);
        $this->staff()->setUserStatus($id, $d['status'], auth()->user());
        flash('success', $d['status'] === 'active' ? 'Usuario reactivado.' : 'Usuario desactivado y sus sesiones cerradas.');
        return back('/app/users');
    }

    public function resetMfa(Request $r, int $id): Response
    {
        $user = $this->t()->findOrFail('users', $id);
        if ($id === auth()->id()) {
            throw new \DomainException('Administra tu propia verificación desde «Mi cuenta».');
        }
        app()->make(AccountService::class)->disableMfa($user, auth()->user());
        app()->make(AccountService::class)->revokeAll($id);
        flash('success', 'Se restableció la verificación en dos pasos. El usuario deberá configurarla de nuevo.');
        return back('/app/users');
    }

    public function revokeSessions(Request $r, int $id): Response
    {
        $this->t()->findOrFail('users', $id);
        $n = app()->make(AccountService::class)->revokeAll($id, $id === auth()->id() ? session()->id() : null);
        flash('success', "Se cerraron $n sesión(es).");
        return back('/app/users');
    }

    private function formData(?array $user): array
    {
        return [
            'user' => $user,
            'roles' => $this->staff()->roles(),
            'branches' => array_filter($this->staff()->branches(), fn ($b) => tenant()->canUseBranch((int) $b['id'])),
            'selectedRoles' => $user ? $this->staff()->userRoleIds((int) $user['id']) : [],
            'selectedBranches' => $user ? $this->staff()->userBranchIds((int) $user['id']) : [tenant()->branchId()],
        ];
    }
}

final class RoleController extends GymController
{
    public function index(Request $r): Response
    {
        return view('gym/roles/index', ['roles' => $this->staff()->roles()]);
    }

    public function create(Request $r): Response
    {
        return view('gym/roles/form', ['role' => null, 'selected' => [], 'catalog' => $this->catalog()]);
    }

    public function store(Request $r): Response
    {
        $d = $this->validate($r, ['name' => 'required|max:100|unique:roles,name,NULL,organization_id,' . tenant()->id(),
            'description' => 'nullable|max:255', 'permissions' => 'nullable|array', 'requires_mfa' => 'nullable|in:1']);
        $this->staff()->saveRole(null, $d, auth()->user());
        flash('success', 'Rol creado.');
        return redirect('/app/roles');
    }

    public function edit(Request $r, int $id): Response
    {
        $role = $this->t()->findOrFail('roles', $id);
        return view('gym/roles/form', ['role' => $role, 'selected' => $this->staff()->rolePermissionKeys($id), 'catalog' => $this->catalog()]);
    }

    public function update(Request $r, int $id): Response
    {
        $this->t()->findOrFail('roles', $id);
        $d = $this->validate($r, ['name' => "required|max:100|unique:roles,name,$id,organization_id," . tenant()->id(),
            'description' => 'nullable|max:255', 'permissions' => 'nullable|array', 'requires_mfa' => 'nullable|in:1']);
        $this->staff()->saveRole($id, $d, auth()->user());
        flash('success', 'Rol actualizado.');
        return redirect('/app/roles');
    }

    public function destroy(Request $r, int $id): Response
    {
        $this->staff()->deleteRole($id);
        flash('success', 'Rol eliminado.');
        return redirect('/app/roles');
    }

    private function catalog(): array
    {
        return require app()->basePath . '/config/permissions.php';
    }
}

final class SettingsController extends GymController
{
    public function show(Request $r): Response
    {
        return view('gym/settings', ['org' => db()->one('SELECT * FROM organizations WHERE id = ?', [tenant()->id()])]);
    }

    public function update(Request $r): Response
    {
        $d = $this->validate($r, [
            'name' => 'required|max:150', 'legal_name' => 'nullable|max:200', 'rfc' => 'nullable|rfc', 'email' => 'nullable|email',
            'phone' => 'nullable|phone', 'street' => 'nullable|max:200', 'city' => 'nullable|max:100', 'state' => 'nullable|max:100',
            'postal_code' => 'nullable|postal', 'timezone' => 'required|in:' . implode(',', \DateTimeZone::listIdentifiers(\DateTimeZone::PER_COUNTRY, 'MX')),
            'business_type' => 'required|in:gym,studio,crossfit', 'duplicate_rules' => 'nullable|array',
            'duplicate_entry_minutes' => 'nullable|int|min:0|max:240', 'require_mfa' => 'nullable|in:1', 'member_qr' => 'nullable|in:1',
            'allow_negative_stock' => 'nullable|in:1',
        ]);
        $settings = json_decode((string) (db()->value('SELECT settings FROM organizations WHERE id = ?', [tenant()->id()]) ?? '{}'), true) ?: [];
        $settings['duplicate_rules'] = array_values(array_intersect($d['duplicate_rules'], ['phone', 'email', 'name_birth']));
        $settings['duplicate_entry_minutes'] = $d['duplicate_entry_minutes'] ?? 10;
        $settings['require_mfa'] = !empty($d['require_mfa']);
        $settings['member_qr'] = !empty($d['member_qr']);
        $settings['pos'] = ['allow_negative_stock' => !empty($d['allow_negative_stock'])] + ($settings['pos'] ?? []);
        unset($d['duplicate_rules'], $d['duplicate_entry_minutes'], $d['require_mfa'], $d['member_qr'], $d['allow_negative_stock']);
        $d['settings'] = json_encode($settings);
        $this->service(OrganizationService::class)->update(tenant()->id(), $d);
        flash('success', 'Datos de la empresa actualizados.');
        return redirect('/app/settings');
    }

    public function uploadLogo(Request $r): Response
    {
        $f = $r->files['logo'] ?? null;
        $cfg = app()->config('uploads');
        if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name']) && !app()->config('testing')) {
            throw new \DomainException('Selecciona una imagen.');
        }
        if ($f['size'] > $cfg['logo_max_kb'] * 1024) {
            throw new \DomainException("El logotipo no puede pesar más de {$cfg['logo_max_kb']} KB.");
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']); // tipo real, no el que dice el navegador
        if (!isset($cfg['logo_mimes'][$mime]) || @getimagesize($f['tmp_name']) === false) {
            throw new \DomainException('Formato no permitido. Usa PNG, JPG o WEBP.');
        }
        $dir = app()->basePath . '/storage/app/private/logos/' . tenant()->id();
        @mkdir($dir, 0750, true);
        $name = bin2hex(random_bytes(12)) . '.' . $cfg['logo_mimes'][$mime];
        $ok = app()->config('testing') ? copy($f['tmp_name'], "$dir/$name") : move_uploaded_file($f['tmp_name'], "$dir/$name");
        if (!$ok) {
            throw new \RuntimeException('No se pudo guardar el archivo');
        }
        $this->service(OrganizationService::class)->update(tenant()->id(), ['logo_path' => 'logos/' . tenant()->id() . '/' . $name]);
        flash('success', 'Logotipo actualizado.');
        return redirect('/app/settings');
    }

    public function methods(Request $r): Response
    {
        return view('gym/settings_methods', ['methods' => $this->t()->all('SELECT * FROM payment_methods WHERE organization_id = :org ORDER BY sort_order, name')]);
    }

    public function saveMethod(Request $r): Response
    {
        if ($id = (int) $r->input('toggle_id')) {
            $m = $this->t()->findOrFail('payment_methods', $id);
            if ($m['kind'] === 'online') {
                throw new \DomainException('Los pagos en línea se cobran con la liga de pago, no en recepción.');
            }
            $this->t()->update('payment_methods', ['is_active' => $m['is_active'] ? 0 : 1], ['id' => $id]);
            app()->audit()->log('payment_method.toggled', 'payment_method', $id, ['is_active' => $m['is_active']], ['is_active' => $m['is_active'] ? 0 : 1]);
            flash('success', 'Método actualizado.');
            return redirect('/app/settings/payment-methods');
        }
        $d = $this->validate($r, ['name' => 'required|max:60', 'kind' => 'required|in:cash,transfer,card,terminal,other', 'requires_reference' => 'nullable|in:1']);
        if ($this->t()->value('SELECT id FROM payment_methods WHERE organization_id = :org AND name = :n', ['n' => $d['name']])) {
            throw new \DomainException('Ya existe un método con ese nombre.');
        }
        $id = $this->t()->insert('payment_methods', ['name' => $d['name'], 'kind' => $d['kind'], 'requires_reference' => (int) !empty($d['requires_reference']), 'sort_order' => 50]);
        app()->audit()->log('payment_method.created', 'payment_method', $id, null, $d);
        flash('success', 'Método de pago agregado.');
        return redirect('/app/settings/payment-methods');
    }

    /** Los archivos viven fuera de public/; se sirven solo a usuarios de la empresa. */
    public function logo(Request $r): Response
    {
        $path = tenant()->organization()['logo_path'];
        $file = $path ? app()->basePath . '/storage/app/private/' . $path : null;
        if (!$file || !is_file($file)) {
            throw new HttpException(404);
        }
        return new Response((string) file_get_contents($file), 200, [
            'Content-Type' => (new \finfo(FILEINFO_MIME_TYPE))->file($file), 'Cache-Control' => 'private, max-age=3600',
        ]);
    }
}

final class SubscriptionController extends GymController
{
    public function show(Request $r): Response
    {
        $org = tenant()->organization();
        $limits = $this->service(PlanLimits::class);
        return view('gym/subscription', [
            'sub' => db()->one('SELECT s.*, p.name AS plan_name, p.description AS plan_description FROM saas_subscriptions s JOIN saas_plans p ON p.id = s.saas_plan_id WHERE s.id = ?', [$org['current_subscription_id']]),
            'features' => $limits->features((int) $org['id']),
            'usage' => $limits->usage((int) $org['id']),
            'history' => $this->service(SubscriptionService::class)->history((int) $org['id']),
        ]);
    }
}

final class AuditController extends GymController
{
    private function query(Request $r, int $limit, int $offset = 0): array
    {
        $sql = 'SELECT a.*, u.name AS user_name, b.name AS branch_name FROM audit_logs a
                LEFT JOIN users u ON u.id = a.user_id LEFT JOIN branches b ON b.id = a.branch_id WHERE a.organization_id = :org';
        $p = [];
        if ($v = $r->input('action')) {
            $sql .= ' AND a.action LIKE :action';
            $p['action'] = $v . '%';
        }
        if ($v = (int) $r->input('user_id')) {
            $sql .= ' AND a.user_id = :uid';
            $p['uid'] = $v;
        }
        if (($v = $r->input('from')) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
            $sql .= ' AND a.created_at >= :from';
            $p['from'] = $v . ' 00:00:00';
        }
        if (($v = $r->input('to')) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
            $sql .= ' AND a.created_at <= :to';
            $p['to'] = $v . ' 23:59:59';
        }
        return $this->t()->all($sql . " ORDER BY a.id DESC LIMIT $limit OFFSET $offset", $p);
    }

    public function index(Request $r): Response
    {
        $page = max(1, (int) $r->input('page', 1));
        $rows = $this->query($r, 51, ($page - 1) * 50);
        return view('audit/index', [
            'rows' => array_slice($rows, 0, 50), 'hasMore' => count($rows) > 50, 'page' => $page, 'area' => 'gym',
            'users' => $this->t()->all('SELECT id, name FROM users WHERE organization_id = :org ORDER BY name'),
        ]);
    }

    public function export(Request $r): Response
    {
        $rows = array_map(fn ($a) => [local_dt($a['created_at'], 'd/m/Y H:i:s'), $a['user_name'], $a['branch_name'], $a['action'],
            $a['entity_type'], $a['entity_id'], $a['old_values'], $a['new_values'], $a['ip'], $a['origin']], $this->query($r, 10000));
        app()->audit()->log('audit.exported', null, null, null, ['rows' => count($rows)]);
        return $this->sheet('auditoria-' . today_local() . '.xlsx', ['Fecha', 'Usuario', 'Sucursal', 'Acción', 'Entidad', 'ID', 'Antes', 'Después', 'IP', 'Origen'], $rows);
    }
}

final class SupportController extends GymController
{
    private function s(): SupportService
    {
        return $this->service(SupportService::class);
    }

    public function index(Request $r): Response
    {
        return view('gym/support/index', ['tickets' => $this->s()->list(tenant()->id())]);
    }

    public function create(Request $r): Response
    {
        return view('gym/support/create');
    }

    public function store(Request $r): Response
    {
        $d = $this->validate($r, ['type' => 'required|in:ticket,incidencia', 'subject' => 'required|max:200',
            'priority' => 'required|in:baja,media,alta,critica', 'body' => 'required|max:5000']);
        $id = $this->s()->open(tenant()->id(), auth()->id(), $d);
        flash('success', 'Ticket enviado. Te responderemos aquí mismo.');
        return redirect("/app/support/$id");
    }

    public function show(Request $r, int $id): Response
    {
        return view('gym/support/show', ['ticket' => $this->s()->find($id, tenant()->id())]);
    }

    public function reply(Request $r, int $id): Response
    {
        $d = $this->validate($r, ['body' => 'required|max:5000']);
        $this->s()->reply($id, tenant()->id(), auth()->id(), $d['body']);
        return redirect("/app/support/$id");
    }
}
