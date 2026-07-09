<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\CacheService;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Redis;

/**
 * Unit tests for CacheService.
 *
 * A mock Redis instance is used so tests run without an actual Redis connection.
 *
 * Requirements: 15.4
 */
class CacheServiceTest extends TestCase
{
    private Redis&MockObject $redis;
    private CacheService $cache;

    protected function setUp(): void
    {
        $this->redis = $this->createMock(Redis::class);
        $this->cache = new CacheService($this->redis);
    }

    // -------------------------------------------------------------------------
    // remember() — cache-aside pattern
    // -------------------------------------------------------------------------

    public function test_remember_returns_cached_value_without_calling_callback(): void
    {
        $value = ['id' => 1, 'name' => 'Mathematics'];

        $this->redis
            ->expects($this->once())
            ->method('get')
            ->with('cache:subject:1')
            ->willReturn(serialize($value));

        // setex should NOT be called — value is already in cache
        $this->redis->expects($this->never())->method('setex');

        $result = $this->cache->remember('cache:subject:1', 300, fn() => null);

        $this->assertSame($value, $result);
    }

    public function test_remember_calls_callback_on_cache_miss_and_stores_result(): void
    {
        $value = ['id' => 2, 'name' => 'Physical Sciences'];

        $this->redis
            ->expects($this->once())
            ->method('get')
            ->with('cache:subject:2')
            ->willReturn(false); // cache miss

        $this->redis
            ->expects($this->once())
            ->method('setex')
            ->with('cache:subject:2', 300, serialize($value));

        $result = $this->cache->remember('cache:subject:2', 300, fn() => $value);

        $this->assertSame($value, $result);
    }

    public function test_remember_stores_value_with_correct_ttl(): void
    {
        $this->redis->method('get')->willReturn(false);

        $capturedTtl = null;
        $this->redis
            ->expects($this->once())
            ->method('setex')
            ->willReturnCallback(function (string $key, int $ttl, string $serialized) use (&$capturedTtl) {
                $capturedTtl = $ttl;
                return true;
            });

        $this->cache->remember('rbac:permissions', 600, fn() => ['admin' => ['all']]);

        $this->assertSame(600, $capturedTtl);
    }

    public function test_remember_falls_through_to_callback_when_redis_throws(): void
    {
        $this->redis
            ->method('get')
            ->willThrowException(new \RedisException('Connection refused'));

        $called = false;
        $result = $this->cache->remember('cache:quiz:5', 300, function () use (&$called) {
            $called = true;
            return ['quiz_id' => 5];
        });

        $this->assertTrue($called, 'Callback should be invoked when Redis is unavailable');
        $this->assertSame(['quiz_id' => 5], $result);
    }

    public function test_remember_serializes_and_unserializes_correctly(): void
    {
        $original = ['nested' => ['data' => true, 'count' => 42], 'null_val' => null];

        // Simulate a stored serialised value being returned
        $this->redis
            ->method('get')
            ->willReturn(serialize($original));

        $result = $this->cache->remember('some:key', 300, fn() => null);

        $this->assertEquals($original, $result);
    }

    // -------------------------------------------------------------------------
    // forget() / has()
    // -------------------------------------------------------------------------

    public function test_forget_calls_del_with_correct_key(): void
    {
        $this->redis
            ->expects($this->once())
            ->method('del')
            ->with('cache:quiz:7');

        $this->cache->forget('cache:quiz:7');
    }

    public function test_has_returns_true_when_key_exists(): void
    {
        $this->redis->method('exists')->with('cache:subject:3')->willReturn(1);

        $this->assertTrue($this->cache->has('cache:subject:3'));
    }

    public function test_has_returns_false_when_key_absent(): void
    {
        $this->redis->method('exists')->with('cache:subject:99')->willReturn(0);

        $this->assertFalse($this->cache->has('cache:subject:99'));
    }

    // -------------------------------------------------------------------------
    // Named invalidation helpers
    // -------------------------------------------------------------------------

    public function test_invalidate_lessons_by_subject_uses_glob_pattern(): void
    {
        // forgetPattern() uses scan(); simulate empty result so cursor ends immediately
        $this->redis
            ->expects($this->once())
            ->method('scan')
            ->with($this->anything(), 'cache:lessons:subject:4:page:*', 100)
            ->willReturnCallback(function (&$cursor, $pattern, $count) {
                $cursor = 0; // signal scan is done
                return ['cache:lessons:subject:4:page:1', 'cache:lessons:subject:4:page:2'];
            });

        $this->redis
            ->expects($this->once())
            ->method('del')
            ->with('cache:lessons:subject:4:page:1', 'cache:lessons:subject:4:page:2');

        $count = $this->cache->invalidateLessonsBySubject(4);

        $this->assertSame(2, $count);
    }

    public function test_invalidate_quiz_deletes_correct_key(): void
    {
        $this->redis
            ->expects($this->once())
            ->method('del')
            ->with('cache:quiz:12');

        $this->cache->invalidateQuiz(12);
    }

    public function test_invalidate_subject_deletes_correct_key(): void
    {
        $this->redis
            ->expects($this->once())
            ->method('del')
            ->with('cache:subject:5');

        $this->cache->invalidateSubject(5);
    }

    public function test_invalidate_rbac_permissions_deletes_correct_key(): void
    {
        $this->redis
            ->expects($this->once())
            ->method('del')
            ->with('rbac:permissions');

        $this->cache->invalidateRbacPermissions();
    }

    public function test_invalidate_session_deletes_session_key(): void
    {
        $sessionId = 'abc123def456';

        $this->redis
            ->expects($this->once())
            ->method('del')
            ->with('sess:abc123def456');

        $this->cache->invalidateSession($sessionId);
    }

    public function test_invalidate_user_sessions_removes_sessions_matching_user_id(): void
    {
        $userId = 42;

        // Session for the correct user
        $correctSession = json_encode(['user_id' => 42, 'role' => 'student']);
        // Session for a different user — must NOT be deleted
        $otherSession   = json_encode(['user_id' => 99, 'role' => 'tutor']);

        $this->redis
            ->expects($this->once())
            ->method('scan')
            ->willReturnCallback(function (&$cursor, $pattern, $count) {
                $cursor = 0;
                return ['sess:aaa', 'sess:bbb'];
            });

        $this->redis
            ->method('get')
            ->willReturnMap([
                ['sess:aaa', $correctSession],
                ['sess:bbb', $otherSession],
            ]);

        $this->redis
            ->expects($this->once())
            ->method('del')
            ->with('sess:aaa');

        $deleted = $this->cache->invalidateUserSessions($userId);

        $this->assertSame(1, $deleted);
    }

    // -------------------------------------------------------------------------
    // Static key-builder helpers
    // -------------------------------------------------------------------------

    public function test_key_builders_produce_correct_patterns(): void
    {
        $this->assertSame('cache:subject:7',                   CacheService::keySubject(7));
        $this->assertSame('cache:lessons:subject:7:page:3',    CacheService::keyLessonPage(7, 3));
        $this->assertSame('cache:quiz:15',                     CacheService::keyQuiz(15));
        $this->assertSame('sess:my_session_id',                CacheService::keySession('my_session_id'));
        $this->assertSame('rbac:permissions',                  CacheService::keyRbacPermissions());
        $this->assertSame('xp:88',                             CacheService::keyXp(88));
        $this->assertSame('ai_session:10:2024-01-01',          CacheService::keyAiSession(10, '2024-01-01'));
        $this->assertSame('ai_daily:10:2024-01-01',            CacheService::keyAiDailyCount(10, '2024-01-01'));
        $this->assertSame('cache:leaderboard:national',        CacheService::keyLeaderboardNational());
        $this->assertSame('cache:leaderboard:school:3',        CacheService::keyLeaderboardSchool(3));
        $this->assertSame('cache:leaderboard:class:9',         CacheService::keyLeaderboardClass(9));
    }
}
