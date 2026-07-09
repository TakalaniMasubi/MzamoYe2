<?php

declare(strict_types=1);

namespace App\Controllers\Api\V1;

use App\Services\CacheService;
use PDO;
use Redis;
use Throwable;

/**
 * HealthController — GET /api/v1/health
 *
 * Returns HTTP 200 with database connectivity, cache connectivity, and the
 * application version so load balancers and monitoring can probe the service.
 *
 * Requirements: 15.8
 */
class HealthController
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly Redis $redis,
    ) {
    }

    /**
     * @param  array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function check(array $request): array
    {
        $config  = require dirname(__DIR__, 4) . '/config/app.php';
        $version = $config['version'] ?? 'unknown';

        $database = $this->pingDatabase();
        $cache    = $this->pingCache();

        $ok = $database && $cache;

        if (!$ok && !headers_sent()) {
            http_response_code(503);
        }

        return [
            'success' => $ok,
            'data'    => [
                'status'   => $ok ? 'ok' : 'degraded',
                'database' => $database ? 'up' : 'down',
                'cache'    => $cache ? 'up' : 'down',
                'version'  => $version,
                'time'     => gmdate('c'),
            ],
        ];
    }

    private function pingDatabase(): bool
    {
        try {
            $this->pdo->query('SELECT 1');
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function pingCache(): bool
    {
        try {
            return $this->redis->ping() !== false;
        } catch (Throwable) {
            return false;
        }
    }
}
