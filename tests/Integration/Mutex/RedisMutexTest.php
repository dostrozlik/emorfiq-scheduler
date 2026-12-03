<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Integration\Mutex;

use Emorfiq\Mutex\Domain\LockLost;
use Emorfiq\Mutex\Domain\LockName;
use Emorfiq\Mutex\Domain\Mutex;
use Emorfiq\Mutex\Domain\MutexUnavailable;
use Emorfiq\Mutex\Infrastructure\Redis\RedisLock;
use Emorfiq\Mutex\Infrastructure\Redis\RedisMutex;
use Emorfiq\Tests\Contract\Mutex\MutexContractTestCase;
use Emorfiq\Tests\Support\RedisConnections;
use PHPUnit\Framework\Attributes\DataProvider;

final class RedisMutexTest extends MutexContractTestCase
{
    protected function setUp(): void
    {
        RedisConnections::create()->flushDB();
        parent::setUp();
    }

    protected function createMutex(): Mutex
    {
        return new RedisMutex(RedisConnections::create());
    }

    public function testRejectsNonPositiveTtl(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new RedisMutex(RedisConnections::create(), ttlMs: 0);
    }

    public function testLeaseExpiresWhenNotRefreshed(): void
    {
        $name = $this->uniqueName();
        $lock = $this->mutexWithTtl(200)->tryAcquire($name);
        self::assertNotNull($lock);

        $other = ($this->createMutex())->acquire($name, 3_000);

        self::assertNotNull($other);
        self::assertFalse($lock->isHeld());
        $other->release();
    }

    public function testRefreshExtendsLease(): void
    {
        $name = $this->uniqueName();
        $lock = $this->mutexWithTtl(1_000)->tryAcquire($name);
        self::assertNotNull($lock);
        $other = $this->createMutex();

        // 5 x 300 ms outlasts the TTL by half, while each refresh still has 700 ms of slack.
        for ($i = 0; $i < 5; ++$i) {
            usleep(300_000);
            $lock->refresh();
            self::assertNull($other->tryAcquire($name));
        }

        self::assertTrue($lock->isHeld());
        $lock->release();
    }

    public function testExpiredOwnerCannotReleaseNewOwnersLock(): void
    {
        $name = $this->uniqueName();
        $expired = $this->mutexWithTtl(200)->tryAcquire($name);
        self::assertNotNull($expired);
        $current = ($this->createMutex())->acquire($name, 3_000);
        self::assertNotNull($current);

        $expired->release();

        self::assertTrue($current->isHeld());
        $current->release();
    }

    public function testExpiredOwnerRefreshThrowsLockLostAndDoesNotExtendNewOwner(): void
    {
        $name = $this->uniqueName();
        $expired = $this->mutexWithTtl(200)->tryAcquire($name);
        self::assertNotNull($expired);
        $redis = RedisConnections::create();
        $current = (new RedisMutex($redis, ttlMs: 5_000))->acquire($name, 3_000);
        self::assertNotNull($current);

        try {
            $expired->refresh();
            self::fail('Refreshing an expired handle must throw LockLost.');
        } catch (LockLost) {
        }

        $ttl = $redis->pttl('mutex:' . $name->toString());
        self::assertIsInt($ttl);
        self::assertGreaterThan(1_000, $ttl);
        self::assertTrue($current->isHeld());
        $current->release();
    }

    public function testTokensAreUniquePerAcquisition(): void
    {
        $name = $this->uniqueName();
        $redis = RedisConnections::create();
        $mutex = new RedisMutex($redis);

        $first = $mutex->tryAcquire($name);
        self::assertNotNull($first);
        $firstToken = $redis->get('mutex:' . $name->toString());
        $first->release();
        $second = $mutex->tryAcquire($name);
        self::assertNotNull($second);
        $secondToken = $redis->get('mutex:' . $name->toString());

        self::assertIsString($firstToken);
        self::assertIsString($secondToken);
        self::assertNotSame($firstToken, $secondToken);
        $second->release();
    }

    public function testUnreachableRedisRaisesMutexUnavailable(): void
    {
        $mutex = new RedisMutex(new \Redis());

        $this->expectException(MutexUnavailable::class);

        $mutex->tryAcquire($this->uniqueName());
    }

    #[DataProvider('lockOperations')]
    public function testUnreachableRedisRaisesMutexUnavailableForLockOperations(\Closure $operation): void
    {
        $name = $this->uniqueName();
        $lock = new RedisLock(new \Redis(), $name, 'mutex:' . $name->toString(), 'token', 1_000);

        $this->expectException(MutexUnavailable::class);

        $operation($lock);
    }

    /**
     * @return iterable<string, array{\Closure}>
     */
    public static function lockOperations(): iterable
    {
        yield 'isHeld' => [
            static fn(RedisLock $lock): bool => $lock->isHeld(),
        ];
        yield 'refresh' => [
            static fn(RedisLock $lock) => $lock->refresh(),
        ];
        yield 'release' => [
            static fn(RedisLock $lock) => $lock->release(),
        ];
    }

    public function testRejectsTtlAboveOneDay(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new RedisMutex(RedisConnections::create(), ttlMs: 86_400_001);
    }

    public function testRejectsClientWithSerializer(): void
    {
        $redis = RedisConnections::create();
        $redis->setOption(\Redis::OPT_SERIALIZER, \Redis::SERIALIZER_PHP);

        $this->expectException(\InvalidArgumentException::class);

        new RedisMutex($redis);
    }

    #[DataProvider('lockOperations')]
    public function testBackendErrorRaisesMutexUnavailable(\Closure $operation): void
    {
        $name = $this->uniqueName();
        $redis = RedisConnections::create();
        $redis->rPush('mutex:' . $name->toString(), 'not-a-string');
        $lock = new RedisLock($redis, $name, 'mutex:' . $name->toString(), 'token', 1_000);

        $this->expectException(MutexUnavailable::class);

        $operation($lock);
    }

    private function mutexWithTtl(int $ttlMs): RedisMutex
    {
        return new RedisMutex(RedisConnections::create(), ttlMs: $ttlMs);
    }

    private function uniqueName(): LockName
    {
        return LockName::fromString('redis.' . bin2hex(random_bytes(8)));
    }
}
