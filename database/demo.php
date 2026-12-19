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
