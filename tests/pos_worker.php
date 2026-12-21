<?php
declare(strict_types=1);

/** Proceso auxiliar: intenta vender la última pieza al mismo tiempo que otra caja. */

use App\Core\Database;
use App\Domain\Identity\Auth;
use App\Domain\Pos\PosService;
use App\Domain\Tenancy\TenantContext;

$base = dirname(__DIR__);
require $base . '/src/bootstrap.php';
[$_, $dsn, $user, $pass, $orgId, $branchId, $userId, $productId, $startAt] = $argv;
$app = gym_bootstrap($base, ['testing' => true, 'key' => 'clave-de-pruebas-de-32-bytes-minimo-ok', 'db' => ['dsn' => $dsn, 'user' => $user, 'pass' => $pass]]);
$db = $app->make(Database::class);
$app->make(TenantContext::class)->set($db->one('SELECT * FROM organizations WHERE id = ?', [(int) $orgId]), [(int) $branchId], true, (int) $branchId);
// Usuario autenticado sin sesión HTTP (solo para este proceso de prueba).
$auth = $app->make(Auth::class);
$ref = new ReflectionObject($auth);
foreach (['loaded' => true, 'user' => $db->one('SELECT * FROM users WHERE id = ?', [(int) $userId])] as $prop => $value) {
    $p = $ref->getProperty($prop);
    $p->setValue($auth, $value);
}
$method = (int) $db->value("SELECT id FROM payment_methods WHERE organization_id = ? AND kind = 'cash' ORDER BY id LIMIT 1", [(int) $orgId]);
while (microtime(true) < (float) $startAt) {
    usleep(1000);
}
try {
    $app->make(PosService::class)->sell([['product_id' => (int) $productId, 'quantity' => 1]], ['payment_method_id' => $method], bin2hex(random_bytes(12)));
    echo 'sold';
} catch (\DomainException $e) {
    echo str_contains($e->getMessage(), 'existencia') ? 'no-stock' : 'error:' . $e->getMessage();
}
