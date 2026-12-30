<?php
declare(strict_types=1);

use App\Core\App;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Env;
use App\Core\Mailer;
use App\Core\RateLimiter;
use App\Core\Router;
use App\Core\Session;
use App\Core\Validator;
use App\Domain\Audit\AuditLogger;
use App\Domain\Identity\AccountService;
use App\Domain\Identity\Auth;
use App\Domain\Identity\Gate;
use App\Domain\Saas\PlanLimits;
use App\Domain\Saas\SaasMetrics;
use App\Domain\Saas\SubscriptionService;
use App\Domain\Saas\SupportService;
use App\Domain\Tenancy\OrganizationService;
use App\Domain\Tenancy\StaffService;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Tenancy\TenantDb;

if (PHP_VERSION_ID < 80200) {
    http_response_code(500);
    exit('GYM CONTROL requiere PHP 8.2 o superior. Cámbialo en cPanel > Seleccionar versión de PHP.');
}

$base = dirname(__DIR__);

/**
 * Autocargador por mapa de clases: varios archivos contienen más de una clase pequeña.
 * El mapa se reconstruye si falta una clase (desarrollo) o con: php bin/console cache:clear
 */
spl_autoload_register(function (string $class) use ($base): void {
    static $map = null;
    $cache = $base . '/storage/cache/classmap.php';
    $build = function () use ($base, $cache): array {
        $map = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base . '/src', FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $src = file_get_contents($file->getPathname());
            if (!preg_match('/^namespace\s+([^;]+);/m', $src, $ns)) {
                continue;
            }
            preg_match_all('/^(?:final\s+|abstract\s+|readonly\s+)*(?:class|interface|trait|enum)\s+(\w+)/m', $src, $m);
            foreach ($m[1] as $name) {
                $map[$ns[1] . '\\' . $name] = $file->getPathname();
            }
        }
        @mkdir(dirname($cache), 0750, true);
        @file_put_contents($cache, '<?php return ' . var_export($map, true) . ';');
        return $map;
    };
    $map ??= is_file($cache) ? require $cache : $build();
    if (!isset($map[$class]) || !is_file($map[$class])) {
        $map = $build();
    }
    if (isset($map[$class])) {
        require_once $map[$class];
    }
});

require $base . '/src/Support/helpers.php';
require $base . '/src/Support/ui.php';

Env::load($base . '/.env');

/** @param array $overrides configuración que reemplaza a la del archivo (pruebas) */
function gym_bootstrap(string $base, array $overrides = []): App
{
    $config = require $base . '/config/app.php';
    $config['saas'] = require $base . '/config/saas.php';
    $config = array_replace_recursive($config, $overrides);
    $app = new App($base, $config);

    $app->bind(Database::class, fn (App $a) => new Database($a->config('db.dsn'), $a->config('db.user'), $a->config('db.pass')));
    $app->bind(Crypto::class, fn (App $a) => new Crypto((string) $a->config('key')));
    $app->bind(Session::class, fn (App $a) => new Session($a->make(Database::class), $a->config('session.cookie'),
        (int) $a->config('session.lifetime'), !$a->config('testing')));
    $app->bind(RateLimiter::class, fn (App $a) => new RateLimiter($a->make(Database::class)));
    $app->bind(Validator::class, fn (App $a) => new Validator($a->make(Database::class)));
    $app->bind(Mailer::class, fn (App $a) => new Mailer($a->config('mail')));
    $app->bind(AuditLogger::class, fn (App $a) => new AuditLogger($a->make(Database::class)));
    $app->bind(Gate::class, fn (App $a) => new Gate($a->make(Database::class)));
    $app->bind(Auth::class, fn (App $a) => new Auth($a->make(Database::class), $a->make(RateLimiter::class), $a->make(Crypto::class)));
    $app->bind(AccountService::class, fn (App $a) => new AccountService($a->make(Database::class), $a->make(Crypto::class)));
    $app->bind(TenantContext::class, fn () => new TenantContext());
    $app->bind(TenantDb::class, fn (App $a) => new TenantDb($a->make(Database::class), $a->make(TenantContext::class)));
    $app->bind(PlanLimits::class, fn (App $a) => new PlanLimits($a->make(Database::class)));
    $app->bind(SubscriptionService::class, fn (App $a) => new SubscriptionService($a->make(Database::class)));
    $app->bind(OrganizationService::class, fn (App $a) => new OrganizationService($a->make(Database::class)));
    $app->bind(StaffService::class, fn (App $a) => new StaffService($a->make(Database::class), $a->make(TenantDb::class),
        $a->make(PlanLimits::class), $a->make(Gate::class)));
    $app->bind(SupportService::class, fn (App $a) => new SupportService($a->make(Database::class)));
    $app->bind(SaasMetrics::class, fn (App $a) => new SaasMetrics($a->make(Database::class)));
    $app->bind(\App\Domain\Tenancy\Sequence::class, fn (App $a) => new \App\Domain\Tenancy\Sequence($a->make(Database::class)));
    $app->bind(\App\Domain\Cash\CashService::class, fn (App $a) => new \App\Domain\Cash\CashService($a->make(Database::class), $a->make(TenantDb::class), $a->make(\App\Domain\Tenancy\Sequence::class)));
    $app->bind(\App\Domain\Billing\BillingService::class, fn (App $a) => new \App\Domain\Billing\BillingService($a->make(Database::class), $a->make(TenantDb::class),
        $a->make(\App\Domain\Tenancy\Sequence::class), $a->make(\App\Domain\Cash\CashService::class)));
    $app->bind(\App\Domain\Members\MemberService::class, fn (App $a) => new \App\Domain\Members\MemberService($a->make(Database::class), $a->make(TenantDb::class), $a->make(\App\Domain\Tenancy\Sequence::class)));
    $app->bind(\App\Domain\Memberships\MembershipService::class, fn (App $a) => new \App\Domain\Memberships\MembershipService($a->make(Database::class), $a->make(TenantDb::class),
        $a->make(\App\Domain\Billing\BillingService::class), $a->make(\App\Domain\Members\MemberService::class), $a->make(PlanLimits::class)));
    $app->bind(\App\Domain\Access\AccessService::class, fn (App $a) => new \App\Domain\Access\AccessService($a->make(Database::class), $a->make(TenantDb::class),
        $a->make(\App\Domain\Memberships\MembershipService::class)));
    $app->bind(\App\Domain\Classes\ClassService::class, fn (App $a) => new \App\Domain\Classes\ClassService($a->make(Database::class), $a->make(TenantDb::class),
        $a->make(\App\Domain\Memberships\MembershipService::class)));
    $app->bind(\App\Domain\Access\KioskService::class, fn (App $a) => new \App\Domain\Access\KioskService($a->make(Database::class), $a->make(TenantDb::class),
        $a->make(Crypto::class), $a->make(\App\Domain\Access\AccessService::class)));
    $app->bind(\App\Domain\Access\ApiTokenService::class, fn (App $a) => new \App\Domain\Access\ApiTokenService($a->make(Database::class), $a->make(TenantDb::class)));
    $app->bind(\App\Domain\Inventory\InventoryService::class, fn (App $a) => new \App\Domain\Inventory\InventoryService($a->make(Database::class), $a->make(TenantDb::class),
        $a->make(\App\Domain\Tenancy\Sequence::class), $a->make(\App\Domain\Cash\CashService::class)));
    $app->bind(\App\Domain\Pos\PosService::class, fn (App $a) => new \App\Domain\Pos\PosService($a->make(Database::class), $a->make(TenantDb::class),
        $a->make(\App\Domain\Tenancy\Sequence::class), $a->make(\App\Domain\Cash\CashService::class), $a->make(\App\Domain\Inventory\InventoryService::class)));
    $app->bind(\App\Domain\Members\SignupService::class, fn (App $a) => new \App\Domain\Members\SignupService($a->make(Database::class), $a->make(TenantDb::class),
        $a->make(\App\Domain\Members\MemberService::class)));
    $app->bind(\App\Domain\Catalogs\CatalogImportService::class, fn (App $a) => new \App\Domain\Catalogs\CatalogImportService($a->make(TenantDb::class)));
    $app->bind(\App\Support\HttpClient::class, fn () => new \App\Support\HttpClient());
    $app->bind(\App\Domain\Integrations\IntegrationService::class, fn (App $a) => new \App\Domain\Integrations\IntegrationService($a->make(Database::class), $a->make(Crypto::class)));
    $app->bind(\App\Domain\Messaging\WhatsApp::class, fn (App $a) => new \App\Domain\Messaging\WhatsApp($a->make(\App\Support\HttpClient::class)));
    $app->bind(\App\Domain\Payments\MercadoPago::class, fn (App $a) => new \App\Domain\Payments\MercadoPago($a->make(\App\Support\HttpClient::class)));
    $app->bind(\App\Domain\Messaging\MessageService::class, fn (App $a) => new \App\Domain\Messaging\MessageService($a->make(Database::class),
        $a->make(\App\Domain\Integrations\IntegrationService::class), $a->make(\App\Domain\Messaging\WhatsApp::class)));
    $app->bind(\App\Domain\Notifications\PushService::class, fn (App $a) => new \App\Domain\Notifications\PushService($a->make(Database::class),
        $a->make(\App\Support\HttpClient::class), $a->basePath . '/storage/app/private/vapid.pem', rtrim((string) $a->config('app.url_base'), '/') ?: 'https://localhost'));
    $app->bind(\App\Domain\Messaging\InboxService::class, fn (App $a) => new \App\Domain\Messaging\InboxService($a->make(Database::class),
        $a->make(\App\Domain\Integrations\IntegrationService::class), $a->make(\App\Domain\Messaging\WhatsApp::class)));
    $app->bind(\App\Domain\Payments\OnlinePaymentService::class, fn (App $a) => new \App\Domain\Payments\OnlinePaymentService($a->make(Database::class),
        $a->make(\App\Domain\Integrations\IntegrationService::class), $a->make(\App\Domain\Payments\MercadoPago::class), $a->make(\App\Domain\Messaging\MessageService::class)));
    $app->bind(\App\Domain\Messaging\NoticeService::class, fn (App $a) => new \App\Domain\Messaging\NoticeService($a->make(Database::class), $a->make(TenantDb::class),
        $a->make(\App\Domain\Integrations\IntegrationService::class), $a->make(\App\Domain\Payments\OnlinePaymentService::class)));
    $app->bind(\App\Domain\Loyalty\LoyaltyService::class, fn (App $a) => new \App\Domain\Loyalty\LoyaltyService($a->make(Database::class)));
    $app->bind(\App\Domain\Recovery\RecoveryService::class, fn (App $a) => new \App\Domain\Recovery\RecoveryService($a->make(Database::class), $a->make(TenantDb::class)));
    $app->bind(\App\Domain\Reports\ReportService::class, fn (App $a) => new \App\Domain\Reports\ReportService($a->make(TenantDb::class)));
    $app->bind(Router::class, function () use ($base) {
        $router = new Router();
        (require $base . '/routes.php')($router);
        return $router;
    });
    return $app;
}
