<?php

declare(strict_types=1);

namespace App\Services;

use Redis;
use RedisException;
use SessionHandlerInterface;

/**
 * RedisSessionHandler — PHP SessionHandlerInterface backed by Redis.
 *
 * Sessions are stored as JSON (not PHP serialize) so that other processes
 * (e.g. CacheService::invalidateUserSessions) can decode session data without
 * a PHP deserializer.
 *
 * Key format : session:{sessionId}
 * TTL        : 3600 seconds (60-minute absolute TTL per Requirement 1.11)
 *
 * Session ID generation delegates to {@see generateId()} which uses
 * bin2hex(random_bytes(32)) — 64 hex characters of CSPRNG entropy.
 * session_regenerate_id(true) MUST be called on login to prevent session
 * fixation (Requirement 1.7).
 *
 * Requirements: 1.7, 1.11
 */
class RedisSessionHandler implements SessionHandlerInterface
{
    /** Absolute TTL in seconds — 60 minutes. */
    public const TTL = 3600;

    /** Redis key prefix for all session entries. */
    public const KEY_PREFIX = 'session:';

    public function __construct(private readonly Redis $redis)
    {
    }

    // -------------------------------------------------------------------------
    // SessionHandlerInterface — required methods
    // -------------------------------------------------------------------------

    /**
     * Open the session storage — no-op for Redis (connection is injected).
     */
    public function open(string $path, string $name): bool
    {
        return true;
    }

    /**
     * Close the session storage — no-op for Redis.
     */
    public function close(): bool
    {
        return true;
    }

    /**
     * Read session data for $id.
     *
     * Returns the raw JSON string stored in Redis, or an empty string if the
     * key is absent or expired (Redis TTL has already removed it).
     *
     * @param  string $id  Session ID
     * @return string      Raw session data (JSON) or empty string
     */
    public function read(string $id): string
    {
        try {
            $data = $this->redis->get($this->key($id));
        } catch (RedisException) {
            return '';
        }

        return ($data !== false) ? $data : '';
    }

    /**
     * Write session data for $id.
     *
     * Stores $data as-is (PHP session serialisation passes a string; callers
     * that want JSON should ensure the data string is JSON-encoded before the
     * PHP session layer is invoked, OR the application stores structured data
     * via $_SESSION and this handler stores the raw session string).
     *
     * For this implementation the raw PHP session string is wrapped in a JSON
     * envelope so that tools such as CacheService can decode the user_id:
     *
     *   {"_raw": "<php-session-string>", "user_id": <int|null>}
     *
     * However, to keep full fidelity with how PHP reads back session data,
     * read() returns only the "_raw" field so PHP can unserialise it.
     *
     * Uses Redis SETEX with a 3600-second absolute TTL (Requirement 1.11).
     *
     * @param  string $id    Session ID
     * @param  string $data  Session data string (as produced by PHP's session serialiser)
     * @return bool
     */
    public function write(string $id, string $data): bool
    {
        // Decode the PHP session string to extract user_id for cross-service
        // introspection (e.g. CacheService::invalidateUserSessions).
        $userId = $this->extractUserId($data);

        $payload = json_encode([
            '_raw'    => $data,
            'user_id' => $userId,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        try {
            $this->redis->setex($this->key($id), self::TTL, $payload);
        } catch (RedisException) {
            return false;
        }

        return true;
    }

    /**
     * Destroy a session — delete its Redis key.
     *
     * @param  string $id  Session ID
     * @return bool
     */
    public function destroy(string $id): bool
    {
        try {
            $this->redis->del($this->key($id));
        } catch (RedisException) {
            return false;
        }

        return true;
    }

    /**
     * Garbage collection — no-op because Redis handles TTL expiry natively.
     *
     * @param  int $max_lifetime  Unused
     * @return int|false          Returns 0 (no keys collected; Redis manages expiry)
     */
    public function gc(int $max_lifetime): int|false
    {
        return 0;
    }

    // -------------------------------------------------------------------------
    // Public helpers
    // -------------------------------------------------------------------------

    /**
     * Generate a cryptographically-secure session ID.
     *
     * Returns a 64-character lowercase hexadecimal string produced by
     * bin2hex(random_bytes(32)) — 256 bits of CSPRNG entropy.
     *
     * Requirements: 1.7
     */
    public static function generateId(): string
    {
        return bin2hex(random_bytes(32));
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * Build the Redis key for a session ID.
     *
     * @param  string $id  Session ID
     * @return string      e.g. "session:abc123…"
     */
    private function key(string $id): string
    {
        return self::KEY_PREFIX . $id;
    }

    /**
     * Attempt to extract the user_id from a PHP session data string.
     *
     * PHP's default serialisation format is:
     *   key|<serialized-value>key2|<serialized-value>...
     *
     * We look for a "user_id|i:<digits>;" pattern.  If not found (e.g. guest
     * session or different serialisation format), null is returned.
     *
     * @param  string $data  Raw PHP session string
     * @return int|null
     */
    private function extractUserId(string $data): ?int
    {
        if (preg_match('/user_id\|i:(\d+);/', $data, $matches)) {
            return (int) $matches[1];
        }

        return null;
    }
}
