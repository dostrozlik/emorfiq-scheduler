<?php

declare(strict_types=1);

use App\Jobs\Scheduled\GenerateSlowReport;
use App\Jobs\Scheduled\PruneRunHistory;
use App\Jobs\Scheduled\WriteHeartbeat;

/**
 * @return list<array{id: string, cron: string, job: class-string<\Emorfiq\Scheduling\Domain\Job>, timezone?: string, prevent_overlap?: bool}>
 */
return [
    [
        'id' => 'demo.heartbeat',
        'cron' => '* * * * *',
        'job' => WriteHeartbeat::class,
    ],
    // Outlives its 2-minute period, so the next slot shows overlap skipping and lease renewal.
    [
        'id' => 'demo.slow-report',
        'cron' => '*/2 * * * *',
        'job' => GenerateSlowReport::class,
    ],
    // The scheduler maintains its own run history (scheduler.retention).
    [
        'id' => 'scheduler.prune-runs',
        'cron' => '15 3 * * *',
        'job' => PruneRunHistory::class,
    ],
];
