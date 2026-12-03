<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Integration\Scheduling\Laravel;

use Emorfiq\Scheduling\Application\Clock;
use Emorfiq\Tests\LaravelTestCase;
use Emorfiq\Tests\Support\MySqlConnections;
use Emorfiq\Tests\Support\Scheduling\FakeClock;
use Emorfiq\Tests\Support\Scheduling\SpyLogger;
use Illuminate\Contracts\Console\Kernel;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Output\BufferedOutput;

final class PruneRunsCommandTest extends LaravelTestCase
{
    private \PDO $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connection = MySqlConnections::create();
        $this->connection->exec('TRUNCATE TABLE scheduled_task_runs');
        $this->app->instance(Clock::class, new FakeClock(new \DateTimeImmutable('2026-12-03 08:00:00', new \DateTimeZone('UTC'))));
        foreach (['2026-09-04 07:59:00', '2026-09-04 08:00:00', '2026-12-01 08:00:00', '2026-12-02 08:00:00'] as $slot) {
            $this->connection->prepare("INSERT INTO scheduled_task_runs (task_id, slot, host, started_at) VALUES ('report', ?, 'host-a', ?)")
                ->execute([$slot, $slot]);
        }
    }

    public function testDefaultsToTheConfiguredRetention(): void
    {
        $logger = new SpyLogger();
        $this->app->instance(LoggerInterface::class, $logger);
        $output = '';

        self::assertSame(0, $this->prune([], $output));

        self::assertSame("Deleted 1 runs.\n", $output);
        self::assertSame(['2026-09-04 08:00:00', '2026-12-01 08:00:00', '2026-12-02 08:00:00'], $this->slots());
        self::assertSame([
            'before' => '2026-09-04T08:00:00+00:00',
            'deleted' => 1,
        ], $logger->atLevel('info')[0]['context']);
    }

    public function testDaysAndBatchOptionsOverrideTheConfiguration(): void
    {
        self::assertSame(0, $this->prune([
            '--days' => '1',
            '--batch' => '100',
        ]));

        self::assertSame(['2026-12-02 08:00:00'], $this->slots());
    }

    public function testDefaultRetentionSettings(): void
    {
        self::assertSame(90, config()->integer('scheduler.retention.days'));
        self::assertSame(5_000, config()->integer('scheduler.retention.batch_size'));
        self::assertSame(0, config()->integer('scheduler.retention.pause_ms'));
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function invalidOptions(): iterable
    {
        yield 'zero days' => [[
            '--days' => '0',
        ], 'Retention (0 days) must be between 1 and 36500 days.'];
        yield 'too many days' => [[
            '--days' => '36501',
        ], 'Retention (36501 days) must be between 1 and 36500 days.'];
        yield 'days not a number' => [[
            '--days' => 'ten',
        ], '--days must be a whole number, got "ten".'];
        yield 'negative days' => [[
            '--days' => '-5',
        ], '--days must be a whole number, got "-5".'];
        yield 'batch too small' => [[
            '--batch' => '10',
        ], 'Batch size (10) must be between 100 and 50000.'];
    }

    /**
     * @param array<string, string> $options
     */
    #[DataProvider('invalidOptions')]
    public function testInvalidOptionsExitTwoWithoutDeleting(array $options, string $message): void
    {
        $output = '';

        self::assertSame(2, $this->prune($options, $output));

        self::assertStringContainsString($message, $output);
        self::assertCount(4, $this->slots());
    }

    /**
     * @return iterable<string, array{string, mixed, string}>
     */
    public static function invalidConfiguration(): iterable
    {
        yield 'zero days' => ['scheduler.retention.days', 0, 'Retention (0 days) must be between 1 and 36500 days.'];
        yield 'batch too large' => ['scheduler.retention.batch_size', 50_001, 'Batch size (50001) must be between 100 and 50000.'];
        yield 'negative pause' => ['scheduler.retention.pause_ms', -1, 'The pause between batches (-1 ms) must not be negative.'];
        yield 'days not an integer' => ['scheduler.retention.days', 'ninety', 'must be an integer'];
    }

    #[DataProvider('invalidConfiguration')]
    public function testInvalidConfigurationExitsTwoWithOneLine(string $key, mixed $value, string $message): void
    {
        config()->set($key, $value);
        $output = '';

        self::assertSame(2, $this->prune([], $output));

        self::assertStringContainsString($message, $output);
        self::assertSame(1, substr_count($output, "\n"), $output);
        self::assertCount(4, $this->slots());
    }

    /**
     * @param array<string, string> $options
     */
    private function prune(array $options, string &$output = ''): int
    {
        $buffer = new BufferedOutput();
        $exitCode = $this->app->make(Kernel::class)->call('scheduler:prune-runs', $options, $buffer);
        $output = $buffer->fetch();

        return $exitCode;
    }

    /**
     * @return list<string>
     */
    private function slots(): array
    {
        $statement = $this->connection->query('SELECT slot FROM scheduled_task_runs ORDER BY slot');
        self::assertInstanceOf(\PDOStatement::class, $statement);

        /** @var list<string> */
        return $statement->fetchAll(\PDO::FETCH_COLUMN);
    }
}
