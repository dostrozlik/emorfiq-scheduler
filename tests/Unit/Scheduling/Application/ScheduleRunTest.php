<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Unit\Scheduling\Application;

use Emorfiq\Scheduling\Application\ScheduleRun;
use Emorfiq\Tests\Support\Scheduling\FakeClock;
use PHPUnit\Framework\TestCase;

final class ScheduleRunTest extends TestCase
{
    public function testCapturesTheCurrentUtcMinuteOnce(): void
    {
        $clock = new FakeClock(new \DateTimeImmutable('2026-12-03T09:00:59.900+01:00'));

        $run = ScheduleRun::start($clock);
        $clock->sleep(200);

        self::assertSame('2026-12-03T08:00Z', $run->slot()->toString());
    }

    public function testIsStillCurrentWithinTheSlotMinute(): void
    {
        $clock = new FakeClock(new \DateTimeImmutable('2026-12-03T08:00:00Z'));
        $run = ScheduleRun::start($clock);

        $clock->sleep(59_999);

        self::assertTrue($run->isStillCurrent());
    }

    public function testIsNoLongerCurrentOnceTheClockLeavesTheSlot(): void
    {
        $clock = new FakeClock(new \DateTimeImmutable('2026-12-03T08:00:59Z'));
        $run = ScheduleRun::start($clock);

        $clock->sleep(1_000);

        self::assertFalse($run->isStillCurrent());
    }

    public function testIsNoLongerCurrentAfterTheWallClockStepsBack(): void
    {
        $clock = new FakeClock(new \DateTimeImmutable('2026-12-03T08:00:00Z'));
        $run = ScheduleRun::start($clock);

        $clock->setWallTime(new \DateTimeImmutable('2026-12-03T07:59:59Z'));

        self::assertFalse($run->isStillCurrent());
    }
}
