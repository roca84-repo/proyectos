<?php
declare(strict_types=1);

/** Proceso auxiliar del escenario 3: intenta reservar el último lugar de una clase al mismo tiempo que otro proceso. */

use App\Core\Database;
use App\Domain\Classes\ClassService;
use App\Domain\Tenancy\TenantContext;

$base = dirname(__DIR__);
require $base . '/src/bootstrap.php';
[$_, $dsn, $user, $pass, $orgId, $sessionId, $memberId, $startAt] = $argv;
$app = gym_bootstrap($base, ['testing' => true, 'key' => 'clave-de-pruebas-de-32-bytes-minimo-ok', 'db' => ['dsn' => $dsn, 'user' => $user, 'pass' => $pass]]);
$db = $app->make(Database::class);
$app->make(TenantContext::class)->set($db->one('SELECT * FROM organizations WHERE id = ?', [(int) $orgId]), [], true, null);
// Ambos procesos arrancan en el mismo instante.
while (microtime(true) < (float) $startAt) {
    usleep(1000);
}
try {
    $r = $app->make(ClassService::class)->book((int) $sessionId, (int) $memberId, 'staff');
    echo $r['status'];
} catch (\DomainException $e) {
    echo str_contains($e->getMessage(), 'llena') ? 'full' : 'error:' . $e->getMessage();
}
