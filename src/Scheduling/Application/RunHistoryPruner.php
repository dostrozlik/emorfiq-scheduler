<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Application;

interface RunHistoryPruner
{
    /**
     * Deletes every run whose slot is before $before, whatever its outcome (an open run that old is long dead), in
     * batches of at most $batchSize rows; returns how many runs were deleted. An implementation may keep recent runs
     * that a host clock running ahead would put before $before.
     *
     * @throws \InvalidArgumentException when $batchSize is less than 1
     */
    public function prune(\DateTimeImmutable $before, int $batchSize): int;
}
