<?php

declare(strict_types=1);

namespace Emorfiq\Mutex\Infrastructure\MySql;

use Emorfiq\Mutex\Domain\Lock;
use Emorfiq\Mutex\Domain\LockName;
use Emorfiq\Mutex\Domain\Mutex;
use Emorfiq\Mutex\Domain\MutexUnavailable;

final class MySqlMutex implements Mutex
{
    /**
     * GET_LOCK is re-entrant per connection, so held names are tracked per connection (not per instance)
     * to refuse a second acquire through any mutex sharing it.
     *
     * @var \WeakMap<\PDO, array<string, MySqlLock>>|null
     */
    private static ?\WeakMap $heldByConnection = null;

    // GET_LOCK names are server-wide; the schema keeps databases on one server from contending.
    private readonly string $database;

    public function __construct(
        private readonly \PDO $connection
    ) {
        $this->connection->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

        try {
            $statement = $this->connection->query('SELECT DATABASE()');
            $this->database = $statement === false ? '' : (string) $statement->fetchColumn();
        } catch (\PDOException $exception) {
            throw new MutexUnavailable('MySQL lock backend is unavailable.', 0, $exception);
        }
    }

    public function tryAcquire(LockName $name): ?Lock
    {
        return $this->acquireWithin($name, 0);
    }

    public function acquire(LockName $name, int $timeoutMs): ?Lock
    {
        if ($timeoutMs < 0) {
            throw new \InvalidArgumentException('Timeout must not be negative.');
        }

        return $this->acquireWithin($name, (int) ceil($timeoutMs / 1000));
    }

    private function acquireWithin(LockName $name, int $timeoutSeconds): ?Lock
    {
        // Hashing the exact bytes keeps names case-sensitive and within MySQL's 64 character limit.
        $backendName = sha1($this->database . "\0" . $name->toString());

        self::$heldByConnection ??= new \WeakMap();
        $held = self::$heldByConnection[$this->connection] ?? [];
        // Only the same name matters; isHeld() throws MutexUnavailable when it cannot tell, and guessing could take
        // that name twice.
        if (isset($held[$backendName])) {
            if ($held[$backendName]->isHeld()) {
                return null;
            }

            unset($held[$backendName]);
            self::$heldByConnection[$this->connection] = $held;
        }

        try {
            $statement = $this->connection->prepare('SELECT GET_LOCK(?, ?)');
            $statement->execute([$backendName, $timeoutSeconds]);
            $result = $statement->fetchColumn();
        } catch (\PDOException $exception) {
            throw new MutexUnavailable('MySQL lock backend is unavailable.', 0, $exception);
        }

        if ($result === null) {
            throw new MutexUnavailable('MySQL could not evaluate GET_LOCK.');
        }
        if ((int) $result !== 1) {
            return null;
        }

        $lock = new MySqlLock($this->connection, $name, $backendName);
        $held[$backendName] = $lock;
        self::$heldByConnection[$this->connection] = $held;

        return $lock;
    }
}
