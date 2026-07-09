<?php

declare(strict_types=1);

namespace App\Services;

use Redis;

/**
 * SessionService — bootstraps PHP's session layer to use {@see RedisSessionHandler}.
 *
 * Responsibilities:
 *  1. Register the RedisSessionHandler as the custom save handler via
 *     session_set_save_handler().
 *  2. Configure secure cookie parameters (HttpOnly, Secure, SameSite=Strict).
 *  3. Start the session via session_start() with the secure configuration.
 *  4. Expose regenerate() to rotate the session ID on authentication events
 *     (login) — session_regenerate_id(true) deletes the old session file/key,
 *     preventing session fixation attacks (Requirement 1.7).
 *
 * Usage (in bootstrap/app.php or public/index.php):
 *
 *   $redis          = new Redis();
 *   $redis->connect('127.0.0.1', 6379);
 *   $sessionService = new SessionService($redis);
 *   $sessionService->start();
 *
 * On login (in AuthController / AuthService):
 *
 *   $sessionService->regenerate();
 *
 * Requirements: 1.7, 1.11
 */
class SessionService
{
    private readonly RedisSessionHandler $handler;

    /** Whether session_start() has already been called. */
    private bool $started = false;

    public function __construct(Redis $redis)
    {
        $this->handler = new RedisSessionHandler($redis);
    }

    /**
     * Register the save handler, configure cookie params, and start the session.
     *
     * Safe to call multiple times — repeated calls after the first are no-ops.
     *
     * @param  bool  $secure  Set the Secure cookie flag (disable only in dev/test environments).
     * @return void
     */
    public function start(bool $secure = true): void
    {
        if ($this->started) {
            return;
        }

        // Register our custom handler BEFORE session_start().
        session_set_save_handler($this->handler, true);

        // Configure the session cookie.
        session_set_cookie_params([
            'lifetime' => 0,             // Expire on browser close; absolute TTL handled by Redis
            'path'     => '/',
            'domain'   => '',
            'secure'   => $secure,       // HTTPS-only in production
            'httponly' => true,          // Deny JavaScript access
            'samesite' => 'Strict',      // Prevent CSRF via cross-site requests
        ]);

        session_start();

        $this->started = true;
    }

    /**
     * Regenerate the session ID, deleting the old session from Redis.
     *
     * MUST be called immediately after a successful login to prevent session
     * fixation attacks (Requirement 1.7).
     *
     * @return void
     */
    public function regenerate(): void
    {
        session_regenerate_id(true);
    }

    /**
     * Destroy the current session and clear the session cookie.
     *
     * Call on logout to immediately invalidate the Redis entry.
     *
     * @return void
     */
    public function destroy(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_destroy();
        }

        $this->started = false;
    }

    /**
     * Return the underlying RedisSessionHandler (useful for testing / DI).
     */
    public function getHandler(): RedisSessionHandler
    {
        return $this->handler;
    }
}
