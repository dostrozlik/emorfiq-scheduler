<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Infrastructure\MySql;

use Emorfiq\Scheduling\Domain\RunFailure;
use Emorfiq\Scheduling\Domain\RunId;
use Emorfiq\Scheduling\Domain\RunLedger;
use Emorfiq\Scheduling\Domain\RunNotOpen;
use Emorfiq\Scheduling\Domain\RunOutcome;
use Emorfiq\Scheduling\Domain\ScheduledSlot;
use Emorfiq\Scheduling\Domain\TaskId;

final class MySqlRunLedger implements RunLedger
{
    private const int DUPLICATE_ENTRY = 1062;

    private const int HOST_LIMIT = 255;

    private const int ERROR_LIMIT = 2000;

    // Server gone away, connection lost during query, disconnected for inactivity (wait_timeout, MySQL 8.0.24+).
    private const array CONNECTION_LOST = [2006, 2013, 4031];

    private \PDO $connection;

    /**
     * @param \Closure(): \PDO $connect
     */
    public function __construct(
        private readonly \Closure $connect
    ) {
        $this->connection = $this->open();
    }

    public function claim(TaskId $id, ScheduledSlot $slot, string $host, \DateTimeImmutable $startedAt): ?RunId
    {
        $statement = $this->connection->prepare(
            'INSERT INTO scheduled_task_runs (task_id, slot, host, started_at) VALUES (?, ?, ?, ?)',
        );

        try {
            $statement->execute([
                $id->toString(),
                $slot->toDateTime()->format('Y-m-d H:i:s'),
                $this->limit($host, self::HOST_LIMIT),
                $this->format($startedAt),
            ]);
        } catch (\PDOException $exception) {
            if (($exception->errorInfo[1] ?? null) === self::DUPLICATE_ENTRY) {
                return null;
            }

            throw $exception;
        }

        return new RunId((int) $this->connection->lastInsertId());
    }

    public function finish(RunId $run, RunOutcome $outcome, \DateTimeImmutable $finishedAt, ?RunFailure $failure): void
    {
        $outcome->assertRecordable($failure);

        // RunFailure admits only a class name, an exit code or a fixed label; the column limit stays as a second line of defence.
        $error = $failure === null ? null : $this->limit($failure->toString(), self::ERROR_LIMIT);
        $values = [$outcome->value, $error, $this->format($finishedAt), $run->value];

        try {
            $closed = $this->close($values);
        } catch (\PDOException $exception) {
            if (! in_array($exception->errorInfo[1] ?? null, self::CONNECTION_LOST, true)) {
                throw $exception;
            }

            // The connection idles for the whole job and the server may have dropped it; the update only touches an open run, so retrying it is safe.
            $this->connection = $this->open();
            // The lost reply may belong to an update that committed; a row holding exactly this result is that update.
            $closed = $this->close($values) || $this->holdsResult($run, $outcome->value, $error);
        }

        if (! $closed) {
            throw RunNotOpen::forRun($run);
        }
    }

    /**
     * @param list<int|string|null> $values
     */
    private function close(array $values): bool
    {
        $statement = $this->connection->prepare(
            'UPDATE scheduled_task_runs SET outcome = ?, error = ?, finished_at = ? WHERE id = ? AND outcome IS NULL',
        );
        $statement->execute($values);

        return $statement->rowCount() === 1;
    }

    private function holdsResult(RunId $run, string $outcome, ?string $error): bool
    {
        $statement = $this->connection->prepare('SELECT outcome, error FROM scheduled_task_runs WHERE id = ?');
        $statement->execute([$run->value]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);

        return is_array($row) && $row['outcome'] === $outcome && $row['error'] === $error;
    }

    private function open(): \PDO
    {
        $connection = ($this->connect)();
        // Silent mode would turn failures into false returns, which must never read as "already claimed".
        $connection->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        // The ledger never trusts the caller's PDO settings: real prepares and utf8mb4 keep bound values inert.
        $connection->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
        // Without autocommit a claim would stay invisible to other hosts and vanish with the connection.
        $connection->exec("SET NAMES utf8mb4, time_zone = '+00:00', autocommit = 1");

        return $connection;
    }

    // Invalid UTF-8 would make strict mode reject the write and leave the run open forever.
    private function limit(string $value, int $characters): string
    {
        return mb_substr(mb_scrub($value, 'UTF-8'), 0, $characters, 'UTF-8');
    }

    private function format(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
