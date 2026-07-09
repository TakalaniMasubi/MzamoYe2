<?php

declare(strict_types=1);

/**
 * Front controller — the single entry point for all HTTP requests.
 *
 * Nginx routes every non-static request here (see docker/nginx/default.conf).
 * The bootstrap wires the DI container; the Router resolves the request to a
 * controller/action and runs it through the middleware pipeline.
 */

use App\Core\Container;
use App\Core\Router;

/** @var Container $container */
$container = require dirname(__DIR__) . '/bootstrap/app.php';

$router = $container->get(Router::class);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uri    = $_SERVER['REQUEST_URI'] ?? '/';

try {
    $response = $router->run($method, $uri, static fn(string $class): object => $container->make($class));

    // Controllers may return an array (JSON) or a string (already-rendered HTML).
    if (is_array($response)) {
        if (!headers_sent()) {
            header('Content-Type: application/json');
        }
        echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } elseif ($response !== null) {
        echo $response;
    }
} catch (\RuntimeException $e) {
    $status = $e->getCode();
    if ($status !== 404 && $status !== 405) {
        $status = 500;
    }

    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage(),
        'errors'  => [],
    ], JSON_UNESCAPED_UNICODE);
} catch (\Throwable $e) {
    error_log((string) $e);

    http_response_code(500);
    header('Content-Type: application/json');

    $debug = filter_var(env('APP_DEBUG', 'false'), FILTER_VALIDATE_BOOL);
    echo json_encode([
        'success' => false,
        'message' => $debug ? $e->getMessage() : 'Internal Server Error',
        'errors'  => [],
    ], JSON_UNESCAPED_UNICODE);
}
