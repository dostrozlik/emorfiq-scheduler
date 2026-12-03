<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Integration\Scheduling\Laravel;

use Emorfiq\Mutex\Domain\Mutex;
use Emorfiq\Mutex\Domain\MutexUnavailable;
use Emorfiq\Scheduling\Application\ShutdownSignal;
use Emorfiq\Scheduling\Application\SupervisorCommand;
use Emorfiq\Scheduling\Infrastructure\Laravel\RunTaskCommand;
use Emorfiq\Scheduling\Infrastructure\ShutdownFlag;
use Emorfiq\Tests\LaravelTestCase;
use Emorfiq\Tests\Support\MySqlConnections;
use Emorfiq\Tests\Support\RecordFile;
use Emorfiq\Tests\Support\Scheduling\SpyLogger;
use Illuminate\Contracts\Console\Kernel;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Output\BufferedOutput;

final class RunTaskCommandTest extends LaravelTestCase
{
    private \PDO $connection;

    private RecordFile $recordFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = MySqlConnections::create();
        $this->connection->exec('TRUNCATE TABLE scheduled_task_runs');
        $this->recordFile = RecordFile::create();
    }

    protected function tearDown(): void
    {
        $this->recordFile->delete();

        parent::tearDown();
    }

    public function testSuccessfulRunIsRecordedAndRepeatIsSkipped(): void
    {
        self::assertSame(0, $this->runTask('fixture.recording', '2026-12-03T08:00Z'));
        self::assertSame(0, $this->runTask('fixture.recording', '2026-12-03T08:00Z'));

        $rows = $this->rows();
        self::assertCount(1, $rows);
        self::assertSame('succeeded', $rows[0]['outcome']);
        self::assertSame("fixture.recording 2026-12-03T08:00Z\n", $this->recordFile->contents());
    }

    public function testBrokenDefinitionOfAnotherTaskDoesNotStopThisOne(): void
    {
        config()->set('scheduler.tasks_path', 'tests/EndToEnd/Fixtures/tasks-with-broken-definitions.php');

        self::assertSame(0, $this->runTask('fixture.recording', '2026-12-03T08:00Z'));

        self::assertSame('succeeded', $this->rows()[0]['outcome']);
        self::assertSame("fixture.recording 2026-12-03T08:00Z\n", $this->recordFile->contents());
    }

    public function testBrokenDefinitionOfTheTaskItselfFailsBeforeTheClaim(): void
    {
        config()->set('scheduler.tasks_path', 'tests/EndToEnd/Fixtures/tasks-with-broken-definitions.php');

        try {
            $this->runTask('fixture.never', '2026-12-03T08:00Z');
            self::fail('Expected InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringStartsWith('tasks[1].cron is invalid', $e->getMessage());
        }

        self::assertSame([], $this->rows());
    }

    public function testDuplicateIdsFailBeforeTheClaim(): void
    {
        config()->set('scheduler.tasks_path', 'tests/EndToEnd/Fixtures/tasks-with-duplicate-ids.php');

        try {
            $this->runTask('fixture.recording', '2026-12-03T08:00Z');
            self::fail('Expected InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('tasks[1].id duplicates tasks[0].id', $e->getMessage());
        }

        self::assertSame([], $this->rows());
    }

    public function testFailingJobExitsOneAndStoresOnlyExceptionClass(): void
    {
        self::assertSame(1, $this->runTask('fixture.failing', '2026-12-03T08:00Z'));

        $rows = $this->rows();
        self::assertCount(1, $rows);
        self::assertSame('failed', $rows[0]['outcome']);
        self::assertSame('RuntimeException (exit code 1)', $rows[0]['error']);
    }

    public function testLockedTaskIsRecordedFailedWhenMutexBackendIsUnreachable(): void
    {
        $this->useUnreachableRedis();
        $logger = new SpyLogger();
        $this->app->instance(LoggerInterface::class, $logger);

        $output = '';
        self::assertSame(1, $this->runTask('fixture.recording', '2026-12-03T08:00Z', $output));

        // The supervisor's record is the only log entry; the command reports just the class.
        self::assertSame(MutexUnavailable::class . "\n", $output);
        self::assertCount(1, $logger->records);
        self::assertSame('Task run aborted', $logger->records[0]['message']);

        $rows = $this->rows();
        self::assertCount(1, $rows);
        self::assertSame('failed', $rows[0]['outcome']);
        self::assertSame(MutexUnavailable::class, $rows[0]['error']);
        self::assertSame('', $this->recordFile->contents());
    }

    public function testSubscribesToTerminationSignalsWithoutExiting(): void
    {
        $command = $this->app->make(Kernel::class)->all()[SupervisorCommand::NAME];
        self::assertInstanceOf(RunTaskCommand::class, $command);
        $flag = $this->app->make(ShutdownFlag::class);

        self::assertSame([SIGTERM, SIGINT, SIGQUIT, SIGHUP], $command->getSubscribedSignals());
        self::assertFalse($flag->requested());

        self::assertFalse($command->handleSignal(SIGTERM, 128 + SIGTERM));
        self::assertTrue($flag->requested());
        self::assertSame($flag, $this->app->make(ShutdownSignal::class));
    }

    public function testShutdownBeforeClaimExitsOneWithoutLedgerRow(): void
    {
        $this->app->make(ShutdownFlag::class)->request();

        self::assertSame(1, $this->runTask('fixture.recording', '2026-12-03T08:00Z'));

        self::assertSame([], $this->rows());
        self::assertSame('', $this->recordFile->contents());
    }

    public function testTaskWithoutLockRunsWhenMutexBackendIsUnreachable(): void
    {
        $this->useUnreachableRedis();

        self::assertSame(0, $this->runTask('fixture.unlocked', '2026-12-03T08:00Z'));

        $rows = $this->rows();
        self::assertCount(1, $rows);
        self::assertSame('succeeded', $rows[0]['outcome']);
        self::assertSame("fixture.unlocked 2026-12-03T08:00Z\n", $this->recordFile->contents());
    }

    public function testUnknownTaskExitsTwoWithoutLedgerRow(): void
    {
        $output = '';
        self::assertSame(2, $this->runTask('no.such-task', '2026-12-03T08:00Z', $output));
        self::assertStringContainsString('no.such-task', $output);

        self::assertSame([], $this->rows());
    }

    public function testInvalidSlotExitsTwoWithoutLedgerRow(): void
    {
        $output = '';
        self::assertSame(2, $this->runTask('fixture.recording', '2026-12-03 08:00', $output));

        self::assertStringContainsString('2026-12-03 08:00', $output);
        self::assertSame([], $this->rows());
    }

    public function testInvalidInputIsRejectedEvenWhenDatabaseIsUnreachable(): void
    {
        config()->set('scheduler.mysql.host', 'unreachable.invalid');

        $output = '';
        self::assertSame(2, $this->runTask('fixture.recording', '2026-12-03 08:00', $output));
        self::assertStringContainsString('2026-12-03 08:00', $output);
    }

    public function testMySqlReadTimeoutIsSetBeforeTheSupervisorIsBuilt(): void
    {
        config()->set('scheduler.mysql.read_timeout_s', 7);
        $seenWhileBuilding = null;
        // The supervisor's dependencies, the ledger connection included, are built only after the timeout is set.
        $this->app->extend(Mutex::class, static function (Mutex $mutex) use (&$seenWhileBuilding): Mutex {
            $seenWhileBuilding = ini_get('mysqlnd.net_read_timeout');

            return $mutex;
        });

        self::assertSame(0, $this->runTask('fixture.recording', '2026-12-03T08:00Z'));

        self::assertSame('7', $seenWhileBuilding);
        self::assertSame('7', ini_get('mysqlnd.net_read_timeout'));
    }

    public function testDefaultMySqlReadTimeoutIsFifteenSeconds(): void
    {
        self::assertSame(0, $this->runTask('fixture.recording', '2026-12-03T08:00Z'));

        self::assertSame('15', ini_get('mysqlnd.net_read_timeout'));
    }

    public function testMySqlReadTimeoutBelowFiveSecondsIsRejectedBeforeTheClaim(): void
    {
        config()->set('scheduler.mysql.read_timeout_s', 4);
        $readTimeout = ini_get('mysqlnd.net_read_timeout');

        try {
            $this->runTask('fixture.recording', '2026-12-03T08:00Z');
            self::fail('Expected InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('scheduler.mysql.read_timeout_s', $e->getMessage());
        }

        self::assertSame([], $this->rows());
        self::assertSame($readTimeout, ini_get('mysqlnd.net_read_timeout'));
    }

    public function testMutexMisconfigurationFailsBeforeTheClaim(): void
    {
        config()->set('scheduler.mutex', 'redis');
        config()->set('scheduler.redis.prefix', '');

        try {
            $this->runTask('fixture.recording', '2026-12-03T08:00Z');
            self::fail('Expected InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('scheduler.redis.prefix', $e->getMessage());
        }

        self::assertSame([], $this->rows());
    }

    public function testInvalidPollIntervalFailsBeforeTheClaim(): void
    {
        config()->set('scheduler.supervisor.poll_interval_ms', 0);

        try {
            $this->runTask('fixture.recording', '2026-12-03T08:00Z');
            self::fail('Expected InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('poll interval', $e->getMessage());
        }

        self::assertSame([], $this->rows());
        self::assertSame('', $this->recordFile->contents());
    }

    public function testInvalidTaskIdExitsTwoWithoutLedgerRow(): void
    {
        self::assertSame(2, $this->runTask('Bad Id', '2026-12-03T08:00Z'));

        self::assertSame([], $this->rows());
    }

    private function useUnreachableRedis(): void
    {
        config()->set('scheduler.mutex', 'redis');
        config()->set('scheduler.redis.port', 1);
    }

    private function runTask(string $taskId, string $slot, string &$output = ''): int
    {
        $buffer = new BufferedOutput();
        $exitCode = $this->app->make(Kernel::class)->call(SupervisorCommand::NAME, [
            'taskId' => $taskId,
            'slot' => $slot,
        ], $buffer);
        $output = $buffer->fetch();

        return $exitCode;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(): array
    {
        $statement = $this->connection->query('SELECT * FROM scheduled_task_runs');
        self::assertNotFalse($statement);

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);

        return $rows;
    }
}
