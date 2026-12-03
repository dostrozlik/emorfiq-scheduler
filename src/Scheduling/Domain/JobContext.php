<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Domain;

final readonly class JobContext
{
    public function __construct(
        public TaskId $taskId,
        public ScheduledSlot $slot,
    ) {}
}
