<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Support\Mutex;

use Emorfiq\Mutex\Domain\Lock;
use Emorfiq\Mutex\Domain\LockName;
use Emorfiq\Mutex\Domain\Mutex;
use Emorfiq\Mutex\Domain\MutexUnavailable;

final readonly class UnavailableMutex implements Mutex
{
    public function tryAcquire(LockName $name): ?Lock
    {
        throw new MutexUnavailable('mutex backend is down');
    }

    public function acquire(LockName $name, int $timeoutMs): ?Lock
    {
        throw new MutexUnavailable('mutex backend is down');
    }
}
