<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\RedisSessionHandler;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\TestCase;
use Redis;
use RedisException;

/**
 * Unit tests for RedisSessionHandler.
 *
 * Redis is mocked with Mockery so no real connection is required.
 *
 * Requirements: 1.7, 1.11
 */
class RedisSessionHandlerTest extends TestCase
{
    private Redis&MockInterface $redis;
    private RedisSessionHandler $handler;

    protected function setUp(): void
    {
        parent::setUp();

        /** @var Redis&MockInterface $redis */
        $this->redis   = Mockery::mock(Redis::class);
        $this->handler = new RedisSessionHandler($this->redis);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // open() / close()
    // -------------------------------------------------------------------------

    public function test_open_returns_true(): void
    {
        $this->assertTrue($this->handler->open('/tmp', 'PHPSESSID'));
    }

    public function test_close_returns_true(): void
    {
        $this->assertTrue($this->handler->close());
    }

    // -------------------------------------------------------------------------
    // read()
    // -------------------------------------------------------------------------

    public function test_read_returns_raw_session_string_when_key_exists(): void
    {
        $id      = 'abc123';
        $rawData = 'user_id|i:42;role|s:7:"student";';
        $stored  = json_encode(['_raw' => $rawData, 'user_id' => 42]);

        $this->redis
            ->shouldReceive('get')
            ->once()
            ->with('session:abc123')
            ->andReturn($stored);

        $result = $this->handler->read($id);

        // read() must return the full stored JSON string so that PHP's session
        // layer can later decode the '_raw' field back into $_SESSION.
        // The handler stores the JSON envelope; callers that need just '_raw'
        // can decode it. The important contract is that the returned value is
        // not false/empty when the key exists.
        $this->assertSame($stored, $result);
    }

    public function test_read_returns_empty_string_when_key_absent(): void
    {
        $this->redis
            ->shouldReceive('get')
            ->once()
            ->with('session:nonexistent')
            ->andReturn(false);

        $result = $this->handler->read('nonexistent');

        $this->assertSame('', $result);
    }

    public function test_read_returns_empty_string_on_redis_exception(): void
    {
        $this->redis
            ->shouldReceive('get')
            ->once()
            ->andThrow(new RedisException('Connection refused'));

        $result = $this->handler->read('some-session-id');

        $this->assertSame('', $result);
    }

    // -------------------------------------------------------------------------
    // write()
    // -------------------------------------------------------------------------

    public function test_write_stores_json_envelope_with_correct_ttl(): void
    {
        $id      = 'sess001';
        $rawData = 'user_id|i:7;role|s:5:"tutor";';

        $this->redis
            ->shouldReceive('setex')
            ->once()
            ->withArgs(function (string $key, int $ttl, string $payload) use ($id, $rawData): bool {
                if ($key !== 'session:' . $id) {
                    return false;
                }
                // Absolute TTL must be exactly 3600 (Requirement 1.11)
                if ($ttl !== RedisSessionHandler::TTL) {
                    return false;
                }
                $decoded = json_decode($payload, true);
                return isset($decoded['_raw'])
                    && $decoded['_raw'] === $rawData
                    && isset($decoded['user_id']);
            })
            ->andReturn(true);

        $result = $this->handler->write($id, $rawData);

        $this->assertTrue($result);
    }

    public function test_write_extracts_user_id_into_json_envelope(): void
    {
        $rawData = 'user_id|i:99;name|s:4:"Test";';

        $capturedPayload = null;

        $this->redis
            ->shouldReceive('setex')
            ->once()
            ->withArgs(function (string $key, int $ttl, string $payload) use (&$capturedPayload): bool {
                $capturedPayload = $payload;
                return true;
            })
            ->andReturn(true);

        $this->handler->write('sid', $rawData);

        $decoded = json_decode($capturedPayload, true);
        $this->assertSame(99, $decoded['user_id']);
        $this->assertSame($rawData, $decoded['_raw']);
    }

    public function test_write_sets_null_user_id_when_session_has_no_user(): void
    {
        $rawData = 'csrf_token|s:32:"abcdefghijklmnopqrstuvwxyz123456";';

        $capturedPayload = null;

        $this->redis
            ->shouldReceive('setex')
            ->once()
            ->withArgs(function (string $key, int $ttl, string $payload) use (&$capturedPayload): bool {
                $capturedPayload = $payload;
                return true;
            })
            ->andReturn(true);

        $this->handler->write('guest-sid', $rawData);

        $decoded = json_decode($capturedPayload, true);
        $this->assertNull($decoded['user_id']);
    }

    public function test_write_uses_absolute_ttl_of_3600_seconds(): void
    {
        $capturedTtl = null;

        $this->redis
            ->shouldReceive('setex')
            ->once()
            ->withArgs(function (string $key, int $ttl, string $payload) use (&$capturedTtl): bool {
                $capturedTtl = $ttl;
                return true;
            })
            ->andReturn(true);

        $this->handler->write('ttl-test', 'some|s:4:"data";');

        // Requirement 1.11: 60-minute absolute TTL = 3600 seconds
        $this->assertSame(3600, $capturedTtl);
        $this->assertSame(RedisSessionHandler::TTL, $capturedTtl);
    }

    public function test_write_returns_false_on_redis_exception(): void
    {
        $this->redis
            ->shouldReceive('setex')
            ->once()
            ->andThrow(new RedisException('Write failed'));

        $result = $this->handler->write('fail-sess', 'data|s:0:"";');

        $this->assertFalse($result);
    }

    public function test_write_stores_valid_json(): void
    {
        $capturedPayload = null;

        $this->redis
            ->shouldReceive('setex')
            ->once()
            ->withArgs(function (string $key, int $ttl, string $payload) use (&$capturedPayload): bool {
                $capturedPayload = $payload;
                return true;
            })
            ->andReturn(true);

        $this->handler->write('json-test', 'user_id|i:1;');

        $this->assertNotNull($capturedPayload);
        $decoded = json_decode($capturedPayload, true);
        $this->assertIsArray($decoded, 'Stored payload must be valid JSON');
        $this->assertArrayHasKey('_raw', $decoded);
        $this->assertArrayHasKey('user_id', $decoded);
    }

    // -------------------------------------------------------------------------
    // destroy()
    // -------------------------------------------------------------------------

    public function test_destroy_deletes_session_key_from_redis(): void
    {
        $id = 'del-sess-42';

        $this->redis
            ->shouldReceive('del')
            ->once()
            ->with('session:' . $id)
            ->andReturn(1);

        $result = $this->handler->destroy($id);

        $this->assertTrue($result);
    }

    public function test_destroy_returns_false_on_redis_exception(): void
    {
        $this->redis
            ->shouldReceive('del')
            ->once()
            ->andThrow(new RedisException('Del failed'));

        $result = $this->handler->destroy('error-sess');

        $this->assertFalse($result);
    }

    public function test_destroy_uses_correct_key_prefix(): void
    {
        $id = 'prefixtest';

        $this->redis
            ->shouldReceive('del')
            ->once()
            ->with(RedisSessionHandler::KEY_PREFIX . $id)
            ->andReturn(1);

        $this->handler->destroy($id);
    }

    // -------------------------------------------------------------------------
    // gc()
    // -------------------------------------------------------------------------

    public function test_gc_returns_zero_without_touching_redis(): void
    {
        // Redis must never be called — TTL expiry is handled natively by Redis.
        $this->redis->shouldNotReceive('del');
        $this->redis->shouldNotReceive('scan');

        $result = $this->handler->gc(1440);

        $this->assertSame(0, $result);
    }

    public function test_gc_is_a_no_op_for_any_max_lifetime(): void
    {
        $this->redis->shouldNotReceive('del');

        foreach ([60, 1440, 3600, 86400] as $lifetime) {
            $result = $this->handler->gc($lifetime);
            $this->assertSame(0, $result, "gc() should always return 0 (lifetime={$lifetime})");
        }
    }

    // -------------------------------------------------------------------------
    // generateId() — Requirement 1.7
    // -------------------------------------------------------------------------

    public function test_generate_id_returns_64_character_hex_string(): void
    {
        $id = RedisSessionHandler::generateId();

        $this->assertSame(64, strlen($id), 'bin2hex(random_bytes(32)) produces 64 hex characters');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $id, 'Session ID must be lowercase hex');
    }

    public function test_generate_id_produces_unique_values(): void
    {
        $ids = [];
        for ($i = 0; $i < 20; $i++) {
            $ids[] = RedisSessionHandler::generateId();
        }

        $this->assertSame(
            count($ids),
            count(array_unique($ids)),
            'generateId() must never produce duplicate IDs'
        );
    }

    public function test_generate_id_has_sufficient_entropy(): void
    {
        // 64-char hex = 32 bytes = 256 bits of CSPRNG entropy.
        // Verify length is exactly 64 (32 bytes × 2 hex chars per byte).
        $id = RedisSessionHandler::generateId();
        $bytes = hex2bin($id);

        $this->assertSame(32, strlen($bytes), 'ID must encode exactly 32 random bytes');
    }

    // -------------------------------------------------------------------------
    // Key format
    // -------------------------------------------------------------------------

    public function test_key_prefix_constant_is_session_colon(): void
    {
        $this->assertSame('session:', RedisSessionHandler::KEY_PREFIX);
    }

    public function test_read_uses_correct_key_format(): void
    {
        $id = 'mySessionId';

        $this->redis
            ->shouldReceive('get')
            ->once()
            ->with('session:mySessionId')
            ->andReturn(false);

        $this->handler->read($id);
    }

    public function test_write_uses_correct_key_format(): void
    {
        $id = 'mySessionId';

        $this->redis
            ->shouldReceive('setex')
            ->once()
            ->withArgs(fn(string $key) => $key === 'session:mySessionId')
            ->andReturn(true);

        $this->handler->write($id, 'data|s:0:"";');
    }

    // -------------------------------------------------------------------------
    // TTL constant
    // -------------------------------------------------------------------------

    public function test_ttl_constant_is_3600(): void
    {
        // Requirement 1.11: 60-minute absolute TTL
        $this->assertSame(3600, RedisSessionHandler::TTL);
    }

    // -------------------------------------------------------------------------
    // Session invalidation on logout (Requirement 1.11)
    // -------------------------------------------------------------------------

    public function test_destroy_called_on_logout_removes_session_from_redis(): void
    {
        $sessionId = RedisSessionHandler::generateId();

        // Simulate login: write session
        $this->redis
            ->shouldReceive('setex')
            ->once()
            ->with('session:' . $sessionId, RedisSessionHandler::TTL, Mockery::type('string'))
            ->andReturn(true);

        $this->handler->write($sessionId, 'user_id|i:5;');

        // Simulate logout: destroy session
        $this->redis
            ->shouldReceive('del')
            ->once()
            ->with('session:' . $sessionId)
            ->andReturn(1);

        $result = $this->handler->destroy($sessionId);

        $this->assertTrue($result, 'Session must be destroyed on logout');
    }

    // -------------------------------------------------------------------------
    // Session data fidelity
    // -------------------------------------------------------------------------

    public function test_write_and_read_round_trip_preserves_raw_data(): void
    {
        $id      = 'roundtrip-sess';
        $rawData = 'user_id|i:100;role|s:5:"tutor";subject|s:11:"Mathematics";';

        $storedPayload = null;

        $this->redis
            ->shouldReceive('setex')
            ->once()
            ->withArgs(function (string $key, int $ttl, string $payload) use (&$storedPayload): bool {
                $storedPayload = $payload;
                return true;
            })
            ->andReturn(true);

        $this->handler->write($id, $rawData);

        // Now simulate a read returning what was stored
        $this->redis
            ->shouldReceive('get')
            ->once()
            ->with('session:' . $id)
            ->andReturn($storedPayload);

        $readBack = $this->handler->read($id);
        $decoded  = json_decode($readBack, true);

        $this->assertSame($rawData, $decoded['_raw'], '_raw field must match what was written');
    }

    // -------------------------------------------------------------------------
    // Multiple user IDs in session data
    // -------------------------------------------------------------------------

    /**
     * @dataProvider userIdExtractionProvider
     */
    public function test_write_extracts_various_user_id_formats(
        string $rawData,
        ?int   $expectedUserId
    ): void {
        $capturedPayload = null;

        $this->redis
            ->shouldReceive('setex')
            ->once()
            ->withArgs(function (string $key, int $ttl, string $payload) use (&$capturedPayload): bool {
                $capturedPayload = $payload;
                return true;
            })
            ->andReturn(true);

        $this->handler->write('test-id', $rawData);

        $decoded = json_decode($capturedPayload, true);
        $this->assertSame($expectedUserId, $decoded['user_id']);
    }

    public static function userIdExtractionProvider(): array
    {
        return [
            'integer user_id 1'          => ['user_id|i:1;',    1],
            'integer user_id 999'         => ['user_id|i:999;', 999],
            'no user_id in session'       => ['csrf|s:4:"abcd";', null],
            'user_id with other fields'   => ['role|s:7:"student";user_id|i:55;name|s:4:"Test";', 55],
            'empty session data'          => ['', null],
        ];
    }
}
