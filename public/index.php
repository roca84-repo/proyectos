<?php
declare(strict_types=1);

use App\Core\Request;

// Servidor de desarrollo de PHP (php -S): los archivos estáticos se sirven directo.
if (PHP_SAPI === 'cli-server' && is_file(__DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH))) {
    return false;
}

$base = dirname(__DIR__);
require $base . '/src/bootstrap.php';

$app = gym_bootstrap($base);
$app->handle(Request::fromGlobals())->send();
