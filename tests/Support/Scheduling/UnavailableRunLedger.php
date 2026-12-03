<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Support\Scheduling;

use Emorfiq\Scheduling\Domain\RunFailure;
use Emorfiq\Scheduling\Domain\RunId;
use Emorfiq\Scheduling\Domain\RunLedger;
use Emorfiq\Scheduling\Domain\RunOutcome;
use Emorfiq\Scheduling\Domain\ScheduledSlot;
use Emorfiq\Scheduling\Domain\TaskId;

/**
 * A ledger whose claim() fails, like an unreachable database.
 */
final readonly class UnavailableRunLedger implements RunLedger
{
    public function __construct(
        private \Throwable $failure = new \RuntimeException('Ledger is unavailable.')
    ) {}

    public function claim(TaskId $id, ScheduledSlot $slot, string $host, \DateTimeImmutable $startedAt): ?RunId
    {
        throw $this->failure;
    }

    public function finish(RunId $run, RunOutcome $outcome, \DateTimeImmutable $finishedAt, ?RunFailure $failure): void
    {
        throw new \LogicException('finish() must not be called after a failed claim.');
    }
}
