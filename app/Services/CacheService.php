<?php

declare(strict_types=1);

namespace App\Services;

use Redis;
use RedisException;
use RuntimeException;

/**
 * CacheService — Redis-backed cache-aside wrapper.
 *
 * All values are stored with PHP serialize/unserialize so that any PHP type
 * (arrays, objects, scalars) round-trips correctly through Redis.
 *
 * Key taxonomy (see design §Caching Strategy):
 *   cache:subject:{id}                  → subject detail            (TTL 300s)
 *   cache:lessons:subject:{id}:page:{n} → paginated lesson list     (TTL 300s)
 *   cache:quiz:{id}                     → quiz + questions          (TTL 300s)
 *   rbac:permissions                    → role→permission map       (TTL 600s)
 *   sess:{sessionId}                    → PHP session data          (TTL 3600s)
 *
 * Requirements: 15.4
 */
class CacheService
{
    public function __construct(private readonly Redis $redis)
    {
    }

    // -------------------------------------------------------------------------
    // Core cache-aside primitive
    // -------------------------------------------------------------------------

    /**
     * Return a cached value, or compute it, store it, and return it.
     *
     * @template T
     * @param  string   $key      Redis key
     * @param  int      $ttl      Time-to-live in seconds (passed to SETEX)
     * @param  callable $callback Loader — called on cache miss; must return T
     * @return T
     *
     * @throws RuntimeException when the Redis connection fails unexpectedly
     */
    public function remember(string $key, int $ttl, callable $callback): mixed
    {
        try {
            $cached = $this->redis->get($key);
        } catch (RedisException $e) {
            // On Redis read failure fall through to the live loader so the
            // request still succeeds; the value is not stored back.
            return $callback();
        }

        if ($cached !== false) {
            return unserialize($cached);
        }

        $value = $callback();

        try {
            $this->redis->setex($key, $ttl, serialize($value));
        } catch (RedisException) {
            // Best-effort write — ignore transient Redis errors on set.
        }

        return $value;
    }

    /**
     * Retrieve a raw (already-serialised) value and unserialize it.
     * Returns null when the key is absent.
     */
    public function get(string $key): mixed
    {
        try {
            $raw = $this->redis->get($key);
        } catch (RedisException) {
            return null;
        }

        return $raw !== false ? unserialize($raw) : null;
    }

    /**
     * Store a value under $key for $ttl seconds.
     */
    public function set(string $key, mixed $value, int $ttl): void
    {
        try {
            $this->redis->setex($key, $ttl, serialize($value));
        } catch (RedisException) {
            // Best-effort — silently swallow transient errors.
        }
    }

    /**
     * Delete a single key.
     */
    public function forget(string $key): void
    {
        try {
            $this->redis->del($key);
        } catch (RedisException) {
            // Best-effort.
        }
    }

    /**
     * Delete all keys matching a glob pattern using Redis SCAN (cursor-based,
     * non-blocking — safe on production instances).
     *
     * @return int Number of keys deleted
     */
    public function forgetPattern(string $pattern): int
    {
        $deleted = 0;
        $cursor  = null;

        try {
            do {
                $keys   = $this->redis->scan($cursor, $pattern, 100);
                $cursor = $cursor; // updated by reference inside scan()

                if (!empty($keys)) {
                    $this->redis->del(...$keys);
                    $deleted += count($keys);
                }
            } while ($cursor !== 0 && $cursor !== false);
        } catch (RedisException) {
            // Best-effort — partial invalidation is preferable to a 500 error.
        }

        return $deleted;
    }

    /**
     * Check whether a key is present (without deserializing).
     */
    public function has(string $key): bool
    {
        try {
            return (bool) $this->redis->exists($key);
        } catch (RedisException) {
            return false;
        }
    }

    // -------------------------------------------------------------------------
    // Named invalidation helpers (one per design §Cache Invalidation Rules row)
    // -------------------------------------------------------------------------

    /**
     * Invalidation rule 1 — Lesson published or updated.
     *
     * Deletes all paginated lesson-list pages for the subject:
     *   cache:lessons:subject:{subjectId}:page:*
     *
     * @param  int $subjectId  The subject the lesson belongs to
     * @return int             Number of keys removed
     */
    public function invalidateLessonsBySubject(int $subjectId): int
    {
        return $this->forgetPattern(
            sprintf('cache:lessons:subject:%d:page:*', $subjectId)
        );
    }

    /**
     * Invalidation rule 2 — Quiz metadata updated.
     *
     * Deletes the cached quiz+questions blob:
     *   cache:quiz:{quizId}
     */
    public function invalidateQuiz(int $quizId): void
    {
        $this->forget(sprintf('cache:quiz:%d', $quizId));
    }

    /**
     * Invalidation rule 3 — Subject added or modified.
     *
     * Deletes the cached subject detail:
     *   cache:subject:{subjectId}
     */
    public function invalidateSubject(int $subjectId): void
    {
        $this->forget(sprintf('cache:subject:%d', $subjectId));
    }

    /**
     * Invalidation rule 4 — Role-permission mapping changed.
     *
     * Deletes the global RBAC permissions cache (it will be rebuilt by
     * RBACService on the next request):
     *   rbac:permissions
     */
    public function invalidateRbacPermissions(): void
    {
        $this->forget('rbac:permissions');
    }

    /**
     * Invalidation rule 5 — User session invalidated (logout, role change, etc.).
     *
     * Deletes the session key directly:
     *   sess:{sessionId}
     */
    public function invalidateSession(string $sessionId): void
    {
        $this->forget(sprintf('sess:%s', $sessionId));
    }

    /**
     * Invalidate ALL sessions for a given user by scanning sess:* keys and
     * deleting any whose stored user_id matches.
     *
     * Used by the Super_Admin role-change flow (Requirement 2.6): all sessions
     * for the affected user must be invalidated within 60 seconds.
     *
     * @param  int $userId
     * @return int Number of sessions deleted
     */
    public function invalidateUserSessions(int $userId): int
    {
        $deleted = 0;
        $cursor  = null;

        try {
            do {
                $keys   = $this->redis->scan($cursor, 'sess:*', 100);
                $cursor = $cursor;

                if (empty($keys)) {
                    continue;
                }

                foreach ($keys as $key) {
                    $raw = $this->redis->get($key);
                    if ($raw === false) {
                        continue;
                    }

                    // Sessions are stored as JSON by RedisSessionHandler.
                    $data = json_decode($raw, true);
                    if (isset($data['user_id']) && (int) $data['user_id'] === $userId) {
                        $this->redis->del($key);
                        $deleted++;
                    }
                }
            } while ($cursor !== 0 && $cursor !== false);
        } catch (RedisException) {
            // Best-effort.
        }

        return $deleted;
    }

    // -------------------------------------------------------------------------
    // Convenience key builders (keeps key strings DRY across the application)
    // -------------------------------------------------------------------------

    public static function keySubject(int $subjectId): string
    {
        return sprintf('cache:subject:%d', $subjectId);
    }

    public static function keyLessonPage(int $subjectId, int $page): string
    {
        return sprintf('cache:lessons:subject:%d:page:%d', $subjectId, $page);
    }

    public static function keyQuiz(int $quizId): string
    {
        return sprintf('cache:quiz:%d', $quizId);
    }

    public static function keySession(string $sessionId): string
    {
        return sprintf('sess:%s', $sessionId);
    }

    public static function keyRbacPermissions(): string
    {
        return 'rbac:permissions';
    }

    public static function keyXp(int $studentId): string
    {
        return sprintf('xp:%d', $studentId);
    }

    public static function keyAiSession(int $userId, string $date): string
    {
        return sprintf('ai_session:%d:%s', $userId, $date);
    }

    public static function keyAiDailyCount(int $studentId, string $date): string
    {
        return sprintf('ai_daily:%d:%s', $studentId, $date);
    }

    public static function keyLeaderboardNational(): string
    {
        return 'cache:leaderboard:national';
    }

    public static function keyLeaderboardSchool(int $schoolId): string
    {
        return sprintf('cache:leaderboard:school:%d', $schoolId);
    }

    public static function keyLeaderboardClass(int $classId): string
    {
        return sprintf('cache:leaderboard:class:%d', $classId);
    }
}
