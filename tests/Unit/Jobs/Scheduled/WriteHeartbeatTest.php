<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Unit\Jobs\Scheduled;

use App\Jobs\Scheduled\WriteHeartbeat;
use Emorfiq\Scheduling\Domain\JobContext;
use Emorfiq\Scheduling\Domain\ScheduledSlot;
use Emorfiq\Scheduling\Domain\TaskId;
use Emorfiq\Tests\Support\Scheduling\SpyLogger;
use PHPUnit\Framework\TestCase;

final class WriteHeartbeatTest extends TestCase
{
    public function testLogsOneInfoLineWithSlot(): void
    {
        $logger = new SpyLogger();

        new WriteHeartbeat($logger)->run(new JobContext(TaskId::fromString('demo.heartbeat'), ScheduledSlot::fromString('2026-12-03T08:00Z')));

        $records = $logger->atLevel('info');
        self::assertCount(1, $records);
        self::assertSame('heartbeat 2026-12-03T08:00Z', $records[0]['message']);
        self::assertCount(1, $logger->records);
    }
}
