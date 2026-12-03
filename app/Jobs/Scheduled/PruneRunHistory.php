<?php

declare(strict_types=1);

namespace App\Jobs\Scheduled;

use Emorfiq\Scheduling\Application\RunHistoryRetention;
use Emorfiq\Scheduling\Domain\Job;
use Emorfiq\Scheduling\Domain\JobContext;

/**
 * Keeps the scheduler's own run history to scheduler.retention.days.
 */
final readonly class PruneRunHistory implements Job
{
    public function __construct(
        private RunHistoryRetention $retention
    ) {}

    public function run(JobContext $context): void
    {
        $this->retention->prune();
    }
}
