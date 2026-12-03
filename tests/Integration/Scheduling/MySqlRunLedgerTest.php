<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Integration\Scheduling;

use Emorfiq\Scheduling\Domain\RunFailure;
use Emorfiq\Scheduling\Domain\RunId;
use Emorfiq\Scheduling\Domain\RunNotOpen;
use Emorfiq\Scheduling\Domain\RunOutcome;
use Emorfiq\Scheduling\Domain\ScheduledSlot;
use Emorfiq\Scheduling\Domain\TaskId;
use Emorfiq\Scheduling\Infrastructure\MySql\MySqlRunLedger;
use Emorfiq\Tests\Support\MySqlConnections;
use Emorfiq\Tests\Support\StatementCountingPdo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MySqlRunLedgerTest extends TestCase
{
    private \PDO $connection;

    protected function setUp(): void
    {
        $this->connection = MySqlConnections::create();
        $this->connection->exec('TRUNCATE TABLE scheduled_task_runs');
    }

    public function testClaimReturnsRunIdAndStoresRunningRow(): void
    {
        $ledger = $this->ledger($this->connection);

        $run = $ledger->claim($this->task('report'), $this->slot(), 'host-a', new \DateTimeImmutable('2026-12-03 08:00:00.123456', new \DateTimeZone('UTC')));

        self::assertNotNull($run);
        $row = $this->row($run->value);
        self::assertNull($row['outcome']);
        self::assertSame('host-a', $row['host']);
        self::assertSame('report', $row['task_id']);
        self::assertSame('2026-12-03 08:00:00', $row['slot']);
        self::assertSame('2026-12-03 08:00:00.123456', $row['started_at']);
        self::assertNull($row['finished_at']);
    }

    public function testSecondClaimForSameSlotReturnsNull(): void
    {
        $first = $this->ledger($this->connection);
        $second = $this->ledger(MySqlConnections::create());

        self::assertNotNull($first->claim($this->task('report'), $this->slot(), 'host-a', $this->now()));
        self::assertNull($first->claim($this->task('report'), $this->slot(), 'host-a', $this->now()));
        self::assertNull($second->claim($this->task('report'), $this->slot(), 'host-b', $this->now()));
    }

    public function testSameTaskDifferentSlotsAreIndependent(): void
    {
        $ledger = $this->ledger($this->connection);

        $first = $ledger->claim($this->task('report'), ScheduledSlot::fromString('2026-12-03T08:00Z'), 'host-a', $this->now());
        $second = $ledger->claim($this->task('report'), ScheduledSlot::fromString('2026-12-03T08:01Z'), 'host-a', $this->now());

        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertNotSame($first->value, $second->value);
    }

    public function testFinishStoresOutcomeErrorAndFinishedAt(): void
    {
        $ledger = $this->ledger($this->connection);
        $failed = $ledger->claim($this->task('failing'), $this->slot(), 'host-a', $this->now());
        $succeeded = $ledger->claim($this->task('passing'), $this->slot(), 'host-a', $this->now());
        self::assertNotNull($failed);
        self::assertNotNull($succeeded);

        $ledger->finish($failed, RunOutcome::Failed, new \DateTimeImmutable('2026-12-03 08:00:05.5', new \DateTimeZone('UTC')), RunFailure::fromExitCode(1, \RuntimeException::class));
        $ledger->finish($succeeded, RunOutcome::Succeeded, $this->now(), null);

        $failedRow = $this->row($failed->value);
        self::assertSame('failed', $failedRow['outcome']);
        self::assertSame('RuntimeException (exit code 1)', $failedRow['error']);
        self::assertSame('2026-12-03 08:00:05.500000', $failedRow['finished_at']);
        $succeededRow = $this->row($succeeded->value);
        self::assertSame('succeeded', $succeededRow['outcome']);
        self::assertNull($succeededRow['error']);
        self::assertNotNull($succeededRow['finished_at']);
    }

    public function testTimesAreStoredInUtcRegardlessOfInputTimezone(): void
    {
        $ledger = $this->ledger($this->connection);
        $prague = new \DateTimeZone('Europe/Prague');

        $run = $ledger->claim($this->task('report'), $this->slot(), 'host-a', new \DateTimeImmutable('2026-12-03 09:00:01.25', $prague));
        self::assertNotNull($run);
        $ledger->finish($run, RunOutcome::Succeeded, new \DateTimeImmutable('2026-12-03 09:00:02', $prague), null);

        $row = $this->row($run->value);
        self::assertSame('2026-12-03 08:00:01.250000', $row['started_at']);
        self::assertSame('2026-12-03 08:00:02.000000', $row['finished_at']);
    }

    public function testHostIsTruncatedToColumnLimitWithoutSplittingCharacters(): void
    {
        $ledger = $this->ledger($this->connection);

        $run = $ledger->claim($this->task('report'), $this->slot(), str_repeat('é', 300), $this->now());

        self::assertNotNull($run);
        self::assertSame(str_repeat('é', 255), $this->row($run->value)['host']);
    }

    public function testValuesAreBoundAsParametersNotInterpolated(): void
    {
        $ledger = $this->ledger($this->connection);
        $host = "x', 'y'); DROP TABLE scheduled_task_runs; --";

        $run = $ledger->claim($this->task('report'), $this->slot(), $host, $this->now());

        self::assertNotNull($run);
        self::assertSame($host, $this->row($run->value)['host']);
    }

    public function testNonDuplicateFailureIsRethrownNotTreatedAsClaimed(): void
    {
        $connection = MySqlConnections::create();
        $ledger = $this->ledger($connection);
        $this->killConnection($connection);

        $this->expectException(\PDOException::class);

        $ledger->claim($this->task('report'), $this->slot(), 'host-a', $this->now());
    }

    public function testNonDuplicateErrorInsideInsertIsRethrownOnLiveConnection(): void
    {
        $ledger = $this->ledger($this->connection);

        $this->withBlockedSlot($this->connection, function () use ($ledger): void {
            try {
                $ledger->claim($this->task('report'), $this->slot(), 'host-a', $this->now());
                self::fail('Expected the insert failure to propagate.');
            } catch (\PDOException $exception) {
                self::assertSame(1205, $exception->errorInfo[1] ?? null);
            }
        });
    }

    public function testSilentErrorModeConnectionStillThrowsOnLiveSqlError(): void
    {
        $connection = MySqlConnections::create(null, \PDO::ERRMODE_SILENT);
        $ledger = $this->ledger($connection);

        $this->withBlockedSlot($connection, function () use ($ledger): void {
            $this->expectException(\PDOException::class);

            $ledger->claim($this->task('report'), $this->slot(), 'host-a', $this->now());
        });
    }

    public function testFinishUnknownRunThrowsRunNotOpen(): void
    {
        $ledger = $this->ledger($this->connection);

        try {
            $ledger->finish(new RunId(999_999), RunOutcome::Succeeded, $this->now(), null);
            self::fail('Expected RunNotOpen.');
        } catch (RunNotOpen $exception) {
            self::assertStringContainsString('999999', $exception->getMessage());
        }
    }

    public function testSecondFinishThrowsRunNotOpenAndKeepsFirstResult(): void
    {
        $ledger = $this->ledger($this->connection);
        $run = $ledger->claim($this->task('report'), $this->slot(), 'host-a', $this->now());
        self::assertNotNull($run);
        $ledger->finish($run, RunOutcome::Failed, $this->now(), RunFailure::fromExitCode(3));

        try {
            $ledger->finish($run, RunOutcome::Succeeded, $this->now(), null);
            self::fail('Expected RunNotOpen.');
        } catch (RunNotOpen) {
            $row = $this->row($run->value);
            self::assertSame('failed', $row['outcome']);
            self::assertSame('exit code 3', $row['error']);
        }
    }

    /**
     * @return iterable<string, array{RunOutcome, ?RunFailure}>
     */
    public static function invalidResults(): iterable
    {
        yield 'already claimed is never recorded' => [RunOutcome::SkippedAlreadyClaimed, null];
        yield 'shutdown before claim is never recorded' => [RunOutcome::SkippedShutdown, null];
        yield 'failed without failure' => [RunOutcome::Failed, null];
        yield 'succeeded with failure' => [RunOutcome::Succeeded, RunFailure::fromExitCode(1)];
        yield 'skipped overlap with failure' => [RunOutcome::SkippedOverlap, RunFailure::fromExitCode(1)];
    }

    #[DataProvider('invalidResults')]
    public function testFinishRejectsAnInvalidResultAndLeavesTheRunOpen(RunOutcome $outcome, ?RunFailure $failure): void
    {
        $ledger = $this->ledger($this->connection);
        $run = $ledger->claim($this->task('report'), $this->slot(), 'host-a', $this->now());
        self::assertNotNull($run);

        try {
            $ledger->finish($run, $outcome, $this->now(), $failure);
            self::fail('Expected InvalidArgumentException.');
        } catch (\InvalidArgumentException) {
        }

        self::assertNull($this->row($run->value)['outcome']);
        $ledger->finish($run, RunOutcome::Succeeded, $this->now(), null);
        self::assertSame('succeeded', $this->row($run->value)['outcome']);
    }

    #[DataProvider('invalidResults')]
    public function testFinishRejectsAnInvalidResultBeforeTouchingTheDatabase(RunOutcome $outcome, ?RunFailure $failure): void
    {
        $connection = new StatementCountingPdo(...MySqlConnections::arguments());
        $ledger = $this->ledger($connection);
        $afterSetup = $connection->statements;

        try {
            $ledger->finish(new RunId(999_999), $outcome, $this->now(), $failure);
            self::fail('Expected InvalidArgumentException.');
        } catch (\InvalidArgumentException) {
        }

        self::assertSame($afterSetup, $connection->statements);
    }

    public function testInvalidUtf8InHostIsScrubbedSoTheRunIsStillClaimed(): void
    {
        $ledger = $this->ledger($this->connection);
        $run = $ledger->claim($this->task('report'), $this->slot(), "host \xff\xfe tail", $this->now());
        self::assertNotNull($run);

        $host = $this->row($run->value)['host'];
        self::assertIsString($host);
        self::assertTrue(mb_check_encoding($host, 'UTF-8'));
        self::assertStringStartsWith('host ', $host);
        self::assertStringEndsWith(' tail', $host);
    }

    public function testConstructorEnforcesRealPreparesAndUtf8mb4(): void
    {
        $connection = MySqlConnections::create();
        $connection->setAttribute(\PDO::ATTR_EMULATE_PREPARES, true);
        $connection->exec('SET NAMES latin1');

        $this->ledger($connection);

        self::assertFalse($connection->getAttribute(\PDO::ATTR_EMULATE_PREPARES));
        $charset = $connection->query('SELECT @@character_set_client');
        self::assertInstanceOf(\PDOStatement::class, $charset);
        self::assertSame('utf8mb4', $charset->fetchColumn());
    }

    public function testSessionIsSetUpWithOneStatement(): void
    {
        $connection = new StatementCountingPdo(...MySqlConnections::arguments());
        $connection->exec("SET NAMES latin1, time_zone = '+05:00', autocommit = 0");
        $connection->statements = 0;

        $this->ledger($connection);

        self::assertSame(1, $connection->statements);
        $session = $connection->query('SELECT @@character_set_client, @@session.time_zone, @@autocommit');
        self::assertInstanceOf(\PDOStatement::class, $session);
        self::assertSame(['utf8mb4', '+00:00', 1], array_map(
            static fn(mixed $value): mixed => is_numeric($value) ? (int) $value : $value,
            (array) $session->fetch(\PDO::FETCH_NUM),
        ));
    }

    public function testClaimAndFinishAreCommittedWhenConnectionDisabledAutocommit(): void
    {
        $viaAttribute = MySqlConnections::create();
        $viaAttribute->setAttribute(\PDO::ATTR_AUTOCOMMIT, false);
        $viaSql = MySqlConnections::create();
        $viaSql->exec('SET autocommit = 0');

        foreach ([$viaAttribute, $viaSql] as $index => $connection) {
            $ledger = $this->ledger($connection);
            $run = $ledger->claim($this->task('report-' . $index), $this->slot(), 'host-a', $this->now());
            self::assertNotNull($run);
            $ledger->finish($run, RunOutcome::Succeeded, $this->now(), null);

            // Read through another connection: an uncommitted row would be invisible there.
            self::assertSame('succeeded', $this->row($run->value)['outcome']);
        }
    }

    public function testFinishReconnectsWhenServerClosedIdleConnection(): void
    {
        $ledger = new MySqlRunLedger(static function (): \PDO {
            $connection = MySqlConnections::create();
            $connection->exec('SET SESSION wait_timeout = 1');

            return $connection;
        });
        $run = $ledger->claim($this->task('report'), $this->slot(), 'host-a', $this->now());
        self::assertNotNull($run);

        sleep(2);
        $ledger->finish($run, RunOutcome::Succeeded, $this->now(), null);

        self::assertSame('succeeded', $this->row($run->value)['outcome']);
    }

    public function testFinishReconnectsAfterConnectionWasKilled(): void
    {
        $first = MySqlConnections::create();
        $connections = [$first];
        $ledger = new MySqlRunLedger(static function () use (&$connections): \PDO {
            return array_shift($connections) ?? MySqlConnections::create();
        });
        $run = $ledger->claim($this->task('report'), $this->slot(), 'host-a', $this->now());
        self::assertNotNull($run);

        $this->killConnection($first);
        $ledger->finish($run, RunOutcome::Succeeded, $this->now(), null);

        self::assertSame('succeeded', $this->row($run->value)['outcome']);
    }

    public function testRetriedFinishAcceptsTheSameResultCommittedBeforeTheReplyWasLost(): void
    {
        foreach ([[RunOutcome::Succeeded, null], [RunOutcome::Failed, RunFailure::fromExitCode(3)]] as $index => [$outcome, $failure]) {
            [$ledger, $first] = $this->ledgerWithReplaceableConnection();
            $run = $ledger->claim($this->task('report-' . $index), $this->slot(), 'host-a', $this->now());
            self::assertNotNull($run);
            // The first update committed, but its reply never reached the ledger.
            $this->closeRun($run, $outcome->value, $failure?->toString());

            $this->killConnection($first);
            $ledger->finish($run, $outcome, $this->now(), $failure);

            $row = $this->row($run->value);
            self::assertSame($outcome->value, $row['outcome']);
            self::assertSame($failure?->toString(), $row['error']);
        }
    }

    public function testRetriedFinishRejectsARunClosedWithAnotherResult(): void
    {
        [$ledger, $first] = $this->ledgerWithReplaceableConnection();
        $run = $ledger->claim($this->task('report'), $this->slot(), 'host-a', $this->now());
        self::assertNotNull($run);
        $this->closeRun($run, RunOutcome::Failed->value, 'exit code 3');

        $this->killConnection($first);

        try {
            $ledger->finish($run, RunOutcome::Succeeded, $this->now(), null);
            self::fail('Expected RunNotOpen.');
        } catch (RunNotOpen) {
            $row = $this->row($run->value);
            self::assertSame('failed', $row['outcome']);
            self::assertSame('exit code 3', $row['error']);
        }
    }

    public function testFinishWithoutReconnectRejectsAnAlreadyClosedRunEvenWithTheSameResult(): void
    {
        $ledger = $this->ledger($this->connection);
        $run = $ledger->claim($this->task('report'), $this->slot(), 'host-a', $this->now());
        self::assertNotNull($run);
        $ledger->finish($run, RunOutcome::Succeeded, $this->now(), null);

        $this->expectException(RunNotOpen::class);

        $ledger->finish($run, RunOutcome::Succeeded, $this->now(), null);
    }

    public function testQueryOutlastingTheReadTimeoutLosesTheConnection(): void
    {
        $this->withReadTimeout(2, function (): void {
            $connection = MySqlConnections::create();

            try {
                $connection->query('SELECT SLEEP(6)');
                self::fail('Expected the read timeout to end the query.');
            } catch (\PDOException $e) {
                // 2006 is one of the errors finish() reconnects after.
                self::assertSame(2006, $e->errorInfo[1] ?? null);
            }
        });
    }

    public function testFinishReconnectsAfterItsUpdateHitTheReadTimeout(): void
    {
        $this->withReadTimeout(2, function (): void {
            $blocker = MySqlConnections::create();
            $opened = 0;
            $firstConnectionId = 0;
            $ledger = new MySqlRunLedger(static function () use (&$opened, &$firstConnectionId, $blocker): \PDO {
                if (++$opened === 2) {
                    // The timed-out UPDATE still waits on the server; end it before releasing the row so it cannot win.
                    $blocker->exec(sprintf('KILL %d', $firstConnectionId));
                    $blocker->rollBack();
                }

                $connection = MySqlConnections::create();
                if ($opened === 1) {
                    $id = $connection->query('SELECT CONNECTION_ID()');
                    self::assertInstanceOf(\PDOStatement::class, $id);
                    $firstConnectionId = (int) $id->fetchColumn();
                }

                return $connection;
            });
            $run = $ledger->claim($this->task('report'), $this->slot(), 'host-a', $this->now());
            self::assertNotNull($run);
            $blocker->beginTransaction();
            $locked = $blocker->query(sprintf('SELECT id FROM scheduled_task_runs WHERE id = %d FOR UPDATE', $run->value));
            self::assertInstanceOf(\PDOStatement::class, $locked);
            $locked->fetchAll();

            $ledger->finish($run, RunOutcome::Succeeded, $this->now(), null);

            self::assertSame(2, $opened);
            self::assertSame('succeeded', $this->row($run->value)['outcome']);
        });
    }

    public function testReconnectedConnectionGetsSessionSetup(): void
    {
        $connections = [];
        $ledger = new MySqlRunLedger(static function () use (&$connections): \PDO {
            $connection = MySqlConnections::create();
            $connection->setAttribute(\PDO::ATTR_EMULATE_PREPARES, true);
            $connection->exec('SET NAMES latin1');
            $connection->exec('SET SESSION wait_timeout = 1');

            return $connections[] = $connection;
        });
        $run = $ledger->claim($this->task('report'), $this->slot(), 'host-a', $this->now());
        self::assertNotNull($run);

        sleep(2);
        $ledger->finish($run, RunOutcome::Failed, $this->now(), RunFailure::fromExitCode(1));

        self::assertCount(2, $connections);
        self::assertFalse($connections[1]->getAttribute(\PDO::ATTR_EMULATE_PREPARES));
        $charset = $connections[1]->query('SELECT @@character_set_client');
        self::assertInstanceOf(\PDOStatement::class, $charset);
        self::assertSame('utf8mb4', $charset->fetchColumn());
        self::assertSame('exit code 1', $this->row($run->value)['error']);
    }

    public function testClaimDoesNotReconnect(): void
    {
        $opened = 0;
        $ledger = new MySqlRunLedger(static function () use (&$opened): \PDO {
            ++$opened;
            $connection = MySqlConnections::create();
            $connection->exec('SET SESSION wait_timeout = 1');

            return $connection;
        });

        sleep(2);

        try {
            $ledger->claim($this->task('report'), $this->slot(), 'host-a', $this->now());
            self::fail('Expected the lost connection to propagate.');
        } catch (\PDOException) {
            self::assertSame(1, $opened);
            self::assertSame(0, $this->rowCount());
        }
    }

    /**
     * Holds an uncommitted claim on the slot so a concurrent insert on a live connection fails with a lock wait timeout (1205).
     */
    private function withBlockedSlot(\PDO $victim, \Closure $body): void
    {
        $victim->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $holder = MySqlConnections::create();
        $holder->beginTransaction();
        $holder->exec("INSERT INTO scheduled_task_runs (task_id, slot, host, started_at) VALUES ('report', '2026-12-03 08:00:00', 'holder', NOW(6))");

        try {
            $body();
        } finally {
            $holder->rollBack();
        }
    }

    /**
     * mysqlnd reads the timeout when a connection opens, so only connections created inside $body are affected.
     */
    private function withReadTimeout(int $seconds, \Closure $body): void
    {
        $previous = ini_get('mysqlnd.net_read_timeout');
        self::assertIsString($previous);
        ini_set('mysqlnd.net_read_timeout', (string) $seconds);

        try {
            $body();
        } finally {
            ini_set('mysqlnd.net_read_timeout', $previous);
        }
    }

    /**
     * @return array{MySqlRunLedger, \PDO} the ledger and its first connection; later connections are fresh
     */
    private function ledgerWithReplaceableConnection(): array
    {
        $first = MySqlConnections::create();
        $connections = [$first];
        $ledger = new MySqlRunLedger(static function () use (&$connections): \PDO {
            return array_shift($connections) ?? MySqlConnections::create();
        });

        return [$ledger, $first];
    }

    private function closeRun(RunId $run, string $outcome, ?string $error): void
    {
        MySqlConnections::create()
            ->prepare('UPDATE scheduled_task_runs SET outcome = ?, error = ?, finished_at = UTC_TIMESTAMP(6) WHERE id = ?')
            ->execute([$outcome, $error, $run->value]);
    }

    private function ledger(\PDO $connection): MySqlRunLedger
    {
        return new MySqlRunLedger(static fn(): \PDO => $connection);
    }

    private function rowCount(): int
    {
        $statement = MySqlConnections::create()->query('SELECT COUNT(*) FROM scheduled_task_runs');
        self::assertInstanceOf(\PDOStatement::class, $statement);

        return (int) $statement->fetchColumn();
    }

    private function task(string $id): TaskId
    {
        return TaskId::fromString($id);
    }

    private function slot(): ScheduledSlot
    {
        return ScheduledSlot::fromString('2026-12-03T08:00Z');
    }

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    /**
     * @return array<string, string|null>
     */
    private function row(int $id): array
    {
        $statement = MySqlConnections::create()->prepare('SELECT * FROM scheduled_task_runs WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($row);

        /** @var array<string, string|null> $row */
        return $row;
    }

    private function killConnection(\PDO $connection): void
    {
        $id = $connection->query('SELECT CONNECTION_ID()');
        self::assertInstanceOf(\PDOStatement::class, $id);
        $threadId = (int) $id->fetchColumn();
        $admin = MySqlConnections::create();
        $admin->exec('KILL ' . $threadId);

        for ($attempt = 0; $attempt < 40; ++$attempt) {
            $probe = $admin->query('SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID = ' . $threadId);
            self::assertInstanceOf(\PDOStatement::class, $probe);
            if ((int) $probe->fetchColumn() === 0) {
                return;
            }
            usleep(50_000);
        }

        self::fail('Connection was not killed.');
    }
}
