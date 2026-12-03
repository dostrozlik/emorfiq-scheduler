<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Support\Scheduling;

use Emorfiq\Scheduling\Domain\RunFailure;
use Emorfiq\Scheduling\Domain\RunId;
use Emorfiq\Scheduling\Domain\RunLedger;
use Emorfiq\Scheduling\Domain\RunNotOpen;
use Emorfiq\Scheduling\Domain\RunOutcome;
use Emorfiq\Scheduling\Domain\ScheduledSlot;
use Emorfiq\Scheduling\Domain\TaskId;

final class InMemoryRunLedger implements RunLedger
{
    /**
     * @var array<string, array{task: string, slot: string, outcome: ?RunOutcome, error: ?string}>
     */
    private array $rows = [];

    public function claim(TaskId $id, ScheduledSlot $slot, string $host, \DateTimeImmutable $startedAt): ?RunId
    {
        $key = $id->toString() . '|' . $slot->toString();

        if (isset($this->rows[$key])) {
            return null;
        }

        $this->rows[$key] = [
            'task' => $id->toString(),
            'slot' => $slot->toString(),
            'outcome' => null,
            'error' => null,
        ];

        return new RunId(count($this->rows));
    }

    public function finish(RunId $run, RunOutcome $outcome, \DateTimeImmutable $finishedAt, ?RunFailure $failure): void
    {
        $outcome->assertRecordable($failure);

        $key = array_keys($this->rows)[$run->value - 1] ?? null;

        if ($key === null || $this->rows[$key]['outcome'] !== null) {
            throw RunNotOpen::forRun($run);
        }

        $this->rows[$key]['outcome'] = $outcome;
        $this->rows[$key]['error'] = $failure?->toString();
    }

    /**
     * @return list<array{task: string, slot: string, outcome: ?RunOutcome, error: ?string}>
     */
    public function rows(): array
    {
        return array_values($this->rows);
    }
}
