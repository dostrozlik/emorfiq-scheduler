<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Infrastructure\Laravel;

use Emorfiq\Scheduling\Application\ScheduleRun;
use Emorfiq\Scheduling\Application\SupervisorCommand;
use Emorfiq\Scheduling\Domain\ScheduledTask;
use Emorfiq\Scheduling\Domain\Scheduler;
use Emorfiq\Scheduling\Domain\TaskRegistry;
use Illuminate\Console\Application;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ProcessUtils;

/**
 * Tasks may be scheduled before or after the Laravel Schedule is attached; once attached, a new task becomes an event
 * immediately.
 */
final class LaravelScheduler implements Scheduler
{
    private ?Schedule $schedule = null;

    private ?ScheduleRun $run = null;

    /**
     * Ids of the tasks already registered on the attached schedule.
     *
     * @var array<string, true>
     */
    private array $registered = [];

    public function __construct(
        private readonly TaskRegistry $tasks
    ) {}

    public function schedule(ScheduledTask $task): void
    {
        $this->tasks->add($task);
        $this->register($task);
    }

    public function tasks(): array
    {
        return $this->tasks->all();
    }

    /**
     * @throws \LogicException when the schedule is already attached with another run: its events carry that run's slot
     */
    public function registerWith(Schedule $schedule, ScheduleRun $run): void
    {
        if ($this->schedule === $schedule && $this->run !== $run) {
            throw new \LogicException('A Laravel schedule takes the tasks of one ScheduleRun only.');
        }

        if ($this->schedule !== $schedule) {
            $this->registered = [];
        }

        $this->schedule = $schedule;
        $this->run = $run;

        foreach ($this->tasks() as $task) {
            $this->register($task);
        }
    }

    private function register(ScheduledTask $task): void
    {
        $id = $task->id->toString();

        if ($this->schedule === null || $this->run === null || isset($this->registered[$id])) {
            return;
        }

        $this->registered[$id] = true;

        $this->schedule->exec($this->detachedSupervisor($task, $this->run))
            ->cron($task->cron->toString())
            ->timezone($task->timezone)
            // Laravel decides due-ness with its own later now(); skip the event if that already left the slot.
            ->when($this->run->isStillCurrent(...))
            ->name($id)
            ->appendOutputTo(storage_path('logs/scheduler.log'));
    }

    /**
     * A foreground event whose shell starts the supervisor in the background and returns at once. runInBackground()
     * would follow every task with a schedule:finish process, a second framework boot per task and host that only runs
     * after-callbacks; this scheduler uses none (after(), onSuccess() would run right after the start, not the task).
     */
    private function detachedSupervisor(ScheduledTask $task, ScheduleRun $run): string
    {
        $arguments = array_map(ProcessUtils::escapeArgument(...), SupervisorCommand::arguments($task->id, $run->slot()));

        return sprintf('(%s %s &)', Application::formatCommandString(SupervisorCommand::NAME), implode(' ', $arguments));
    }
}
