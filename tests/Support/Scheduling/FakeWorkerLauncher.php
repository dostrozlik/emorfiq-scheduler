<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Support\Scheduling;

use Emorfiq\Scheduling\Application\Worker;
use Emorfiq\Scheduling\Application\WorkerLauncher;
use Emorfiq\Scheduling\Domain\ScheduledSlot;
use Emorfiq\Scheduling\Domain\TaskId;

final class FakeWorkerLauncher implements WorkerLauncher
{
    public int $started = 0;

    /**
     * @param \Closure(): Worker $factory
     */
    public function __construct(
        private readonly \Closure $factory
    ) {}

    public function start(TaskId $id, ScheduledSlot $slot): Worker
    {
        ++$this->started;

        return ($this->factory)();
    }
}
