<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Application;

use Emorfiq\Scheduling\Domain\ScheduledSlot;

/**
 * One pass of a scheduler backend (schedule:run, crunz): every task it starts gets the same slot, and a backend must
 * skip a task once the clock has left that slot, or a task due in the next minute would run with the old slot and
 * again with the new one.
 */
final readonly class ScheduleRun
{
    private function __construct(
        private Clock $clock,
        private ScheduledSlot $slot,
    ) {}

    public static function start(Clock $clock): self
    {
        return new self($clock, ScheduledSlot::fromDateTime($clock->now()));
    }

    public function slot(): ScheduledSlot
    {
        return $this->slot;
    }

    public function isStillCurrent(): bool
    {
        return ScheduledSlot::fromDateTime($this->clock->now())->equals($this->slot);
    }
}
