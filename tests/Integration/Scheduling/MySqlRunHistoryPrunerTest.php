<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Integration\Scheduling;

use Emorfiq\Scheduling\Infrastructure\MySql\MySqlRunHistoryPruner;
use Emorfiq\Tests\Support\MySqlConnections;
use Emorfiq\Tests\Support\Scheduling\FakeClock;
use PHPUnit\Framework\TestCase;

final class MySqlRunHistoryPrunerTest extends TestCase
{
    private \PDO $connection;

    private FakeClock $clock;

    protected function setUp(): void
    {
        $this->connection = MySqlConnections::create();
        $this->connection->exec('TRUNCATE TABLE scheduled_task_runs');
        $this->clock = new FakeClock(new \DateTimeImmutable('2026-12-03 08:00:00'));
    }

    public function testDeletesEveryRunBeforeTheBoundaryWhateverItsOutcome(): void
    {
        $this->seed('report', '2026-11-30 23:58:00', 'succeeded');
        $this->seed('report', '2026-11-30 23:59:00', null);
        $this->seed('backup', '2026-11-30 23:59:00', 'failed');
        $this->seed('report', '2026-12-01 00:00:00', 'succeeded');
        $this->seed('report', '2026-12-01 00:01:00', null);
        // A manual run of an old slot gets a higher id than newer slots and must still go.
        $this->seed('manual', '2026-11-01 08:00:00', 'skipped_overlap');

        $deleted = $this->pruner()->prune($this->boundary(), 1_000);

        self::assertSame(4, $deleted);
        self::assertSame(['report 2026-12-01 00:00:00', 'report 2026-12-01 00:01:00'], $this->remaining());
    }

    public function testWorksInBatchesSmallerThanTheNumberOfRuns(): void
    {
        for ($minute = 0; $minute < 25; ++$minute) {
            $this->seed('report', sprintf('2026-11-30 10:%02d:00', $minute), 'succeeded');
        }
        $this->seed('report', '2026-12-01 10:00:00', 'succeeded');

        $deleted = $this->pruner(pauseMs: 7)->prune($this->boundary(), 4);

        self::assertSame(25, $deleted);
        self::assertSame(['report 2026-12-01 10:00:00'], $this->remaining());
        // Seven batches of four ids, paused between them only.
        self::assertSame(6 * 7, $this->clock->monotonicMs());
    }

    public function testDeletesNothingWhenNoRunIsOlder(): void
    {
        $this->seed('report', '2026-12-01 00:00:00', 'succeeded');

        self::assertSame(0, $this->pruner(pauseMs: 7)->prune($this->boundary(), 100));
        self::assertSame(['report 2026-12-01 00:00:00'], $this->remaining());
        self::assertSame(0, $this->clock->monotonicMs());
    }

    public function testHandlesIdGapsAndAFirstIdAboveOne(): void
    {
        foreach ([501, 502, 505, 520, 700] as $minute => $id) {
            $this->seed('report', sprintf('2026-11-30 10:%02d:00', $minute), 'succeeded', $id);
        }
        $this->seed('report', '2026-12-01 10:00:00', 'succeeded', 503);

        $deleted = $this->pruner()->prune($this->boundary(), 4);

        self::assertSame(5, $deleted);
        self::assertSame(['report 2026-12-01 10:00:00'], $this->remaining());
    }

    public function testSkipsAheadOverIdsWithoutOldRuns(): void
    {
        $this->seed('report', '2026-11-30 10:00:00', 'succeeded', 1);
        $this->seed('report', '2026-12-01 10:00:00', 'succeeded', 2);
        $this->seed('report', '2026-11-30 10:01:00', 'succeeded', 100_000);

        $deleted = $this->pruner(pauseMs: 1)->prune($this->boundary(), 100);

        self::assertSame(2, $deleted);
        self::assertSame(['report 2026-12-01 10:00:00'], $this->remaining());
        // [1, 101) deletes one run and [101, 201) none, so the next batch starts at id 100 000 instead of walking every
        // range in between.
        self::assertSame(2, $this->clock->monotonicMs());
    }

    public function testNeverDeletesRunsOfTheLastDayByTheDatabaseClock(): void
    {
        $this->connection->exec(
            "INSERT INTO scheduled_task_runs (task_id, slot, host, outcome, started_at) VALUES
                ('recent', UTC_TIMESTAMP() - INTERVAL 23 HOUR, 'host-a', 'succeeded', UTC_TIMESTAMP()),
                ('old', UTC_TIMESTAMP() - INTERVAL 25 HOUR, 'host-a', 'succeeded', UTC_TIMESTAMP())",
        );

        // A host clock ten years ahead asks to delete everything.
        $deleted = $this->pruner()->prune(new \DateTimeImmutable('+10 years', new \DateTimeZone('UTC')), 100);

        self::assertSame(1, $deleted);
        $statement = $this->connection->query('SELECT task_id FROM scheduled_task_runs');
        self::assertInstanceOf(\PDOStatement::class, $statement);
        self::assertSame(['recent'], $statement->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testRejectsABatchSizeBelowOne(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->pruner()->prune($this->boundary(), 0);
    }

    public function testRejectsANegativePause(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->pruner(pauseMs: -1);
    }

    public function testBoundaryIsReadInUtc(): void
    {
        $this->seed('report', '2026-11-30 23:30:00', 'succeeded');

        $deleted = $this->pruner()->prune(new \DateTimeImmutable('2026-12-01 00:00:00', new \DateTimeZone('Europe/Prague')), 100);

        self::assertSame(0, $deleted, 'midnight in Prague is 23:00 UTC');
    }

    private function pruner(int $pauseMs = 0): MySqlRunHistoryPruner
    {
        return new MySqlRunHistoryPruner(static fn(): \PDO => MySqlConnections::create(), $this->clock, $pauseMs);
    }

    private function boundary(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-01 00:00:00', new \DateTimeZone('UTC'));
    }

    private function seed(string $task, string $slot, ?string $outcome, ?int $id = null): void
    {
        $statement = $this->connection->prepare(
            'INSERT INTO scheduled_task_runs (id, task_id, slot, host, outcome, started_at) VALUES (?, ?, ?, ?, ?, ?)',
        );
        $statement->execute([$id, $task, $slot, 'host-a', $outcome, $slot]);
    }

    /**
     * @return list<string>
     */
    private function remaining(): array
    {
        $statement = $this->connection->query("SELECT CONCAT(task_id, ' ', slot) FROM scheduled_task_runs ORDER BY slot, task_id");
        self::assertInstanceOf(\PDOStatement::class, $statement);

        /** @var list<string> */
        return $statement->fetchAll(\PDO::FETCH_COLUMN);
    }
}
