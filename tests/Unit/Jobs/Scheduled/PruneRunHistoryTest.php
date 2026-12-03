<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Unit\Jobs\Scheduled;

use App\Jobs\Scheduled\PruneRunHistory;
use Emorfiq\Scheduling\Application\RunHistoryRetention;
use Emorfiq\Scheduling\Domain\JobContext;
use Emorfiq\Scheduling\Domain\ScheduledSlot;
use Emorfiq\Scheduling\Domain\TaskId;
use Emorfiq\Tests\Support\Scheduling\FakeClock;
use Emorfiq\Tests\Support\Scheduling\RecordingRunHistoryPruner;
use Emorfiq\Tests\Support\Scheduling\SpyLogger;
use PHPUnit\Framework\TestCase;

final class PruneRunHistoryTest extends TestCase
{
    public function testPrunesWithTheConfiguredRetention(): void
    {
        $pruner = new RecordingRunHistoryPruner();
        $clock = new FakeClock(new \DateTimeImmutable('2026-12-03 03:15:00', new \DateTimeZone('UTC')));
        $retention = new RunHistoryRetention($pruner, $clock, new SpyLogger(), 90, 5_000);

        new PruneRunHistory($retention)->run(new JobContext(TaskId::fromString('scheduler.prune-runs'), ScheduledSlot::fromString('2026-12-03T03:15Z')));

        self::assertCount(1, $pruner->calls);
        self::assertSame('2026-09-04T03:15:00+00:00', $pruner->calls[0]['before']->format(\DATE_ATOM));
        self::assertSame(5_000, $pruner->calls[0]['batchSize']);
    }
}
