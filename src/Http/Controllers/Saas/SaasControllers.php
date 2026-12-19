<?php
declare(strict_types=1);

namespace App\Http\Controllers\Saas;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Domain\Saas\PlanLimits;
use App\Domain\Saas\SaasMetrics;
use App\Domain\Saas\SubscriptionService;
use App\Domain\Saas\SupportService;
use App\Domain\Tenancy\OrganizationService;
use App\Http\Controllers\Controller;

final class DashboardController extends Controller
{
    public function index(Request $r): Response
    {
        return view('saas/dashboard', ['m' => $this->service(SaasMetrics::class)->summary(today_local('America/Mexico_City'))]);
    }
}

final class OrganizationController extends Controller
{
    private const ORG_RULES = [
        'name' => 'required|max:150', 'legal_name' => 'nullable|max:200', 'rfc' => 'nullable|rfc',
        'business_type' => 'required|in:gym,studio,crossfit', 'email' => 'nullable|email', 'phone' => 'nullable|phone',
        'street' => 'nullable|max:200', 'city' => 'nullable|max:100', 'state' => 'nullable|max:100', 'postal_code' => 'nullable|postal',
        'currency' => 'required|in:MXN,USD',
    ];

    private static function orgRules(): array
    {
        return self::ORG_RULES + ['timezone' => 'required|in:' . implode(',', \DateTimeZone::listIdentifiers(\DateTimeZone::PER_COUNTRY, 'MX'))];
    }

    public function index(Request $r): Response
    {
        $sql = 'SELECT o.*, s.status AS sub_status, s.ends_on, s.billing_cycle, p.name AS plan_name,
                  (SELECT COUNT(*) FROM branches b WHERE b.organization_id = o.id AND b.deleted_at IS NULL) AS branches_count,
                  (SELECT COUNT(*) FROM users u WHERE u.organization_id = o.id AND u.status = \'active\') AS users_count
                FROM organizations o LEFT JOIN saas_subscriptions s ON s.id = o.current_subscription_id
                LEFT JOIN saas_plans p ON p.id = s.saas_plan_id WHERE 1=1';
        $p = [];
        if ($q = $r->input('q')) {
            $sql .= ' AND (o.name LIKE :q OR o.legal_name LIKE :q2 OR o.rfc LIKE :q3 OR o.email LIKE :q4)';
            $p['q'] = $p['q2'] = $p['q3'] = $p['q4'] = '%' . $q . '%';
        }
        if (($st = $r->input('status')) && in_array($st, ['active', 'suspended', 'cancelled'], true)) {
            $sql .= ' AND o.status = :st';
            $p['st'] = $st;
        }
        if ($plan = (int) $r->input('plan_id')) {
            $sql .= ' AND s.saas_plan_id = :plan';
            $p['plan'] = $plan;
        }
        return view('saas/organizations/index', [
            'orgs' => db()->all($sql . ' ORDER BY o.name', $p),
            'plans' => db()->all('SELECT id, name FROM saas_plans ORDER BY sort_order'),
        ]);
    }

    public function create(Request $r): Response
    {
        return view('saas/organizations/create', ['plans' => db()->all('SELECT * FROM saas_plans WHERE is_active = 1 ORDER BY sort_order')]);
    }

    public function store(Request $r): Response
    {
        $d = $this->validate($r, self::orgRules() + [
            'owner_name' => 'required|max:150', 'owner_email' => 'required|email|unique:users,email',
            'owner_password' => 'required|password', 'plan_id' => 'required|int', 'billing_cycle' => 'required|in:monthly,yearly',
            'trial' => 'nullable|in:1', 'branch_name' => 'required|max:120',
        ]);
        $res = $this->service(OrganizationService::class)->create(
            $d, ['name' => $d['owner_name'], 'email' => $d['owner_email'], 'password' => $d['owner_password']],
            $d['plan_id'], $d['billing_cycle'], !empty($d['trial']), $d['branch_name']
        );
        flash('success', 'Empresa registrada. Comparte al propietario su correo y contraseña inicial; al entrar deberá activar la verificación en dos pasos.');
        return redirect('/saas/organizations/' . $res['organization_id']);
    }

    public function show(Request $r, int $id): Response
    {
        $org = db()->one('SELECT * FROM organizations WHERE id = ?', [$id]) ?? throw new HttpException(404);
        $limits = $this->service(PlanLimits::class);
        return view('saas/organizations/show', [
            'org' => $org,
            'sub' => $org['current_subscription_id'] ? db()->one('SELECT s.*, p.name AS plan_name FROM saas_subscriptions s JOIN saas_plans p ON p.id = s.saas_plan_id WHERE s.id = ?', [$org['current_subscription_id']]) : null,
            'periods' => db()->all('SELECT s.*, p.name AS plan_name FROM saas_subscriptions s JOIN saas_plans p ON p.id = s.saas_plan_id WHERE s.organization_id = ? ORDER BY s.id DESC', [$id]),
            'history' => $this->service(SubscriptionService::class)->history($id),
            'branches' => db()->all('SELECT b.*, u.name AS manager_name FROM branches b LEFT JOIN users u ON u.id = b.manager_user_id WHERE b.organization_id = ? AND b.deleted_at IS NULL ORDER BY b.name', [$id]),
            'users' => db()->all('SELECT id, name, email, status, last_login_at, mfa_enabled_at FROM users WHERE organization_id = ? ORDER BY name', [$id]),
            'features' => $limits->features($id),
            'usage' => $limits->usage($id),
            'overrides' => db()->all('SELECT * FROM organization_feature_overrides WHERE organization_id = ?', [$id]),
            'plans' => db()->all('SELECT * FROM saas_plans WHERE is_active = 1 ORDER BY sort_order'),
        ]);
    }

    public function edit(Request $r, int $id): Response
    {
        return view('saas/organizations/edit', ['org' => db()->one('SELECT * FROM organizations WHERE id = ?', [$id]) ?? throw new HttpException(404)]);
    }

    public function update(Request $r, int $id): Response
    {
        db()->one('SELECT id FROM organizations WHERE id = ?', [$id]) ?? throw new HttpException(404);
        $d = $this->validate($r, self::orgRules());
        $this->service(OrganizationService::class)->update($id, $d, 'saas');
        flash('success', 'Empresa actualizada.');
        return redirect("/saas/organizations/$id");
    }

    public function override(Request $r, int $id): Response
    {
        db()->one('SELECT id FROM organizations WHERE id = ?', [$id]) ?? throw new HttpException(404);
        $features = app()->config('saas.features');
        $d = $this->validate($r, ['feature_key' => 'required|in:' . implode(',', array_keys($features)),
            'value' => 'nullable|regex:/^-?\d+$/', 'reason' => 'nullable|max:255']);
        $this->service(OrganizationService::class)->setOverride($id, $d['feature_key'], $d['value'] === null ? null : (string) $d['value'], $d['reason']);
        flash('success', 'Límite actualizado para esta empresa.');
        return redirect("/saas/organizations/$id");
    }
}

final class PlanController extends Controller
{
    public function index(Request $r): Response
    {
        $plans = db()->all('SELECT p.*, (SELECT COUNT(*) FROM organizations o JOIN saas_subscriptions s ON s.id = o.current_subscription_id
                              WHERE s.saas_plan_id = p.id AND o.status <> \'cancelled\') AS orgs_count FROM saas_plans p ORDER BY sort_order');
        $features = [];
        foreach (db()->all('SELECT * FROM saas_plan_features') as $f) {
            $features[$f['saas_plan_id']][$f['feature_key']] = $f['value'];
        }
        return view('saas/plans/index', ['plans' => $plans, 'features' => $features, 'catalog' => app()->config('saas.features')]);
    }

    public function create(Request $r): Response
    {
        return view('saas/plans/form', ['plan' => null, 'values' => [], 'catalog' => app()->config('saas.features')]);
    }

    public function store(Request $r): Response
    {
        $d = $this->data($r, null);
        db()->transaction(function () use ($d) {
            $id = db()->insert('saas_plans', $d['plan'] + ['created_at' => Database::now(), 'updated_at' => Database::now()]);
            $this->saveFeatures($id, $d['features']);
            app()->audit()->log('saas.plan.created', 'saas_plan', $id, null, $d['plan'] + ['features' => $d['features']], origin: 'saas');
        });
        flash('success', 'Plan creado.');
        return redirect('/saas/plans');
    }

    public function edit(Request $r, int $id): Response
    {
        $plan = db()->one('SELECT * FROM saas_plans WHERE id = ?', [$id]) ?? throw new HttpException(404);
        $values = array_column(db()->all('SELECT feature_key, value FROM saas_plan_features WHERE saas_plan_id = ?', [$id]), 'value', 'feature_key');
        return view('saas/plans/form', ['plan' => $plan, 'values' => $values, 'catalog' => app()->config('saas.features')]);
    }

    public function update(Request $r, int $id): Response
    {
        $old = db()->one('SELECT * FROM saas_plans WHERE id = ?', [$id]) ?? throw new HttpException(404);
        $oldFeatures = array_column(db()->all('SELECT feature_key, value FROM saas_plan_features WHERE saas_plan_id = ?', [$id]), 'value', 'feature_key');
        $d = $this->data($r, $id);
        db()->transaction(function () use ($id, $d, $old, $oldFeatures) {
            // El precio nuevo aplica a nuevas contrataciones y renovaciones; las suscripciones vigentes conservan su precio pactado.
            db()->update('saas_plans', $d['plan'] + ['updated_at' => Database::now()], ['id' => $id]);
            db()->query('DELETE FROM saas_plan_features WHERE saas_plan_id = ?', [$id]);
            $this->saveFeatures($id, $d['features']);
            app()->audit()->log('saas.plan.updated', 'saas_plan', $id, array_intersect_key($old, $d['plan']) + ['features' => $oldFeatures],
                $d['plan'] + ['features' => $d['features']], origin: 'saas');
        });
        flash('success', 'Plan actualizado. Las suscripciones vigentes conservan su precio; los límites nuevos aplican de inmediato.');
        return redirect('/saas/plans');
    }

    private function data(Request $r, ?int $id): array
    {
        $d = $this->validate($r, [
            'key' => 'required|regex:/^[a-z0-9_]{2,50}$/|unique:saas_plans,key,' . ($id ?? 'NULL'), 'name' => 'required|max:100',
            'description' => 'nullable|max:500', 'price_monthly' => 'required|numeric|min:0', 'price_yearly' => 'required|numeric|min:0',
            'trial_days' => 'required|int|min:0|max:90', 'sort_order' => 'required|int', 'is_active' => 'nullable|in:1', 'is_public' => 'nullable|in:1',
        ]);
        $features = [];
        foreach (app()->config('saas.features') as $key => [$label, $type]) {
            $v = $r->body['features'][$key] ?? null;
            if ($type === 'limit') {
                if ($v === null || $v === '' || !preg_match('/^-?\d+$/', (string) $v) || (int) $v < -1) {
                    throw new \App\Core\ValidationException(["features.$key" => "Indica un número para «{$label}» (-1 = ilimitado)."], $r->all());
                }
                $features[$key] = (string) (int) $v;
            } elseif ($v === '1') {
                $features[$key] = '1';
            }
        }
        $plan = ['key' => $d['key'], 'name' => $d['name'], 'description' => $d['description'],
            'price_monthly' => number_format((float) $d['price_monthly'], 2, '.', ''), 'price_yearly' => number_format((float) $d['price_yearly'], 2, '.', ''),
            'trial_days' => $d['trial_days'], 'sort_order' => $d['sort_order'], 'is_active' => (int) !empty($d['is_active']), 'is_public' => (int) !empty($d['is_public'])];
        return ['plan' => $plan, 'features' => $features];
    }

    private function saveFeatures(int $planId, array $features): void
    {
        foreach ($features as $k => $v) {
            db()->insert('saas_plan_features', ['saas_plan_id' => $planId, 'feature_key' => $k, 'value' => $v]);
        }
    }
}

final class SubscriptionController extends Controller
{
    private function subs(): SubscriptionService
    {
        return $this->service(SubscriptionService::class);
    }

    public function index(Request $r): Response
    {
        $sql = 'SELECT s.*, o.name AS org_name, p.name AS plan_name, (o.current_subscription_id = s.id) AS is_current
                FROM saas_subscriptions s JOIN organizations o ON o.id = s.organization_id JOIN saas_plans p ON p.id = s.saas_plan_id WHERE 1=1';
        $p = [];
        $status = $r->input('status');
        if ($status && array_key_exists($status, app()->config('labels.sub_status'))) {
            $sql .= ' AND s.status = :st';
            $p['st'] = $status;
        }
        if ($r->input('view', 'current') === 'current') {
            $sql .= ' AND o.current_subscription_id = s.id';
        }
        if ($r->input('expiring')) {
            $sql .= ' AND s.status IN (\'active\',\'trial\') AND s.ends_on <= :soon';
            $p['soon'] = (new \DateTimeImmutable(today_local('America/Mexico_City')))->modify('+' . app()->config('saas.expiring_soon_days') . ' days')->format('Y-m-d');
        }
        return view('saas/subscriptions/index', ['subs' => db()->all($sql . ' ORDER BY s.ends_on', $p),
            'plans' => db()->all('SELECT * FROM saas_plans WHERE is_active = 1 ORDER BY sort_order')]);
    }

    private function orgOf(int $subId): int
    {
        return (int) (db()->value('SELECT organization_id FROM saas_subscriptions WHERE id = ?', [$subId]) ?? throw new HttpException(404));
    }

    public function renew(Request $r, int $id): Response
    {
        $d = $this->validate($r, ['billing_cycle' => 'required|in:monthly,yearly']);
        $this->subs()->renew($id, $d['billing_cycle']);
        flash('success', 'Suscripción renovada.');
        return redirect('/saas/organizations/' . $this->orgOf($id));
    }

    public function changePlan(Request $r, int $id): Response
    {
        $d = $this->validate($r, ['plan_id' => 'required|int', 'billing_cycle' => 'required|in:monthly,yearly', 'notes' => 'nullable|max:500']);
        $this->subs()->changePlan($id, $d['plan_id'], $d['billing_cycle'], $d['notes']);
        flash('success', 'Plan cambiado.');
        return redirect('/saas/organizations/' . $this->orgOf($id));
    }

    public function suspend(Request $r, int $id): Response
    {
        $d = $this->validate($r, ['reason' => 'required|max:255']);
        $this->subs()->suspend($id, $d['reason']);
        flash('success', 'Cuenta suspendida.');
        return redirect('/saas/organizations/' . $this->orgOf($id));
    }

    public function reactivate(Request $r, int $id): Response
    {
        $d = $this->validate($r, ['reason' => 'required|max:255']);
        $this->subs()->reactivate($id, $d['reason']);
        flash('success', 'Cuenta reactivada.');
        return redirect('/saas/organizations/' . $this->orgOf($id));
    }

    public function cancel(Request $r, int $id): Response
    {
        $d = $this->validate($r, ['reason' => 'required|max:255']);
        $this->subs()->cancel($id, $d['reason']);
        flash('success', 'Suscripción cancelada. La empresa ya no podrá entrar.');
        return redirect('/saas/organizations/' . $this->orgOf($id));
    }
}

final class TicketController extends Controller
{
    private function s(): SupportService
    {
        return $this->service(SupportService::class);
    }

    public function index(Request $r): Response
    {
        $f = ['status' => $r->input('status'), 'priority' => $r->input('priority'), 'type' => $r->input('type')];
        foreach ($f as $k => $v) {
            if ($v && !array_key_exists($v, app()->config('labels.ticket_' . $k) ?? [])) {
                $f[$k] = null;
            }
        }
        return view('saas/tickets/index', ['tickets' => $this->s()->list(null, $f), 'filters' => $f]);
    }

    public function show(Request $r, int $id): Response
    {
        return view('saas/tickets/show', ['ticket' => $this->s()->find($id, null),
            'admins' => db()->all("SELECT id, name FROM users WHERE is_superadmin = 1 AND status = 'active' ORDER BY name")]);
    }

    public function reply(Request $r, int $id): Response
    {
        $d = $this->validate($r, ['body' => 'required|max:5000', 'is_internal' => 'nullable|in:1']);
        $this->s()->reply($id, null, auth()->id(), $d['body'], !empty($d['is_internal']));
        return redirect("/saas/tickets/$id");
    }

    public function manage(Request $r, int $id): Response
    {
        $d = $this->validate($r, ['status' => 'required|in:abierto,en_proceso,esperando_cliente,resuelto,cerrado',
            'priority' => 'required|in:baja,media,alta,critica', 'assigned_to' => 'nullable|int']);
        $this->s()->manage($id, $d);
        flash('success', 'Ticket actualizado.');
        return redirect("/saas/tickets/$id");
    }
}

final class AuditController extends Controller
{
    public function index(Request $r): Response
    {
        $sql = 'SELECT a.*, u.name AS user_name, o.name AS org_name, b.name AS branch_name FROM audit_logs a
                LEFT JOIN users u ON u.id = a.user_id LEFT JOIN organizations o ON o.id = a.organization_id
                LEFT JOIN branches b ON b.id = a.branch_id WHERE 1=1';
        $p = [];
        if ($v = (int) $r->input('organization_id')) {
            $sql .= ' AND a.organization_id = :o';
            $p['o'] = $v;
        }
        if ($v = $r->input('action')) {
            $sql .= ' AND a.action LIKE :a';
            $p['a'] = $v . '%';
        }
        $page = max(1, (int) $r->input('page', 1));
        $rows = db()->all($sql . ' ORDER BY a.id DESC LIMIT 51 OFFSET ' . (($page - 1) * 50), $p);
        return view('audit/index', [
            'rows' => array_slice($rows, 0, 50), 'hasMore' => count($rows) > 50, 'page' => $page, 'area' => 'saas',
            'orgs' => db()->all('SELECT id, name FROM organizations ORDER BY name'),
            'integrity' => app()->audit()->verify(),
        ]);
    }
}

/** Ajustes de la plataforma. */
final class PlatformSettingsController extends Controller
{
    public function index(Request $r): Response
    {
        return view('saas/settings', ['superadmin_mfa' => db()->value("SELECT value FROM platform_settings WHERE name = 'superadmin_mfa'") === '1']);
    }

    public function update(Request $r): Response
    {
        $value = $r->input('superadmin_mfa') ? '1' : '0';
        db()->query('INSERT INTO platform_settings (name, value, updated_at) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = VALUES(updated_at)',
            ['superadmin_mfa', $value, \App\Core\Database::now()]);
        app()->audit()->log('platform.settings_updated', null, null, null, ['superadmin_mfa' => $value === '1']);
        flash('success', 'Ajustes guardados.');
        return redirect('/saas/settings');
    }
}
