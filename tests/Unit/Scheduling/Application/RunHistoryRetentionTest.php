<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Unit\Scheduling\Application;

use Emorfiq\Scheduling\Application\RunHistoryRetention;
use Emorfiq\Tests\Support\Scheduling\FakeClock;
use Emorfiq\Tests\Support\Scheduling\RecordingRunHistoryPruner;
use Emorfiq\Tests\Support\Scheduling\SpyLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RunHistoryRetentionTest extends TestCase
{
    private RecordingRunHistoryPruner $pruner;

    private SpyLogger $logger;

    protected function setUp(): void
    {
        $this->pruner = new RecordingRunHistoryPruner(deleted: 42);
        $this->logger = new SpyLogger();
    }

    public function testPrunesRunsOlderThanTheConfiguredDaysInUtc(): void
    {
        $deleted = $this->retention(days: 90, batchSize: 5_000)->prune();

        self::assertSame(42, $deleted);
        self::assertCount(1, $this->pruner->calls);
        self::assertSame('2026-09-04T08:30:00+00:00', $this->pruner->calls[0]['before']->format(\DATE_ATOM));
        self::assertSame(5_000, $this->pruner->calls[0]['batchSize']);
    }

    public function testArgumentsOverrideTheConfiguredDefaults(): void
    {
        $this->retention(days: 90, batchSize: 5_000)->prune(1, 100);

        self::assertSame('2026-12-02T08:30:00+00:00', $this->pruner->calls[0]['before']->format(\DATE_ATOM));
        self::assertSame(100, $this->pruner->calls[0]['batchSize']);
    }

    public function testLogsTheBoundaryAndTheNumberOfDeletedRuns(): void
    {
        $this->retention(days: 30, batchSize: 5_000)->prune();

        $records = $this->logger->atLevel('info');
        self::assertCount(1, $records);
        self::assertSame('Run history pruned', $records[0]['message']);
        self::assertSame([
            'before' => '2026-11-03T08:30:00+00:00',
            'deleted' => 42,
        ], $records[0]['context']);
    }

    /**
     * @return iterable<string, array{int, int, string}>
     */
    public static function invalidSettings(): iterable
    {
        yield 'no days' => [0, 5_000, 'Retention (0 days) must be between 1 and 36500 days.'];
        yield 'more than a hundred years' => [36_501, 5_000, 'Retention (36501 days) must be between 1 and 36500 days.'];
        yield 'batch too small' => [90, 99, 'Batch size (99) must be between 100 and 50000.'];
        yield 'batch too large' => [90, 50_001, 'Batch size (50001) must be between 100 and 50000.'];
    }

    #[DataProvider('invalidSettings')]
    public function testRejectsInvalidDefaultsWhenBuilt(int $days, int $batchSize, string $message): void
    {
        try {
            $this->retention($days, $batchSize);
            self::fail('Expected InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
            self::assertSame($message, $e->getMessage());
        }
    }

    #[DataProvider('invalidSettings')]
    public function testRejectsInvalidArgumentsBeforePruning(int $days, int $batchSize, string $message): void
    {
        try {
            $this->retention(90, 5_000)->prune($days, $batchSize);
            self::fail('Expected InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
            self::assertSame($message, $e->getMessage());
        }

        self::assertSame([], $this->pruner->calls);
    }

    private function retention(int $days, int $batchSize): RunHistoryRetention
    {
        $clock = new FakeClock(new \DateTimeImmutable('2026-12-03 09:30:00', new \DateTimeZone('Europe/Prague')));

        return new RunHistoryRetention($this->pruner, $clock, $this->logger, $days, $batchSize);
    }
}
