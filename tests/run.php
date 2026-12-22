<?php
declare(strict_types=1);

/**
 * Ejecuta todas las pruebas contra una base de datos de pruebas (se borra y recrea).
 * Uso: php tests/run.php [filtro]
 * Variables: TEST_DB_DATABASE, TEST_DB_USERNAME, TEST_DB_PASSWORD, TEST_DB_HOST
 */

use App\Console\Seeder;
use App\Core\Database;
use App\Core\Mailer;
use App\Core\Migrator;
use Tests\AssertionFailed;
use Tests\Fixtures;
use Tests\TestCase;

$base = dirname(__DIR__);
require $base . '/src/bootstrap.php';
require __DIR__ . '/TestCase.php';
require __DIR__ . '/Fixtures.php';
require __DIR__ . '/Tests.php';
require __DIR__ . '/Phase2Tests.php';
require __DIR__ . '/Phase3Tests.php';
require __DIR__ . '/Phase4Tests.php';
require __DIR__ . '/FakeHttp.php';
require __DIR__ . '/Phase5Tests.php';

$env = fn (string $k, string $d) => getenv($k) ?: (App\Core\Env::get(str_replace('TEST_', '', $k)) && $k !== 'TEST_DB_DATABASE' ? App\Core\Env::get(str_replace('TEST_', '', $k)) : $d);
$dbName = getenv('TEST_DB_DATABASE') ?: 'gymcontrol_test';
if (!str_contains($dbName, 'test')) {
    fwrite(STDERR, "Por seguridad la base de pruebas debe contener 'test' en su nombre.\n");
    exit(1);
}
$app = gym_bootstrap($base, [
    'testing' => true, 'debug' => true, 'env' => 'testing',
    'key' => 'clave-de-pruebas-de-32-bytes-minimo-ok',
    'mail' => ['driver' => 'log'],
    'db' => [
        'dsn' => sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $env('TEST_DB_HOST', '127.0.0.1'), $dbName),
        'user' => $env('TEST_DB_USERNAME', 'root'), 'pass' => $env('TEST_DB_PASSWORD', ''),
    ],
]);
$app->bind(Mailer::class, fn ($a) => new Mailer(['driver' => 'log']));
$app->bind(App\Support\HttpClient::class, fn () => Tests\FakeHttp::get());
$db = $app->make(Database::class);

$t0 = microtime(true);
(new Migrator($db, $base . '/database/migrations'))->fresh();
(new Seeder($db, $base))->run();
Fixtures::build($app);

$filter = $argv[1] ?? '';
$classes = ['Tests\UnitTest', 'Tests\AuthTest', 'Tests\TenancyTest', 'Tests\PermissionTest', 'Tests\PlanLimitTest', 'Tests\SaasTest', 'Tests\AuditTest', 'Tests\PagesTest',
    'Tests\MembersTest', 'Tests\MembershipTest', 'Tests\PaymentsTest', 'Tests\CashTest', 'Tests\Phase2PagesTest',
    'Tests\AccessTest', 'Tests\ApiTest', 'Tests\Phase3PagesTest', 'Tests\KioskTest',
    'Tests\ClassesTest', 'Tests\PortalTest', 'Tests\PosTest', 'Tests\OnlineTest', 'Tests\GrowthTest', 'Tests\CatalogImportTest', 'Tests\SocikoMembershipsTest', 'Tests\SignupTest', 'Tests\OrgPurgeTest'];
$passed = 0;
foreach ($classes as $class) {
    foreach (get_class_methods($class) as $method) {
        if (!str_starts_with($method, 'test') || ($filter && !str_contains("$class::$method", $filter))) {
            continue;
        }
        $name = substr($class, 6) . '::' . $method;
        try {
            (new $class())->$method();
            $passed++;
            fwrite(STDOUT, "  ✔ $name\n");
        } catch (AssertionFailed $e) {
            TestCase::$failures[] = "$name: " . $e->getMessage();
            fwrite(STDOUT, "  ✘ $name\n      " . $e->getMessage() . "\n");
        } catch (Throwable $e) {
            TestCase::$failures[] = "$name: " . $e::class . ' ' . $e->getMessage();
            fwrite(STDOUT, "  ✘ $name\n      " . $e::class . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n");
        }
    }
}
$failed = count(TestCase::$failures);
fwrite(STDOUT, sprintf("\n%d pruebas · %d verificaciones · %d fallidas · %.1f s\n", $passed + $failed, TestCase::$assertions, $failed, microtime(true) - $t0));
exit($failed ? 1 : 0);
