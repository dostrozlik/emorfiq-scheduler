<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Application;

use Emorfiq\Scheduling\Domain\JobContext;
use Emorfiq\Scheduling\Domain\ScheduledSlot;
use Emorfiq\Scheduling\Domain\TaskId;
use Emorfiq\Scheduling\Domain\TaskRegistry;

final readonly class JobExecutor
{
    public function __construct(
        private TaskRegistry $tasks,
        private JobFactory $factory,
    ) {}

    public function execute(TaskId $id, ScheduledSlot $slot): void
    {
        $task = $this->tasks->get($id);

        $this->factory->create($task->job)->run(new JobContext($id, $slot));
    }
}
