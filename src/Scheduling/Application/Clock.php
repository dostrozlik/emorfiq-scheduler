<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Application;

use Psr\Clock\ClockInterface;

interface Clock extends ClockInterface
{
    public function sleep(int $milliseconds): void;

    /**
     * Milliseconds from an arbitrary origin that never jumps with wall-clock changes; only differences are meaningful.
     */
    public function monotonicMs(): int;
}
