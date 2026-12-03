<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Infrastructure\MySql;

use Emorfiq\Scheduling\Application\Clock;
use Emorfiq\Scheduling\Application\RunHistoryPruner;

/**
 * Deletes by primary-key ranges in autocommit batches: one huge DELETE would hold its locks, write one giant binlog
 * transaction and stall replicas for its whole run. A batch is an id range of $batchSize, so it deletes at most that
 * many rows (fewer where ids are missing or belong to newer runs). Runs of the last day by the database's clock are
 * never deleted, whatever the host clock says.
 */
final readonly class MySqlRunHistoryPruner implements RunHistoryPruner
{
    /**
     * @param \Closure(): \PDO $connect
     * @param int $pauseMs pause between batches, so replicas can keep up
     */
    public function __construct(
        private \Closure $connect,
        private Clock $clock,
        private int $pauseMs = 0,
    ) {
        if ($pauseMs < 0) {
            throw new \InvalidArgumentException(sprintf('The pause between batches (%d ms) must not be negative.', $pauseMs));
        }
    }

    public function prune(\DateTimeImmutable $before, int $batchSize): int
    {
        if ($batchSize < 1) {
            throw new \InvalidArgumentException(sprintf('Batch size (%d) must be at least 1.', $batchSize));
        }

        $connection = ($this->connect)();
        $connection->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $connection->exec('SET autocommit = 1');

        // A host clock far ahead must not wipe the current history.
        $boundary = $connection->prepare('SELECT LEAST(CAST(? AS DATETIME), UTC_TIMESTAMP() - INTERVAL 1 DAY)');
        $boundary->execute([$before->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')]);
        $slot = $boundary->fetchColumn();

        if (! is_string($slot)) {
            return 0;
        }

        // Ids follow claims, not slots: a manual run of an old slot can have any id, so the range covers all old runs.
        $range = $connection->prepare('SELECT MIN(id), MAX(id) FROM scheduled_task_runs WHERE slot < ?');
        $range->execute([$slot]);
        $ids = $range->fetch(\PDO::FETCH_NUM);

        if (! is_array($ids) || ! is_numeric($ids[0] ?? null) || ! is_numeric($ids[1] ?? null)) {
            return 0;
        }

        $from = (int) $ids[0];
        $last = (int) $ids[1];

        // The slot condition keeps newer runs whose ids fall inside the range.
        $delete = $connection->prepare('DELETE FROM scheduled_task_runs WHERE id >= ? AND id < ? AND slot < ?');
        $next = $connection->prepare('SELECT MIN(id) FROM scheduled_task_runs WHERE id >= ? AND slot < ?');
        $deleted = 0;

        for ($batch = 0; $from !== null && $from <= $last; ++$batch) {
            if ($batch > 0 && $this->pauseMs > 0) {
                $this->clock->sleep($this->pauseMs);
            }

            $to = min($from + $batchSize, $last + 1);
            $delete->execute([$from, $to, $slot]);
            $count = $delete->rowCount();
            $deleted += $count;

            if ($count > 0) {
                $from = $to;

                continue;
            }

            // Only newer runs in this range: jump to the next old run instead of walking every id between.
            $next->execute([$to, $slot]);
            $id = $next->fetchColumn();
            $from = is_numeric($id) ? (int) $id : null;
        }

        return $deleted;
    }
}
