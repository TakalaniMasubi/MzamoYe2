<?php

declare(strict_types=1);

/**
 * Application bootstrap.
 *
 * Responsibilities:
 *   1. Load Composer autoloader.
 *   2. Load environment variables from the project .env file (if present).
 *   3. Configure error/exception handling based on APP_DEBUG.
 *   4. Build and wire the DI container with the core shared services
 *      (Redis, PDO, CacheService, SessionService, Router).
 *
 * Returns the configured {@see App\Core\Container}.
 */

use App\Core\Container;
use App\Core\Router;
use App\Services\CacheService;
use App\Services\SessionService;

$root = dirname(__DIR__);

require $root . '/vendor/autoload.php';

// -----------------------------------------------------------------------------
// Environment loading + env() helper
// -----------------------------------------------------------------------------

if (!function_exists('env')) {
    /**
     * Read an environment variable with an optional default.
     */
    function env(string $key, ?string $default = null): ?string
    {
        $value = $_ENV[$key] ?? getenv($key);

        if ($value === false || $value === null) {
            return $default;
        }

        return (string) $value;
    }
}

(static function (string $root): void {
    $envFile = $root . '/.env';
    if (!is_readable($envFile)) {
        return;
    }

    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }

        [$key, $value] = array_pad(explode('=', $line, 2), 2, '');
        $key   = trim($key);
        $value = trim($value);

        // Strip surrounding quotes.
        if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'")) {
            $value = substr($value, 1, -1);
        }

        if ($key !== '' && !array_key_exists($key, $_ENV)) {
            $_ENV[$key] = $value;
            putenv("{$key}={$value}");
        }
    }
})($root);

// -----------------------------------------------------------------------------
// Error / exception handling
// -----------------------------------------------------------------------------

$debug = filter_var(env('APP_DEBUG', 'false'), FILTER_VALIDATE_BOOL);

error_reporting(E_ALL);
ini_set('display_errors', $debug ? '1' : '0');
ini_set('log_errors', '1');
ini_set('error_log', $root . '/storage/logs/php-error.log');

// -----------------------------------------------------------------------------
// Container wiring
// -----------------------------------------------------------------------------

$container = new Container();

$container->instance(Container::class, $container);

$container->singleton(Redis::class, static function (): Redis {
    $config = require dirname(__DIR__) . '/config/redis.php';

    $redis = new Redis();
    $redis->connect($config['host'], $config['port'], $config['timeout']);
    if (!empty($config['password'])) {
        $redis->auth($config['password']);
    }
    if ($config['database'] !== 0) {
        $redis->select($config['database']);
    }

    return $redis;
});

$container->singleton(PDO::class, static function (): PDO {
    $config = require dirname(__DIR__) . '/config/database.php';

    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        $config['host'],
        $config['port'],
        $config['database'],
        $config['charset']
    );

    return new PDO($dsn, $config['username'], $config['password'], $config['options']);
});

$container->singleton(CacheService::class, static function (Container $c): CacheService {
    return new CacheService($c->get(Redis::class));
});

$container->singleton(SessionService::class, static function (Container $c): SessionService {
    return new SessionService($c->get(Redis::class));
});

$container->singleton(Router::class, static function (): Router {
    $router = new Router();
    require dirname(__DIR__) . '/routes/web.php';
    require dirname(__DIR__) . '/routes/api.php';

    return $router;
});

return $container;
