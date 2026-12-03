<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Support\Mutex;

use Emorfiq\Mutex\Domain\Lock;
use Emorfiq\Mutex\Domain\LockName;
use Emorfiq\Mutex\Domain\Mutex;

final readonly class InMemoryMutex implements Mutex
{
    public function __construct(
        private InMemoryLockStore $store = new InMemoryLockStore()
    ) {}

    public function tryAcquire(LockName $name): ?Lock
    {
        $token = $this->store->take($name);

        return $token === null ? null : new InMemoryLock($name, $token, $this->store);
    }

    public function acquire(LockName $name, int $timeoutMs): ?Lock
    {
        if ($timeoutMs < 0) {
            throw new \InvalidArgumentException('Timeout must not be negative.');
        }

        $deadline = hrtime(true) + $timeoutMs * 1_000_000;

        do {
            $lock = $this->tryAcquire($name);
            if ($lock !== null) {
                return $lock;
            }

            if (hrtime(true) >= $deadline) {
                return null;
            }

            usleep(10_000);
        } while (true);
    }

    public function expire(LockName $name): void
    {
        $this->store->expire($name);
    }

    public function refreshCount(LockName $name): int
    {
        return $this->store->refreshCount($name);
    }
}
