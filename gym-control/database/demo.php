<?php
/**
 * Datos de PRUEBA para desarrollo y demostraciones (bloqueado en producción).
 * Todo va marcado como demo: empresas "DEMO …" y correos @demo.test.
 * Contraseña de todas las cuentas demo: Demo12345678
 */
declare(strict_types=1);

use App\Core\Database;
use App\Domain\Identity\Auth;
use App\Domain\Tenancy\OrganizationService;

/** @var App\Core\App $app */
$db = $app->make(Database::class);
if ($db->value("SELECT COUNT(*) FROM organizations WHERE name LIKE 'DEMO %'")) {
    fwrite(STDOUT, "Los datos demo ya existen.\n");
    return;
}
$pass = 'Demo12345678';
if (!$db->value("SELECT id FROM users WHERE email = 'super@demo.test'")) {
    $db->insert('users', ['name' => 'Superadmin Demo', 'email' => 'super@demo.test', 'password' => Auth::hashPassword($pass),
        'is_superadmin' => 1, 'status' => 'active', 'created_at' => Database::now(), 'updated_at' => Database::now()]);
}
// Precios de ejemplo solo para el entorno demo (en producción los define el superadministrador).
foreach (['basico' => [499, 4990], 'profesional' => [999, 9990], 'empresarial' => [1999, 19990], 'corporativo' => [3999, 39990]] as $k => [$m, $y]) {
    $db->update('saas_plans', ['price_monthly' => $m, 'price_yearly' => $y], ['key' => $k]);
}
$orgs = $app->make(OrganizationService::class);
$planId = fn (string $k) => (int) $db->value('SELECT id FROM saas_plans WHERE `key` = ?', [$k]);

$a = $orgs->create(['name' => 'DEMO Gimnasio Norte', 'business_type' => 'gym', 'city' => 'Villahermosa', 'state' => 'Tabasco'],
    ['name' => 'Propietario Norte', 'email' => 'dueno@norte.demo.test', 'password' => $pass], $planId('profesional'), 'monthly', false);
$b = $orgs->create(['name' => 'DEMO Box CrossFit Sur', 'business_type' => 'crossfit', 'city' => 'Mérida', 'state' => 'Yucatán'],
    ['name' => 'Propietaria Sur', 'email' => 'duena@sur.demo.test', 'password' => $pass], $planId('basico'), 'monthly', true);

// Personal de la empresa A con distintos roles.
$roleId = fn (int $org, string $key) => (int) $db->value('SELECT id FROM roles WHERE organization_id = ? AND `key` = ?', [$org, $key]);
$branchA = (int) $db->value('SELECT id FROM branches WHERE organization_id = ?', [$a['organization_id']]);
foreach ([['Recepción Norte', 'recepcion@norte.demo.test', 'receptionist'], ['Gerente Norte', 'gerente@norte.demo.test', 'manager'],
          ['Caja Norte', 'caja@norte.demo.test', 'cashier']] as [$name, $email, $role]) {
    $uid = $db->insert('users', ['organization_id' => $a['organization_id'], 'name' => $name, 'email' => $email,
        'password' => Auth::hashPassword($pass), 'status' => 'active', 'created_at' => Database::now(), 'updated_at' => Database::now()]);
    $db->insert('role_user', ['organization_id' => $a['organization_id'], 'role_id' => $roleId($a['organization_id'], $role), 'user_id' => $uid]);
    $db->insert('branch_user', ['organization_id' => $a['organization_id'], 'branch_id' => $branchA, 'user_id' => $uid]);
}
fwrite(STDOUT, "Datos demo creados. Contraseña de todas las cuentas: $pass\n"
    . "  super@demo.test (SaaS) · dueno@norte.demo.test · gerente@norte.demo.test · recepcion@norte.demo.test · duena@sur.demo.test\n");

// ---- Fase 2: planes, socios, membresías, pagos y caja de demostración ----
$ctx = $app->make(App\Domain\Tenancy\TenantContext::class);
$orgA = $db->one('SELECT * FROM organizations WHERE id = ?', [$a['organization_id']]);
$ctx->set($orgA, [$branchA], true, $branchA);
// Sesión en memoria como el propietario (no se guarda), para que la auditoría registre al autor.
$app->request = new App\Core\Request('GET', '/');
session()->start($app->request);
$ownerRow = $db->one('SELECT * FROM users WHERE id = ?', [$a['owner_id']]);
session()->put('auth.user_id', (int) $ownerRow['id']);
session()->put('auth.pwd', App\Domain\Identity\Auth::pwdFingerprint($ownerRow));
auth()->refresh();
$ms = $app->make(App\Domain\Memberships\MembershipService::class);
$members = $app->make(App\Domain\Members\MemberService::class);
$billing = $app->make(App\Domain\Billing\BillingService::class);
$cash = $app->make(App\Domain\Cash\CashService::class);
$planIds = [];
foreach ([['Mensual', 599, 'monthly', null], ['Trimestral', 1599, 'quarterly', null], ['Paquete 10 visitas', 450, 'visits', 10], ['Anual', 5499, 'annual', null]] as [$n, $p, $t, $v]) {
    $planIds[$n] = $ms->savePlan(null, ['name' => $n, 'price' => $p, 'duration_type' => $t, 'duration_days' => $t === 'visits' ? 60 : null, 'access_limit' => $v,
        'session_limit' => null, 'status' => 'active', 'branch_ids' => [], 'freeze_policy' => ['allowed' => $t !== 'visits', 'max_days' => 30, 'max_times' => 1],
        'renewal_policy' => ['early_days' => 15], 'schedule_rules' => []]);
}
$cash->open((int) $db->value('SELECT id FROM cash_registers WHERE organization_id = ?', [$a['organization_id']]), 500);
$names = [['Ana', 'Torres'], ['Luis', 'Hernández'], ['María', 'García'], ['Jorge', 'Ramírez'], ['Sofía', 'Cruz'], ['Diego', 'Morales'], ['Valeria', 'Ortiz'], ['Carlos', 'Jiménez']];
$cashId = $app->make(App\Domain\Billing\BillingService::class)->methods()[0]['id'];
foreach ($names as $i => [$f, $l]) {
    $mid = $members->create(['branch_id' => $branchA, 'first_name' => $f, 'last_name' => $l . ' (demo)', 'phone' => '99300000' . sprintf('%02d', $i), 'email' => strtolower($f) . "$i@demo.test"]);
    $plan = array_values($planIds)[$i % 4];
    $start = (new DateTimeImmutable(today_local()))->modify('-' . (5 + $i * 3) . ' days')->format('Y-m-d');
    $res = $ms->sell($mid, $plan, $start);
    $total = (float) $db->value('SELECT total FROM receivables WHERE id = ?', [$res['receivable_id']]);
    if ($i % 3 !== 2) {
        $billing->pay($mid, $i % 4 === 1 ? round($total / 2, 2) : $total, (int) $cashId, null, [$res['receivable_id']], bin2hex(random_bytes(16)));
    }
}
fwrite(STDOUT, "Fase 2 demo: 4 planes, 8 socios, pagos y caja abierta en DEMO Gimnasio Norte.\n");
