<?php

use Vinted\Core\Request;
use Vinted\Core\Response;
use Vinted\Core\Router;
use Vinted\Migrations\Migrator;
use Vinted\Routes\Main;

header_remove('X-Powered-By');
error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');

require __DIR__ . '/src/autoload.php';

handleCors();

try {
    Migrator::run();
} catch (\Throwable $e) {
    log_error(
        'Echec des migrations : ' . $e->getMessage(),
        [
            'line' => $e->getLine(),
            'trace' => $e->getTraceAsString()
        ]
    );
    Response::error(
        'Echec des migrations : ' . $e->getMessage(),
        (Int) $e->getCode() ?? 500,
        [
            'line' => $e->getLine(),
            'trace' => $e->getTraceAsString()
        ]
    );
}

$request = Request::capture();
$router = new Router(array_merge(Main::routes()));
$router->dispatch($request);
