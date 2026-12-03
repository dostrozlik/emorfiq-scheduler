<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Application;

use Emorfiq\Scheduling\Domain\ScheduledSlot;
use Emorfiq\Scheduling\Domain\TaskId;

interface WorkerLauncher
{
    public function start(TaskId $id, ScheduledSlot $slot): Worker;
}
