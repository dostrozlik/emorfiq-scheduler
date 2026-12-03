<?php

declare(strict_types=1);

namespace Emorfiq\Mutex\Infrastructure;

use Emorfiq\Mutex\Domain\Lock;
use Emorfiq\Mutex\Domain\LockName;
use Emorfiq\Mutex\Domain\Mutex;
use Emorfiq\Mutex\Domain\MutexException;
use Emorfiq\Mutex\Domain\MutexUnavailable;
use Emorfiq\Shared\Infrastructure\MySql\ConnectionFailed;

/**
 * Connects to the backend on first use, so an unreachable backend fails only the runs that need a lock.
 */
final class LazyMutex implements Mutex
{
    private ?Mutex $backend = null;

    /**
     * @param \Closure(): Mutex $connect
     */
    public function __construct(
        private readonly \Closure $connect
    ) {}

    public function tryAcquire(LockName $name): ?Lock
    {
        return $this->backend()->tryAcquire($name);
    }

    public function acquire(LockName $name, int $timeoutMs): ?Lock
    {
        return $this->backend()->acquire($name, $timeoutMs);
    }

    private function backend(): Mutex
    {
        if ($this->backend !== null) {
            return $this->backend;
        }

        try {
            return $this->backend = ($this->connect)();
        } catch (MutexException $e) {
            throw $e;
        } catch (\RedisException|ConnectionFailed $e) {
            // Not chained: the cause's trace may hold the password passed to connect() or auth().
            throw new MutexUnavailable(sprintf('Mutex backend is unavailable: %s', $e->getMessage()));
        }
    }
}
