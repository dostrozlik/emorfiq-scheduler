<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Support\Scheduling;

use Emorfiq\Scheduling\Application\Clock;

final class FakeClock implements Clock
{
    private int $monotonicMs = 0;

    public function __construct(
        private \DateTimeImmutable $now
    ) {}

    public function now(): \DateTimeImmutable
    {
        return $this->now;
    }

    public function sleep(int $milliseconds): void
    {
        $this->now = $this->now->modify(sprintf('+%d milliseconds', $milliseconds));
        $this->monotonicMs += $milliseconds;
    }

    public function monotonicMs(): int
    {
        return $this->monotonicMs;
    }

    // Steps the wall clock only, like an NTP correction.
    public function setWallTime(\DateTimeImmutable $now): void
    {
        $this->now = $now;
    }
}
