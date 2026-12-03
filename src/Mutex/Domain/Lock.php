<?php

declare(strict_types=1);

namespace Emorfiq\Mutex\Domain;

/**
 * A handle represents exactly one acquisition. After release() or loss it never affects a later
 * holder of the same name: isHeld() is false, refresh() throws LockLost and release() does nothing.
 */
interface Lock
{
    public function name(): LockName;

    /**
     * @throws MutexUnavailable when the backend cannot be reached or cannot answer; a backend whose lock dies with its
     *                          connection (MySQL) reports false once that connection is lost
     */
    public function isHeld(): bool;

    /**
     * @throws LockLost when the lock is no longer held by this owner
     * @throws MutexUnavailable when the backend cannot be reached; the lock may still be held
     */
    public function refresh(): void;

    /**
     * Releases only this owner's acquisition; does nothing when it is no longer held.
     *
     * @throws MutexUnavailable when the backend cannot be reached; the lock may still be held until it expires or
     *                          its connection closes
     */
    public function release(): void;
}
