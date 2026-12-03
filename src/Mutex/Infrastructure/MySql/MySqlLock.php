<?php

declare(strict_types=1);

namespace Emorfiq\Mutex\Infrastructure\MySql;

use Emorfiq\Mutex\Domain\Lock;
use Emorfiq\Mutex\Domain\LockLost;
use Emorfiq\Mutex\Domain\LockName;
use Emorfiq\Mutex\Domain\MutexUnavailable;
use Emorfiq\Shared\Infrastructure\MySql\ConnectionLost;

final class MySqlLock implements Lock
{
    // GET_LOCK is re-entrant, so the connection alone cannot tell this acquisition from a later one.
    private bool $finished = false;

    public function __construct(
        private readonly \PDO $connection,
        private readonly LockName $name,
        private readonly string $backendName,
    ) {}

    public function name(): LockName
    {
        return $this->name;
    }

    public function isHeld(): bool
    {
        if ($this->finished) {
            return false;
        }

        try {
            $held = $this->ownedByConnection();
        } catch (\PDOException $exception) {
            // Only a lost connection takes the session, and with it the lock; after any other failure it may still be held.
            if (! ConnectionLost::is($exception)) {
                throw new MutexUnavailable('MySQL lock backend is unavailable.', 0, $exception);
            }

            $held = false;
        }
        if (! $held) {
            $this->finished = true;
        }

        return $held;
    }

    public function refresh(): void
    {
        if (! $this->isHeld()) {
            throw LockLost::forName($this->name);
        }
    }

    public function release(): void
    {
        if (! $this->isHeld()) {
            return;
        }

        try {
            $this->connection->prepare('SELECT RELEASE_LOCK(?)')->execute([$this->backendName]);
            $this->finished = true;
        } catch (\PDOException $exception) {
            throw new MutexUnavailable('MySQL lock backend is unavailable.', 0, $exception);
        }
    }

    private function ownedByConnection(): bool
    {
        $statement = $this->connection->prepare('SELECT IS_USED_LOCK(?) = CONNECTION_ID()');
        $statement->execute([$this->backendName]);

        return (int) $statement->fetchColumn() === 1;
    }
}
