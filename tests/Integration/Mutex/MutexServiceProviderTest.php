<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Integration\Mutex;

use Emorfiq\Mutex\Domain\Lock;
use Emorfiq\Mutex\Domain\LockName;
use Emorfiq\Mutex\Domain\Mutex;
use Emorfiq\Mutex\Domain\MutexUnavailable;
use Emorfiq\Mutex\Infrastructure\LazyMutex;
use Emorfiq\Mutex\Infrastructure\MySql\MySqlMutex;
use Emorfiq\Tests\LaravelTestCase;
use Emorfiq\Tests\Support\MySqlConnections;
use Emorfiq\Tests\Support\RedisConnections;

final class MutexServiceProviderTest extends LaravelTestCase
{
    public function testResolvesLazyRedisMutex(): void
    {
        config()->set('scheduler.mutex', 'redis');

        $this->assertLocksInRedis('scheduler:mutex:');
    }

    public function testRedisLockKeysUseConfiguredPrefix(): void
    {
        config()->set('scheduler.mutex', 'redis');
        config()->set('scheduler.redis.prefix', 'other-app:locks:');

        $this->assertLocksInRedis('other-app:locks:');
    }

    public function testResolvesLazyMySqlMutex(): void
    {
        config()->set('scheduler.mutex', 'mysql');

        $name = $this->uniqueName();
        $lock = $this->acquire($name);

        try {
            $statement = MySqlConnections::create()->prepare('SELECT IS_USED_LOCK(?) IS NOT NULL');
            $statement->execute([sha1(config()->string('scheduler.mysql.database') . "\0" . $name->toString())]);
            self::assertSame(1, (int) $statement->fetchColumn());
        } finally {
            $lock->release();
        }
    }

    public function testMySqlLockConnectionUsesConfiguredWaitTimeout(): void
    {
        config()->set('scheduler.mutex', 'mysql');
        config()->set('scheduler.mysql.lock_wait_timeout_s', 42);
        $lock = $this->acquire($this->uniqueName());

        try {
            $statement = $this->mySqlLockConnection()->query('SELECT @@session.wait_timeout');
            self::assertInstanceOf(\PDOStatement::class, $statement);
            self::assertSame(42, (int) $statement->fetchColumn());
        } finally {
            $lock->release();
        }
    }

    public function testMySqlLockWaitTimeoutBelowTenSecondsIsRejectedOnResolve(): void
    {
        config()->set('scheduler.mutex', 'mysql');
        config()->set('scheduler.mysql.lock_wait_timeout_s', 9);
        config()->set('scheduler.supervisor.refresh_interval_ms', 1_000);

        $this->assertResolveFails('scheduler.mysql.lock_wait_timeout_s (9) must be at least 10 seconds.');
    }

    public function testMySqlLockWaitTimeoutOfTenSecondsIsAccepted(): void
    {
        config()->set('scheduler.mutex', 'mysql');
        config()->set('scheduler.mysql.lock_wait_timeout_s', 10);
        config()->set('scheduler.supervisor.refresh_interval_ms', 4_799);

        $this->acquire($this->uniqueName())->release();

        $statement = $this->mySqlLockConnection()->query('SELECT @@session.wait_timeout');
        self::assertInstanceOf(\PDOStatement::class, $statement);
        self::assertSame(10, (int) $statement->fetchColumn());
    }

    public function testEmptyRedisPrefixIsRejectedOnResolve(): void
    {
        config()->set('scheduler.mutex', 'redis');
        config()->set('scheduler.redis.prefix', '');

        $this->assertResolveFails('scheduler.redis.prefix must not be empty.');
    }

    public function testRedisTtlAboveOneDayIsRejectedOnResolve(): void
    {
        config()->set('scheduler.mutex', 'redis');
        config()->set('scheduler.redis.ttl_ms', 86_400_001);

        $this->assertResolveFails('scheduler.redis.ttl_ms (86400001) must be between 1 and 86400000 milliseconds.');
    }

    public function testRedisTtlBelowOneMillisecondIsRejectedOnResolve(): void
    {
        config()->set('scheduler.mutex', 'redis');
        config()->set('scheduler.redis.ttl_ms', 0);
        config()->set('scheduler.supervisor.refresh_interval_ms', 0);

        $this->assertResolveFails('scheduler.redis.ttl_ms (0) must be between 1 and 86400000 milliseconds.');
    }

    public function testMutexIsSingleton(): void
    {
        config()->set('scheduler.mutex', 'mysql');

        self::assertSame($this->resolve(), $this->resolve());
    }

    public function testUnknownBackendIsRejected(): void
    {
        config()->set('scheduler.mutex', 'memcached');

        $this->expectException(\InvalidArgumentException::class);

        $this->resolve();
    }

    public function testReadsBackendFromEnvironment(): void
    {
        $_SERVER['SCHEDULER_MUTEX'] = 'redis';

        try {
            $this->refreshApplication();

            $this->assertLocksInRedis('scheduler:mutex:');
        } finally {
            unset($_SERVER['SCHEDULER_MUTEX']);
        }
    }

    public function testRedisBackendAcceptsPasswordlessConfigAndDatabase(): void
    {
        config()->set('scheduler.mutex', 'redis');
        config()->set('scheduler.redis.password', null);
        config()->set('scheduler.redis.database', RedisConnections::TEST_DATABASE);

        $this->assertLocksInRedis('scheduler:mutex:');
    }

    public function testMySqlLockConnectionUsesConfiguredCa(): void
    {
        config()->set('scheduler.mutex', 'mysql');
        // The test server's certificate is self-signed, so any CA file turns TLS on as long as verification is off.
        config()->set('scheduler.mysql.ssl_ca', '/etc/ssl/certs/ca-certificates.crt');
        config()->set('scheduler.mysql.ssl_verify_server_cert', false);
        $lock = $this->acquire($this->uniqueName());

        try {
            $cipher = $this->mySqlLockConnection()->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
            self::assertInstanceOf(\PDOStatement::class, $cipher);
            $value = $cipher->fetchColumn(1);
            self::assertIsString($value);
            self::assertNotSame('', $value);
        } finally {
            $lock->release();
        }
    }

    public function testMySqlBackendRejectsAServerCertificateVerificationThatIsNotABoolean(): void
    {
        config()->set('scheduler.mutex', 'mysql');
        // What config/scheduler.php makes of a SCHEDULER_MYSQL_SSL_VERIFY that is not a boolean.
        config()->set('scheduler.mysql.ssl_verify_server_cert', null);

        try {
            $this->resolve();
            self::fail('Expected InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('scheduler.mysql.ssl_verify_server_cert', $e->getMessage());
        }
    }

    public function testRedisAclUserWithMinimalRightsAuthenticatesWithUsernameAndPassword(): void
    {
        $user = 'scheduler-test-' . bin2hex(random_bytes(4));
        $password = bin2hex(random_bytes(16));
        $admin = RedisConnections::create();
        // Only what the mutex sends: SELECT of the test database, SET NX PX, GET and EVAL of scripts calling GET, DEL
        // and PEXPIRE, on keys under the prefix.
        $admin->acl('SETUSER', $user, 'reset', 'on', '>' . $password, '~scheduler:mutex:*', '+select', '+set', '+get', '+eval', '+del', '+pexpire');

        try {
            config()->set('scheduler.mutex', 'redis');
            config()->set('scheduler.redis.username', $user);
            config()->set('scheduler.redis.password', $password);
            $name = $this->uniqueName();
            $lock = $this->acquire($name);

            try {
                self::assertTrue($lock->isHeld());
                $lock->refresh();
                self::assertSame(1, $admin->exists('scheduler:mutex:' . $name->toString()));
            } finally {
                $lock->release();
            }
            self::assertSame(0, $admin->exists('scheduler:mutex:' . $name->toString()));

            $this->app->forgetInstance(Mutex::class);
            config()->set('scheduler.redis.password', 'wrong');

            try {
                $this->resolve()->tryAcquire($this->uniqueName());
                self::fail('Expected MutexUnavailable.');
            } catch (MutexUnavailable) {
            }
        } finally {
            $admin->acl('DELUSER', $user);
        }
    }

    public function testUnreachableBackendFailsOnAcquireNotOnResolve(): void
    {
        config()->set('scheduler.mutex', 'redis');
        config()->set('scheduler.redis.port', 1);

        $mutex = $this->resolve();
        self::assertInstanceOf(LazyMutex::class, $mutex);

        $this->expectException(MutexUnavailable::class);

        $mutex->tryAcquire($this->uniqueName());
    }

    public function testRedisDatabaseThatCannotBeSelectedFailsOnAcquire(): void
    {
        config()->set('scheduler.mutex', 'redis');
        config()->set('scheduler.redis.database', 99);

        $this->expectException(MutexUnavailable::class);

        $this->resolve()->tryAcquire($this->uniqueName());
    }

    public function testDefaultIntervalsAreAcceptedByBothBackends(): void
    {
        self::assertSame(200, config()->integer('scheduler.supervisor.poll_interval_ms'));
        self::assertSame(10_000, config()->integer('scheduler.supervisor.refresh_interval_ms'));

        foreach (['redis', 'mysql'] as $backend) {
            $this->app->forgetInstance(Mutex::class);
            config()->set('scheduler.mutex', $backend);

            self::assertInstanceOf(LazyMutex::class, $this->resolve());
        }
    }

    public function testRedisMutexRejectsRenewalBudgetOfHalfTheTtl(): void
    {
        $this->configureTiming('redis', refreshIntervalMs: 14_800, ttlMs: 30_000, pollIntervalMs: 200);

        $this->assertRenewalBudgetRejected('scheduler.redis.ttl_ms');
    }

    public function testRedisMutexAcceptsRenewalBudgetOneMillisecondBelowHalfTheTtl(): void
    {
        $this->configureTiming('redis', refreshIntervalMs: 14_799, ttlMs: 30_000, pollIntervalMs: 200);

        self::assertInstanceOf(LazyMutex::class, $this->resolve());
    }

    public function testRedisMutexRejectsPollIntervalThatOutlastsTheTtl(): void
    {
        $this->configureTiming('redis', refreshIntervalMs: 1_000, ttlMs: 30_000, pollIntervalMs: 40_000);

        $this->assertRenewalBudgetRejected('scheduler.redis.ttl_ms');
    }

    public function testMySqlMutexIgnoresRedisTtl(): void
    {
        $this->configureTiming('mysql', refreshIntervalMs: 60_000, ttlMs: 30_000, lockWaitTimeoutS: 600);

        self::assertInstanceOf(LazyMutex::class, $this->resolve());
    }

    public function testMySqlMutexRejectsRenewalBudgetOfHalfTheLockWaitTimeout(): void
    {
        $this->configureTiming('mysql', refreshIntervalMs: 29_800, ttlMs: 30_000, lockWaitTimeoutS: 60, pollIntervalMs: 200);

        $this->assertRenewalBudgetRejected('scheduler.mysql.lock_wait_timeout_s');
    }

    public function testMySqlMutexAcceptsRenewalBudgetOneMillisecondBelowHalfTheLockWaitTimeout(): void
    {
        $this->configureTiming('mysql', refreshIntervalMs: 29_799, ttlMs: 30_000, lockWaitTimeoutS: 60, pollIntervalMs: 200);

        self::assertInstanceOf(LazyMutex::class, $this->resolve());
    }

    public function testMySqlMutexRejectsPollIntervalThatOutlastsTheLockWaitTimeout(): void
    {
        $this->configureTiming('mysql', refreshIntervalMs: 1_000, ttlMs: 30_000, lockWaitTimeoutS: 60, pollIntervalMs: 90_000);

        $this->assertRenewalBudgetRejected('scheduler.mysql.lock_wait_timeout_s');
    }

    public function testRedisMutexIgnoresMySqlLockWaitTimeout(): void
    {
        $this->configureTiming('redis', refreshIntervalMs: 10_000, ttlMs: 30_000, lockWaitTimeoutS: 1);

        self::assertInstanceOf(LazyMutex::class, $this->resolve());
    }

    private function configureTiming(string $mutex, int $refreshIntervalMs, int $ttlMs, int $lockWaitTimeoutS = 60, int $pollIntervalMs = 200): void
    {
        config()->set('scheduler.mutex', $mutex);
        config()->set('scheduler.supervisor.refresh_interval_ms', $refreshIntervalMs);
        config()->set('scheduler.supervisor.poll_interval_ms', $pollIntervalMs);
        config()->set('scheduler.redis.ttl_ms', $ttlMs);
        config()->set('scheduler.mysql.lock_wait_timeout_s', $lockWaitTimeoutS);
    }

    private function assertRenewalBudgetRejected(string $limit): void
    {
        try {
            $this->resolve();
            self::fail('Expected InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('scheduler.supervisor.refresh_interval_ms', $e->getMessage());
            self::assertStringContainsString('scheduler.supervisor.poll_interval_ms', $e->getMessage());
            self::assertStringContainsString($limit, $e->getMessage());
        }
    }

    private function assertResolveFails(string $message): void
    {
        try {
            $this->resolve();
            self::fail('Expected InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
            self::assertSame($message, $e->getMessage());
        }
    }

    private function assertLocksInRedis(string $prefix): void
    {
        $name = $this->uniqueName();
        $lock = $this->acquire($name);

        try {
            self::assertSame(1, RedisConnections::create()->exists($prefix . $name->toString()));
        } finally {
            $lock->release();
        }
    }

    private function mySqlLockConnection(): \PDO
    {
        $backend = new \ReflectionProperty(LazyMutex::class, 'backend')->getValue($this->resolve());
        self::assertInstanceOf(MySqlMutex::class, $backend);
        $connection = new \ReflectionProperty(MySqlMutex::class, 'connection')->getValue($backend);
        self::assertInstanceOf(\PDO::class, $connection);

        return $connection;
    }

    private function acquire(LockName $name): Lock
    {
        $mutex = $this->resolve();
        self::assertInstanceOf(LazyMutex::class, $mutex);
        $lock = $mutex->tryAcquire($name);
        self::assertNotNull($lock);

        return $lock;
    }

    private function resolve(): Mutex
    {
        return $this->app->make(Mutex::class);
    }

    private function uniqueName(): LockName
    {
        return LockName::fromString('provider-test.' . bin2hex(random_bytes(4)));
    }
}
