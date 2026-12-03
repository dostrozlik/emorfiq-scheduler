<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Support;

/**
 * A live MySQL connection that counts the statements sent through exec(), prepare() and query().
 */
final class StatementCountingPdo extends \PDO
{
    public int $statements = 0;

    public function exec(string $statement): int|false
    {
        ++$this->statements;

        return parent::exec($statement);
    }

    /**
     * @param array<array-key, mixed> $options
     */
    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        ++$this->statements;

        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
    {
        ++$this->statements;

        return parent::query($query, $fetchMode, ...$fetchModeArgs);
    }
}
