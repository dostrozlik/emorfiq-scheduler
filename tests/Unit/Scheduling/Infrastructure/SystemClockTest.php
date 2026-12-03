<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Unit\Scheduling\Infrastructure;

use Emorfiq\Scheduling\Infrastructure\SystemClock;
use PHPUnit\Framework\TestCase;

final class SystemClockTest extends TestCase
{
    public function testNowIsUtc(): void
    {
        self::assertSame('UTC', new SystemClock()->now()->getTimezone()->getName());
    }

    public function testMonotonicTimeAdvancesBySleep(): void
    {
        $clock = new SystemClock();
        $before = $clock->monotonicMs();

        $clock->sleep(50);

        $elapsed = $clock->monotonicMs() - $before;
        self::assertGreaterThanOrEqual(50, $elapsed);
        self::assertLessThan(1_000, $elapsed);
    }
}
