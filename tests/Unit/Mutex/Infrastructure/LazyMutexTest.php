<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Unit\Mutex\Infrastructure;

use Emorfiq\Mutex\Domain\LockName;
use Emorfiq\Mutex\Domain\Mutex;
use Emorfiq\Mutex\Domain\MutexUnavailable;
use Emorfiq\Mutex\Infrastructure\LazyMutex;
use Emorfiq\Shared\Infrastructure\MySql\ConnectionFailed;
use Emorfiq\Tests\Support\Mutex\InMemoryMutex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LazyMutexTest extends TestCase
{
    private int $builds = 0;

    public function testBuildsBackendOnFirstUseOnly(): void
    {
        $mutex = new LazyMutex($this->counting(static fn(): Mutex => new InMemoryMutex()));
        self::assertSame(0, $this->builds);

        $lock = $mutex->tryAcquire(self::lockName());
        self::assertNotNull($lock);
        self::assertNull($mutex->acquire(self::lockName(), 0));

        self::assertSame(1, $this->builds);
    }

    /**
     * @param class-string<\RuntimeException> $failure
     * @param \Closure(Mutex): mixed $call
     */
    #[DataProvider('calls')]
    public function testBackendFailureBecomesMutexUnavailableWithoutCause(string $failure, \Closure $call): void
    {
        ini_set('zend.exception_ignore_args', '0');
        $mutex = new LazyMutex(static fn(): Mutex => self::connect($failure, 'sup3r-s3cret'));

        try {
            $call($mutex);
            self::fail('Expected MutexUnavailable.');
        } catch (MutexUnavailable $e) {
            self::assertNull($e->getPrevious());
            self::assertStringContainsString('Connection refused', $e->getMessage());
            self::assertStringNotContainsString('sup3r-s3cret', $e->getTraceAsString());
            self::assertStringNotContainsString('sup3r-s3cret', print_r($e->getTrace(), true));
        }
    }

    /**
     * @return iterable<string, array{class-string<\RuntimeException>, \Closure(Mutex): mixed}>
     */
    public static function calls(): iterable
    {
        $tryAcquire = static fn(Mutex $mutex): mixed => $mutex->tryAcquire(self::lockName());
        $acquire = static fn(Mutex $mutex): mixed => $mutex->acquire(self::lockName(), 100);

        yield 'redis, tryAcquire' => [\RedisException::class, $tryAcquire];
        yield 'redis, acquire' => [\RedisException::class, $acquire];
        yield 'mysql connection, tryAcquire' => [ConnectionFailed::class, $tryAcquire];
        yield 'mysql connection, acquire' => [ConnectionFailed::class, $acquire];
    }

    public function testMutexExceptionFromBackendIsRethrownAsIs(): void
    {
        $failure = new MutexUnavailable('MySQL lock backend is unavailable.');
        $mutex = new LazyMutex(static fn(): Mutex => throw $failure);

        try {
            $mutex->tryAcquire(self::lockName());
            self::fail('Expected MutexUnavailable.');
        } catch (MutexUnavailable $e) {
            self::assertSame($failure, $e);
        }
    }

    public function testUnrelatedRuntimeExceptionPropagatesUnchanged(): void
    {
        $failure = new \RuntimeException('bug in the backend builder');
        $mutex = new LazyMutex(static fn(): Mutex => throw $failure);

        try {
            $mutex->tryAcquire(self::lockName());
            self::fail('Expected RuntimeException.');
        } catch (\RuntimeException $e) {
            self::assertSame($failure, $e);
        }
    }

    public function testConfigurationErrorIsNotMapped(): void
    {
        $mutex = new LazyMutex(static fn(): Mutex => throw new \InvalidArgumentException('TTL must be between 1 millisecond and 1 day.'));

        $this->expectException(\InvalidArgumentException::class);

        $mutex->tryAcquire(self::lockName());
    }

    public function testRetriesBuildingOnNextCallAfterFailure(): void
    {
        $mutex = new LazyMutex($this->counting(function (): Mutex {
            if ($this->builds === 1) {
                throw new \RedisException('Connection refused');
            }

            return new InMemoryMutex();
        }));

        try {
            $mutex->tryAcquire(self::lockName());
            self::fail('Expected MutexUnavailable.');
        } catch (MutexUnavailable) {
        }

        self::assertNotNull($mutex->tryAcquire(self::lockName()));
        self::assertNull($mutex->tryAcquire(self::lockName()));
        self::assertSame(2, $this->builds);
    }

    /**
     * @param \Closure(): Mutex $build
     *
     * @return \Closure(): Mutex
     */
    private function counting(\Closure $build): \Closure
    {
        return function () use ($build): Mutex {
            ++$this->builds;

            return $build();
        };
    }

    /**
     * @param class-string<\RuntimeException> $failure
     */
    private static function connect(string $failure, string $password): never
    {
        throw new $failure(sprintf('Connection refused (password of %d characters)', strlen($password)));
    }

    private static function lockName(): LockName
    {
        return LockName::fromString('task.report');
    }
}
