<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Contract\Mutex;

use Emorfiq\Mutex\Domain\Lock;
use Emorfiq\Mutex\Domain\LockLost;
use Emorfiq\Mutex\Domain\LockName;
use Emorfiq\Mutex\Domain\Mutex;
use PHPUnit\Framework\TestCase;

abstract class MutexContractTestCase extends TestCase
{
    /**
     * @var list<Lock>
     */
    private array $acquired = [];

    /**
     * Subclasses overriding tearDown() must call parent::tearDown().
     */
    protected function tearDown(): void
    {
        foreach (array_reverse($this->acquired) as $lock) {
            $lock->release();
        }
        $this->acquired = [];
    }

    /**
     * Every call must return an owner that competes with the others for the same locks.
     */
    abstract protected function createMutex(): Mutex;

    final public function testTryAcquireReturnsLockForFreeName(): void
    {
        $name = $this->uniqueName();

        $lock = $this->track($this->createMutex()->tryAcquire($name));

        self::assertNotNull($lock);
        self::assertTrue($lock->name()->equals($name));
        self::assertTrue($lock->isHeld());
        $lock->release();
    }

    final public function testTryAcquireReturnsNullWhenHeldByAnotherOwner(): void
    {
        $name = $this->uniqueName();
        $first = $this->track($this->createMutex()->tryAcquire($name));

        self::assertNull($this->track($this->createMutex()->tryAcquire($name)));
        $first?->release();
    }

    final public function testReleaseLetsAnotherOwnerAcquire(): void
    {
        $name = $this->uniqueName();
        $first = $this->track($this->createMutex()->tryAcquire($name));
        self::assertNotNull($first);

        $first->release();

        $second = $this->track($this->createMutex()->tryAcquire($name));
        self::assertNotNull($second);
        $second->release();
    }

    final public function testReleaseIsIdempotent(): void
    {
        $lock = $this->track($this->createMutex()->tryAcquire($this->uniqueName()));
        self::assertNotNull($lock);

        $lock->release();
        $lock->release();

        self::assertFalse($lock->isHeld());
    }

    final public function testRefreshKeepsLockHeld(): void
    {
        $lock = $this->track($this->createMutex()->tryAcquire($this->uniqueName()));
        self::assertNotNull($lock);

        $lock->refresh();

        self::assertTrue($lock->isHeld());
        $lock->release();
    }

    final public function testRefreshAfterReleaseThrowsLockLost(): void
    {
        $lock = $this->track($this->createMutex()->tryAcquire($this->uniqueName()));
        self::assertNotNull($lock);
        $lock->release();

        $this->expectException(LockLost::class);

        $lock->refresh();
    }

    final public function testAcquireWaitsUntilTimeoutAndReturnsNull(): void
    {
        $name = $this->uniqueName();
        $holder = $this->track($this->createMutex()->tryAcquire($name));
        $waiter = $this->createMutex();

        $start = hrtime(true);
        $result = $this->track($waiter->acquire($name, 100));
        $elapsedMs = (hrtime(true) - $start) / 1_000_000;

        self::assertNull($result);
        self::assertGreaterThanOrEqual(100, $elapsedMs);
        $holder?->release();
    }

    final public function testAcquireWithZeroTimeoutBehavesLikeTryAcquire(): void
    {
        $name = $this->uniqueName();
        $mutex = $this->createMutex();

        $first = $this->track($mutex->acquire($name, 0));
        self::assertNotNull($first);
        self::assertNull($this->track($this->createMutex()->acquire($name, 0)));
        $first->release();
    }

    final public function testAcquireRejectsNegativeTimeout(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->track($this->createMutex()->acquire($this->uniqueName(), -1));
    }

    final public function testDifferentNamesDoNotBlockEachOther(): void
    {
        $first = $this->track($this->createMutex()->tryAcquire($this->uniqueName()));
        $second = $this->track($this->createMutex()->tryAcquire($this->uniqueName()));

        self::assertNotNull($first);
        self::assertNotNull($second);
        $first->release();
        $second->release();
    }

    final public function testNamesDifferingOnlyInCaseAreDistinctLocks(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $upper = $this->track($this->createMutex()->tryAcquire(LockName::fromString('Report.' . $suffix)));
        $lower = $this->track($this->createMutex()->tryAcquire(LockName::fromString('report.' . $suffix)));

        self::assertNotNull($upper);
        self::assertNotNull($lower);
        $upper->release();
        $lower->release();
    }

    final public function testOwnerCannotAcquireItsOwnHeldLockTwice(): void
    {
        $name = $this->uniqueName();
        $mutex = $this->createMutex();
        $first = $this->track($mutex->tryAcquire($name));

        self::assertNotNull($first);
        self::assertNull($this->track($mutex->tryAcquire($name)));
        $first->release();
    }

    final public function testStaleReleaseDoesNotFreeAnotherOwnersLock(): void
    {
        $name = $this->uniqueName();
        $stale = $this->track($this->createMutex()->tryAcquire($name));
        self::assertNotNull($stale);
        $stale->release();
        $current = $this->track($this->createMutex()->tryAcquire($name));
        self::assertNotNull($current);

        $stale->release();

        self::assertTrue($current->isHeld());
        self::assertNull($this->track($this->createMutex()->tryAcquire($name)));
        $current->release();
    }

    final public function testStaleRefreshThrowsLockLostAndDoesNotAffectNewOwner(): void
    {
        $name = $this->uniqueName();
        $stale = $this->track($this->createMutex()->tryAcquire($name));
        self::assertNotNull($stale);
        $stale->release();
        $current = $this->track($this->createMutex()->tryAcquire($name));
        self::assertNotNull($current);

        try {
            $stale->refresh();
            self::fail('Refreshing a stale handle must throw LockLost.');
        } catch (LockLost) {
        }

        self::assertFalse($stale->isHeld());
        self::assertTrue($current->isHeld());
        $current->release();
    }

    final public function testReacquireOnSameMutexInvalidatesOldHandle(): void
    {
        $name = $this->uniqueName();
        $mutex = $this->createMutex();
        $first = $this->track($mutex->tryAcquire($name));
        self::assertNotNull($first);
        $first->release();
        $second = $this->track($mutex->tryAcquire($name));
        self::assertNotNull($second);

        self::assertFalse($first->isHeld());
        try {
            $first->refresh();
            self::fail('Refreshing a stale handle must throw LockLost.');
        } catch (LockLost) {
        }
        $first->release();

        self::assertTrue($second->isHeld());
        $second->release();
    }

    private function track(?Lock $lock): ?Lock
    {
        if ($lock !== null) {
            $this->acquired[] = $lock;
        }

        return $lock;
    }

    private function uniqueName(): LockName
    {
        return LockName::fromString('contract.' . bin2hex(random_bytes(8)));
    }
}
