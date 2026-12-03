<?php

declare(strict_types=1);

namespace Emorfiq\Tests\EndToEnd;

use Emorfiq\Tests\EndToEnd\Fixtures\Jobs\LongJob;
use Emorfiq\Tests\EndToEnd\Fixtures\Jobs\RecordingJob;
use Emorfiq\Tests\Support\MySqlConnections;
use Emorfiq\Tests\Support\RecordFile;
use Emorfiq\Tests\Support\RedisConnections;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class ScheduleRunTest extends TestCase
{
    private const int TASK_COUNT = 5;

    private const int DEADLINE_SECONDS = 20;

    private const int MINUTE_ATTEMPTS = 3;

    private \PDO $connection;

    private RecordFile $recordFile;

    private ?string $tasksFile = null;

    protected function setUp(): void
    {
        // The test truncates the ledger, so refuse to run against anything but the test database.
        self::assertSame('scheduler_test', getenv('DB_DATABASE'));

        $this->awaitNoTaskProcesses();
        $this->connection = MySqlConnections::create();
        $this->connection->exec('TRUNCATE TABLE scheduled_task_runs');
        $this->recordFile = RecordFile::create();
    }

    protected function tearDown(): void
    {
        // A finished ledger row precedes the lock release, so let workers exit before the next test.
        $this->awaitNoTaskProcesses();
        $this->deleteTasksFile();
        $this->recordFile->delete();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function mutexBackends(): iterable
    {
        yield 'mysql' => ['mysql'];
        yield 'redis' => ['redis'];
    }

    #[DataProvider('mutexBackends')]
    public function testScheduleRunExecutesDueTasksInBackground(string $mutex): void
    {
        $slot = $this->currentSlot();

        $this->scheduleRun($mutex)->mustRun();
        $this->awaitSlowTaskLockIn($mutex);
        $rows = $this->awaitFinishedRows();

        self::assertSame('succeeded', $rows['fixture.recording']['outcome']);
        self::assertSame('succeeded', $rows['fixture.unlocked']['outcome']);
        self::assertSame('failed', $rows['fixture.failing']['outcome']);
        self::assertSame('RuntimeException (exit code 1)', $rows['fixture.failing']['error']);
        self::assertStringContainsString(sprintf("fixture.recording %s\n", $slot), $this->recordFile->contents());
    }

    #[DataProvider('mutexBackends')]
    public function testConcurrentScheduleRunsExecuteEachTaskOncePerSlot(string $mutex): void
    {
        $slot = $this->currentSlot();

        $first = $this->scheduleRun($mutex);
        $second = $this->scheduleRun($mutex);
        $first->start();
        $second->start();
        $first->wait();
        $second->wait();

        foreach ([$first, $second] as $process) {
            self::assertTrue($process->isSuccessful(), $process->getOutput() . $process->getErrorOutput());
            foreach (['fixture.recording', 'fixture.failing', 'fixture.noisy', 'fixture.slow', 'fixture.unlocked'] as $taskId) {
                self::assertStringContainsString(sprintf("scheduler:run-task '%s'", $taskId), $process->getOutput());
            }
        }

        $this->awaitFinishedRows();
        // Give a late-starting loser time to attempt its claim before counting.
        sleep(1);

        $taskIds = array_column($this->fetchRows('SELECT task_id FROM scheduled_task_runs'), 'task_id');
        self::assertCount(self::TASK_COUNT, $taskIds);
        self::assertCount(self::TASK_COUNT, array_unique($taskIds));
        self::assertSame(1, substr_count($this->recordFile->contents(), 'fixture.recording '));
        self::assertSame(1, substr_count($this->recordFile->contents(), sprintf('fixture.recording %s', $slot)));
        self::assertSame(1, substr_count($this->recordFile->contents(), 'fixture.slow '));
        self::assertSame(1, substr_count($this->recordFile->contents(), 'fixture.unlocked '));
    }

    public function testScheduleRunDetachesTheSupervisorWithoutAScheduleFinishProcess(): void
    {
        $this->tasksFile = $this->writeTasksFile([
            [
                'id' => 'e2e.long',
                'cron' => '* * * * *',
                'job' => LongJob::class,
            ],
        ]);

        try {
            $started = microtime(true);
            $this->scheduleRun('redis', $this->tasksFile)->mustRun();
            $elapsed = microtime(true) - $started;

            self::assertLessThan(LongJob::SECONDS / 2, $elapsed, 'schedule:run must not wait for its tasks.');
            $this->awaitProcess('scheduler:execute-job');
            self::assertSame([], $this->processIds('schedule:finish'), 'no schedule:finish may follow a task');
        } finally {
            // The supervisor stops its worker and records the interrupted run.
            foreach ($this->processIds('scheduler:run-task') as $pid) {
                posix_kill($pid, SIGTERM);
            }
        }

        $this->awaitNoTaskProcesses();
        $rows = $this->fetchRows('SELECT task_id, outcome, error FROM scheduled_task_runs');
        self::assertSame([[
            'task_id' => 'e2e.long',
            'outcome' => 'failed',
            'error' => 'interrupted by shutdown',
        ]], $rows);
    }

    public function testBrokenDefinitionStopsScheduleRunBeforeAnyTaskStarts(): void
    {
        $process = $this->scheduleRun('mysql', 'tests/EndToEnd/Fixtures/tasks-with-broken-definitions.php');
        $process->run();

        self::assertNotSame(0, $process->getExitCode());
        self::assertStringContainsString('tasks[1].cron is invalid', $process->getOutput() . $process->getErrorOutput());
        self::assertStringNotContainsString('scheduler:run-task', $process->getOutput());
        $this->awaitNoTaskProcesses();
        self::assertSame([], $this->fetchRows('SELECT task_id, outcome, error FROM scheduled_task_runs'));
        self::assertSame('', $this->recordFile->contents());
    }

    public function testRunsOnlyTasksDueInTheCurrentMinuteOfTheirTimezone(): void
    {
        $attempt = 0;

        do {
            if ($attempt++ > 0) {
                // The previous run crossed a minute boundary, so due-ness was decided in either minute; start over.
                $this->awaitNoTaskProcesses();
                $this->deleteTasksFile();
                $this->connection->exec('TRUNCATE TABLE scheduled_task_runs');
                $this->recordFile->clear();
            }

            $minute = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            // Supervisors and workers load the same file, so it outlives the test's processes (tearDown).
            $this->tasksFile = $this->writeTasksDueAt($minute);
            $this->scheduleRun('mysql', $this->tasksFile)->mustRun();
            $crossed = gmdate('Y-m-d H:i') !== $minute->format('Y-m-d H:i');
        } while ($crossed && $attempt < self::MINUTE_ATTEMPTS);

        self::assertFalse($crossed, sprintf('All %d attempts crossed a minute boundary.', self::MINUTE_ATTEMPTS));
        $slot = $minute->format('Y-m-d\TH:i\Z');
        $this->awaitNoTaskProcesses();

        $rows = $this->fetchRows('SELECT task_id, outcome, error FROM scheduled_task_runs ORDER BY task_id');
        self::assertSame(['e2e.due-in-tokyo', 'e2e.due-in-utc'], array_column($rows, 'task_id'));
        self::assertSame(['succeeded', 'succeeded'], array_column($rows, 'outcome'));
        $records = explode("\n", trim($this->recordFile->contents()));
        sort($records);
        self::assertSame([sprintf('e2e.due-in-tokyo %s', $slot), sprintf('e2e.due-in-utc %s', $slot)], $records);
    }

    /**
     * Writes four tasks for the minute of $now: (a) due in UTC, (b) an hour later in UTC, (c) due in Asia/Tokyo (UTC+9,
     * no DST), (d) the cron of (c) read in UTC.
     */
    private function writeTasksDueAt(\DateTimeImmutable $now): string
    {
        $minute = (int) $now->format('i');
        $hour = (int) $now->format('G');
        $tokyoHour = (int) $now->setTimezone(new \DateTimeZone('Asia/Tokyo'))->format('G');
        $tasks = [
            [
                'id' => 'e2e.due-in-utc',
                'cron' => sprintf('%d %d * * *', $minute, $hour),
                'job' => RecordingJob::class,
            ],
            [
                'id' => 'e2e.next-hour-in-utc',
                'cron' => sprintf('%d %d * * *', $minute, ($hour + 1) % 24),
                'job' => RecordingJob::class,
            ],
            [
                'id' => 'e2e.due-in-tokyo',
                'cron' => sprintf('%d %d * * *', $minute, $tokyoHour),
                'job' => RecordingJob::class,
                'timezone' => 'Asia/Tokyo',
            ],
            [
                'id' => 'e2e.tokyo-cron-in-utc',
                'cron' => sprintf('%d %d * * *', $minute, $tokyoHour),
                'job' => RecordingJob::class,
            ],
        ];

        return $this->writeTasksFile($tasks);
    }

    /**
     * @param list<array<string, string>> $tasks
     */
    private function writeTasksFile(array $tasks): string
    {
        $path = tempnam(sys_get_temp_dir(), 'tasks');
        self::assertIsString($path);
        file_put_contents($path, '<?php return ' . var_export($tasks, true) . ';');

        return $path;
    }

    private function deleteTasksFile(): void
    {
        if ($this->tasksFile !== null) {
            unlink($this->tasksFile);
            $this->tasksFile = null;
        }
    }

    private function scheduleRun(string $mutex, ?string $tasksFile = null): Process
    {
        // Supervisors started by schedule:run inherit its environment.
        $env = [
            'SCHEDULER_MUTEX' => $mutex,
        ];
        if ($tasksFile !== null) {
            $env['SCHEDULER_TASKS_PATH'] = $tasksFile;
        }

        return new Process([PHP_BINARY, 'artisan', 'schedule:run'], null, $env);
    }

    /**
     * The slow job holds its lock for about two seconds, long enough to see which backend the supervisor used.
     */
    private function awaitSlowTaskLockIn(string $mutex): void
    {
        $deadline = microtime(true) + self::DEADLINE_SECONDS;

        while (! $this->slowTaskLockIsHeldIn($mutex)) {
            if (microtime(true) >= $deadline) {
                self::fail(sprintf('The slow task never held its lock in %s.', $mutex));
            }

            usleep(50_000);
        }
    }

    private function slowTaskLockIsHeldIn(string $mutex): bool
    {
        if ($mutex === 'redis') {
            return RedisConnections::create()->exists('scheduler:mutex:task.fixture.slow') === 1;
        }

        $statement = $this->connection->prepare('SELECT IS_USED_LOCK(?) IS NOT NULL');
        $statement->execute([sha1(getenv('DB_DATABASE') . "\0task.fixture.slow")]);

        return (int) $statement->fetchColumn() === 1;
    }

    /**
     * Both runs must land in one minute, so wait out the end of the current one.
     */
    private function currentSlot(): string
    {
        if ((int) gmdate('s') >= 50) {
            sleep(61 - (int) gmdate('s'));
        }

        return gmdate('Y-m-d\TH:i\Z');
    }

    private function awaitNoTaskProcesses(): void
    {
        $deadline = microtime(true) + self::DEADLINE_SECONDS;

        while ($this->taskProcessIsRunning()) {
            if (microtime(true) >= $deadline) {
                self::fail('scheduler:run-task processes are still running.');
            }

            usleep(250_000);
        }
    }

    private function taskProcessIsRunning(): bool
    {
        return $this->processIds('scheduler:run-task') !== [];
    }

    private function awaitProcess(string $command): void
    {
        $deadline = microtime(true) + self::DEADLINE_SECONDS;

        while ($this->processIds($command) === []) {
            if (microtime(true) >= $deadline) {
                self::fail(sprintf('No %s process started.', $command));
            }

            usleep(50_000);
        }
    }

    /**
     * @return list<int>
     */
    private function processIds(string $command): array
    {
        $files = glob('/proc/[0-9]*/cmdline');
        self::assertIsArray($files);
        $ids = [];

        foreach ($files as $file) {
            $cmdline = @file_get_contents($file);
            if ($cmdline !== false && str_contains($cmdline, $command)) {
                $ids[] = (int) basename(dirname($file));
            }
        }

        return $ids;
    }

    /**
     * @return array<string, array{outcome: string, error: string|null}>
     */
    private function awaitFinishedRows(): array
    {
        $deadline = microtime(true) + self::DEADLINE_SECONDS;

        do {
            $rows = [];
            $finished = $this->fetchRows('SELECT task_id, outcome, error FROM scheduled_task_runs WHERE outcome IS NOT NULL');
            foreach ($finished as $row) {
                $rows[$row['task_id']] = [
                    'outcome' => (string) $row['outcome'],
                    'error' => $row['error'],
                ];
            }

            if (count($rows) === self::TASK_COUNT) {
                return $rows;
            }

            usleep(250_000);
        } while (microtime(true) < $deadline);

        self::fail(sprintf('Only %d of %d tasks finished within %d s.', count($rows), self::TASK_COUNT, self::DEADLINE_SECONDS));
    }

    /**
     * @return list<array{task_id: string, outcome: string|null, error: string|null}>
     */
    private function fetchRows(string $sql): array
    {
        $statement = $this->connection->query($sql);
        self::assertInstanceOf(\PDOStatement::class, $statement);

        /** @var list<array{task_id: string, outcome: string|null, error: string|null}> */
        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }
}
