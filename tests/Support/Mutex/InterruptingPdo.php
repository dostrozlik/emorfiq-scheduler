<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Support\Mutex;

/**
 * A live MySQL connection whose next lock ownership queries fail as if the server had interrupted them (error 1317),
 * while the session and its locks stay alive.
 */
final class InterruptingPdo extends \PDO
{
    private int $failuresLeft = 0;

    public function interruptOwnershipQueries(int $times = 1): void
    {
        $this->failuresLeft = $times;
    }

    /**
     * @param array<array-key, mixed> $options
     */
    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        if ($this->failuresLeft > 0 && str_contains($query, 'IS_USED_LOCK')) {
            --$this->failuresLeft;
            $exception = new \PDOException('SQLSTATE[70100]: Query execution was interrupted');
            $exception->errorInfo = ['70100', 1317, 'Query execution was interrupted'];

            throw $exception;
        }

        return parent::prepare($query, $options);
    }
}
