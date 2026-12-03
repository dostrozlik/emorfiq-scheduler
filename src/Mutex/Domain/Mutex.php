<?php

declare(strict_types=1);

namespace Emorfiq\Mutex\Domain;

interface Mutex
{
    /**
     * Never blocks; returns null when the name is held, including by this owner.
     *
     * @throws MutexUnavailable when the backend cannot be reached or cannot answer
     */
    public function tryAcquire(LockName $name): ?Lock;

    /**
     * Waits up to $timeoutMs; returns null when the timeout expires. A backend may round the wait up to its own
     * granularity (MySQL: whole seconds).
     *
     * @throws \InvalidArgumentException when $timeoutMs is negative
     * @throws MutexUnavailable when the backend cannot be reached or cannot answer
     */
    public function acquire(LockName $name, int $timeoutMs): ?Lock;
}
