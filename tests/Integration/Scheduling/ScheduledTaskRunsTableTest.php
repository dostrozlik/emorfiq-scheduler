<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Integration\Scheduling;

use Emorfiq\Scheduling\Domain\ScheduledSlot;
use Emorfiq\Scheduling\Domain\TaskId;
use Emorfiq\Scheduling\Infrastructure\MySql\MySqlRunLedger;
use Emorfiq\Tests\Support\MySqlConnections;
use PHPUnit\Framework\TestCase;

final class ScheduledTaskRunsTableTest extends TestCase
{
    private \PDO $connection;

    protected function setUp(): void
    {
        $this->connection = MySqlConnections::create();
        $this->connection->exec('TRUNCATE TABLE scheduled_task_runs');
    }

    public function testOperatorQueriesHaveTimeIndexes(): void
    {
        $statement = $this->connection->query(
            "SELECT INDEX_NAME, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'scheduled_task_runs' GROUP BY INDEX_NAME ORDER BY INDEX_NAME",
        );
        self::assertInstanceOf(\PDOStatement::class, $statement);

        self::assertSame([
            'PRIMARY' => 'id',
            'scheduled_task_runs_outcome_slot_index' => 'outcome,slot',
            'scheduled_task_runs_slot_index' => 'slot',
            'scheduled_task_runs_task_slot_unique' => 'task_id,slot',
        ], $statement->fetchAll(\PDO::FETCH_KEY_PAIR));
    }

    public function testIdentifierColumnsAreCaseSensitiveAscii(): void
    {
        $statement = $this->connection->query(
            "SELECT COLUMN_NAME, CONCAT(COLUMN_TYPE, ' ', CHARACTER_SET_NAME, ' ', COLLATION_NAME) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'scheduled_task_runs' AND COLUMN_NAME IN ('task_id', 'outcome')
             ORDER BY COLUMN_NAME",
        );
        self::assertInstanceOf(\PDOStatement::class, $statement);

        self::assertSame([
            'outcome' => 'varchar(32) ascii ascii_bin',
            'task_id' => 'varchar(100) ascii ascii_bin',
        ], $statement->fetchAll(\PDO::FETCH_KEY_PAIR));
    }

    public function testClaimStillAllowsOneRunPerTaskAndSlot(): void
    {
        $ledger = new MySqlRunLedger(static fn(): \PDO => MySqlConnections::create());
        $slot = ScheduledSlot::fromString('2026-12-03T08:00Z');
        $now = new \DateTimeImmutable();

        self::assertNotNull($ledger->claim(TaskId::fromString('report'), $slot, 'host-a', $now));
        self::assertNull($ledger->claim(TaskId::fromString('report'), $slot, 'host-b', $now));
        self::assertNotNull($ledger->claim(TaskId::fromString('report.hourly'), $slot, 'host-b', $now));
    }
}
