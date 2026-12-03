<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Infrastructure;

use Emorfiq\Scheduling\Application\Clock;

final readonly class SystemClock implements Clock
{
    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    public function sleep(int $milliseconds): void
    {
        usleep($milliseconds * 1000);
    }

    public function monotonicMs(): int
    {
        return intdiv(hrtime(true), 1_000_000);
    }
}
