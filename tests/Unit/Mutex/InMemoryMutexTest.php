<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Unit\Mutex;

use Emorfiq\Mutex\Domain\LockLost;
use Emorfiq\Mutex\Domain\LockName;
use Emorfiq\Mutex\Domain\Mutex;
use Emorfiq\Tests\Contract\Mutex\MutexContractTestCase;
use Emorfiq\Tests\Support\Mutex\InMemoryLockStore;
use Emorfiq\Tests\Support\Mutex\InMemoryMutex;

final class InMemoryMutexTest extends MutexContractTestCase
{
    private InMemoryLockStore $store;

    protected function setUp(): void
    {
        $this->store = new InMemoryLockStore();
    }

    protected function createMutex(): Mutex
    {
        return new InMemoryMutex($this->store);
    }

    public function testExpireMakesRefreshThrowAndLetsAnotherOwnerAcquire(): void
    {
        $name = LockName::fromString('expiring');
        $mutex = new InMemoryMutex($this->store);
        $lock = $mutex->tryAcquire($name);
        self::assertNotNull($lock);

        $mutex->expire($name);

        self::assertFalse($lock->isHeld());
        self::assertNotNull($this->createMutex()->tryAcquire($name));
        $this->expectException(LockLost::class);
        $lock->refresh();
    }

    public function testRefreshCountCountsSuccessfulRefreshes(): void
    {
        $name = LockName::fromString('counted');
        $mutex = new InMemoryMutex($this->store);
        $lock = $mutex->tryAcquire($name);
        self::assertNotNull($lock);

        $lock->refresh();
        $lock->refresh();

        self::assertSame(2, $mutex->refreshCount($name));
    }

    public function testExpiredHandleCannotAffectNewHolder(): void
    {
        $name = LockName::fromString('expired-then-taken');
        $first = new InMemoryMutex($this->store);
        $stale = $first->tryAcquire($name);
        self::assertNotNull($stale);
        $first->expire($name);
        $current = $first->tryAcquire($name);
        self::assertNotNull($current);

        $stale->release();

        self::assertTrue($current->isHeld());
        try {
            $stale->refresh();
            self::fail('Refreshing an expired handle must throw LockLost.');
        } catch (LockLost) {
        }
        self::assertTrue($current->isHeld());
    }
}
