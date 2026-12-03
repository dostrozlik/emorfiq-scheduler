<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Domain;

/**
 * Tasks may be scheduled at any time while the application boots. Every process (the scheduler pass, the supervisor,
 * the worker) must schedule the same definitions, because a run looks its task up by id; schedule them in one place,
 * such as a service provider, never ad hoc.
 */
interface Scheduler
{
    /**
     * @throws DuplicateTask when a task with the same id is already scheduled
     */
    public function schedule(ScheduledTask $task): void;

    /**
     * @return list<ScheduledTask>
     */
    public function tasks(): array;
}
