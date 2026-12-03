<?php

declare(strict_types=1);

namespace Emorfiq\Tests\EndToEnd;

use Emorfiq\Tests\Support\MySqlConnections;
use Emorfiq\Tests\Support\RecordFile;
use Emorfiq\Tests\Support\RedisConnections;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class RunTaskSignalTest extends TestCase
{
    private const int DEADLINE_SECONDS = 20;

    private \PDO $connection;

    private RecordFile $recordFile;

    protected function setUp(): void
    {
        // The test truncates the ledger, so refuse to run against anything but the test database.
        self::assertSame('scheduler_test', getenv('DB_DATABASE'));

        $this->await(fn(): bool => ! $this->processIsRunning('scheduler:run-task'), 'scheduler:run-task processes are still running.');
        $this->connection = MySqlConnections::create();
        $this->connection->exec('TRUNCATE TABLE scheduled_task_runs');
        $this->recordFile = RecordFile::create();
    }

    protected function tearDown(): void
    {
        $this->recordFile->delete();
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function signals(): iterable
    {
        yield 'SIGTERM, mysql' => ['mysql', SIGTERM];
        yield 'SIGTERM, redis' => ['redis', SIGTERM];
        yield 'SIGINT, redis' => ['redis', SIGINT];
        yield 'SIGQUIT, mysql' => ['mysql', SIGQUIT];
        yield 'SIGHUP, redis' => ['redis', SIGHUP];
    }

    #[DataProvider('signals')]
    public function testSignalStopsWorkerAndRecordsInterruptedRun(string $mutex, int $signal): void
    {
        $supervisor = new Process([PHP_BINARY, 'artisan', 'scheduler:run-task', 'fixture.slow', gmdate('Y-m-d\TH:i\Z')], null, [
            'SCHEDULER_MUTEX' => $mutex,
        ]);
        $supervisor->start();

        // The worker starts only after the slot is claimed and the lock taken.
        $this->await(fn(): bool => $this->processIsRunning('scheduler:execute-job'), 'The worker never started.');
        $supervisor->signal($signal);
        $supervisor->wait();

        self::assertSame(1, $supervisor->getExitCode(), $supervisor->getErrorOutput());
        $rows = $this->rows();
        self::assertCount(1, $rows);
        self::assertSame('failed', $rows[0]['outcome']);
        self::assertSame('interrupted by shutdown', $rows[0]['error']);
        self::assertFalse($this->processIsRunning('scheduler:execute-job'), 'The worker must not outlive its supervisor.');
        self::assertFalse($this->slowTaskLockIsHeldIn($mutex));
        self::assertSame('', $this->recordFile->contents());
    }

    /**
     * @param \Closure(): bool $condition
     */
    private function await(\Closure $condition, string $failure): void
    {
        $deadline = microtime(true) + self::DEADLINE_SECONDS;

        while (! $condition()) {
            if (microtime(true) >= $deadline) {
                self::fail($failure);
            }

            usleep(50_000);
        }
    }

    private function processIsRunning(string $command): bool
    {
        $files = glob('/proc/[0-9]*/cmdline');
        self::assertIsArray($files);

        foreach ($files as $file) {
            $cmdline = @file_get_contents($file);
            if ($cmdline !== false && str_contains($cmdline, $command)) {
                return true;
            }
        }

        return false;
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
     * @return list<array{outcome: string|null, error: string|null}>
     */
    private function rows(): array
    {
        $statement = $this->connection->query('SELECT outcome, error FROM scheduled_task_runs');
        self::assertInstanceOf(\PDOStatement::class, $statement);

        /** @var list<array{outcome: string|null, error: string|null}> */
        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }
}
