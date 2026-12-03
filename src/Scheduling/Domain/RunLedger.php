<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Domain;

interface RunLedger
{
    /**
     * Returns null when another host already claimed this task and slot.
     */
    public function claim(TaskId $id, ScheduledSlot $slot, string $host, \DateTimeImmutable $startedAt): ?RunId;

    public function finish(RunId $run, RunOutcome $outcome, \DateTimeImmutable $finishedAt, ?string $error): void;
}
