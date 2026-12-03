<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Domain;

interface RunLedger
{
    /**
     * Returns null when another host already claimed this task and slot.
     */
    public function claim(TaskId $id, ScheduledSlot $slot, string $host, \DateTimeImmutable $startedAt): ?RunId;

    /**
     * Records the result of a claimed run: a persisted outcome (RunOutcome::isPersisted()) with a failure for Failed
     * and none for Succeeded or SkippedOverlap, checked by RunOutcome::assertRecordable() before anything is written.
     * Stores the failure as RunFailure::toString(), so only an exception class, an exit code or a fixed label ever
     * reach the ledger.
     *
     * @throws \InvalidArgumentException when the outcome is not persisted or the failure does not fit it
     * @throws RunNotOpen when the run does not exist or already has an outcome
     */
    public function finish(RunId $run, RunOutcome $outcome, \DateTimeImmutable $finishedAt, ?RunFailure $failure): void;
}
