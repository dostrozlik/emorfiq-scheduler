<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Support\Mutex;

use Emorfiq\Mutex\Domain\Lock;
use Emorfiq\Mutex\Domain\LockName;
use Emorfiq\Mutex\Domain\Mutex;
use Emorfiq\Mutex\Domain\MutexUnavailable;

final class FlakyMutex implements Mutex
{
    public int $refreshAttempts = 0;

    private readonly InMemoryMutex $inner;

    public function __construct(
        InMemoryLockStore $store,
        private readonly int $refreshFailures = 0,
        private readonly bool $releaseFails = false,
    ) {
        $this->inner = new InMemoryMutex($store);
    }

    public function tryAcquire(LockName $name): ?Lock
    {
        $lock = $this->inner->tryAcquire($name);

        return $lock === null ? null : new class($lock, $this, $this->releaseFails) implements Lock {
            public function __construct(
                private readonly Lock $lock,
                private readonly FlakyMutex $mutex,
                private readonly bool $releaseFails,
            ) {}

            public function name(): LockName
            {
                return $this->lock->name();
            }

            public function isHeld(): bool
            {
                return $this->lock->isHeld();
            }

            public function refresh(): void
            {
                if ($this->mutex->nextRefreshFails()) {
                    throw new MutexUnavailable('mutex backend is down');
                }

                $this->lock->refresh();
            }

            public function release(): void
            {
                if ($this->releaseFails) {
                    throw new MutexUnavailable('mutex backend is down');
                }

                $this->lock->release();
            }
        };
    }

    public function acquire(LockName $name, int $timeoutMs): ?Lock
    {
        return $this->inner->acquire($name, $timeoutMs);
    }

    public function nextRefreshFails(): bool
    {
        return ++$this->refreshAttempts <= $this->refreshFailures;
    }
}
