<?php
declare(strict_types=1);

/** Proceso auxiliar de la prueba de concurrencia: intenta crear una sucursal tras una pausa. */

use App\Core\Database;
use App\Domain\Saas\LimitExceeded;
use App\Domain\Saas\PlanLimits;

$base = dirname(__DIR__);
require $base . '/src/bootstrap.php';
[$_, $dsn, $user, $pass, $orgId, $name] = $argv;
$app = gym_bootstrap($base, ['testing' => true, 'key' => 'clave-de-pruebas-de-32-bytes-minimo-ok', 'db' => ['dsn' => $dsn, 'user' => $user, 'pass' => $pass]]);
$db = $app->make(Database::class);
try {
    $app->make(PlanLimits::class)->guard((int) $orgId, 'max_branches', function () use ($db, $orgId, $name) {
        usleep(400_000); // ensancha la ventana de carrera
        return $db->insert('branches', ['organization_id' => (int) $orgId, 'name' => $name, 'status' => 'active',
            'created_at' => Database::now(), 'updated_at' => Database::now()]);
    });
    echo 'ok';
} catch (LimitExceeded) {
    echo 'limit';
}
