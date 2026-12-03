<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Unit\Jobs\Scheduled;

use App\Jobs\Scheduled\GenerateSlowReport;
use Emorfiq\Scheduling\Domain\JobContext;
use Emorfiq\Scheduling\Domain\ScheduledSlot;
use Emorfiq\Scheduling\Domain\TaskId;
use Emorfiq\Tests\Support\Scheduling\FakeClock;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

final class GenerateSlowReportTest extends TestCase
{
    public function testLogsOnlyAfterSleepingOneHundredFiftySeconds(): void
    {
        $start = new \DateTimeImmutable('2026-12-03 08:00:00', new \DateTimeZone('UTC'));
        $clock = new FakeClock($start);
        $logger = new class($clock) extends AbstractLogger {
            /** @var list<array{message: string, at: \DateTimeImmutable}> */
            public array $records = [];

            public function __construct(
                private readonly FakeClock $clock
            ) {}

            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [
                    'message' => (string) $message,
                    'at' => $this->clock->now(),
                ];
            }
        };

        new GenerateSlowReport($logger, $clock)->run(new JobContext(TaskId::fromString('demo.slow-report'), ScheduledSlot::fromString('2026-12-03T08:00Z')));

        self::assertCount(1, $logger->records);
        self::assertSame('slow report generated for 2026-12-03T08:00Z', $logger->records[0]['message']);
        self::assertSame('2026-12-03 08:02:30', $logger->records[0]['at']->format('Y-m-d H:i:s'));
    }
}
