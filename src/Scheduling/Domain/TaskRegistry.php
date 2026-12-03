<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Domain;

final class TaskRegistry
{
    /**
     * Tasks by id in registration order; a deferred definition is replaced by its task once built. Ids made only of
     * digits become integer keys.
     *
     * @var array<array-key, ScheduledTask|\Closure(): ScheduledTask>
     */
    private array $tasks = [];

    public function add(ScheduledTask $task): void
    {
        $this->register($task->id, $task);
    }

    /**
     * Registers a task whose definition is built, and so validated, only when it is first needed: get() builds just
     * that task, all() builds every task. A process that runs one task (supervisor, worker) pays only for that one,
     * while a scheduler pass still validates all of them before it starts any.
     *
     * @param \Closure(): ScheduledTask $definition must build the task with this id
     */
    public function defer(TaskId $id, \Closure $definition): void
    {
        $this->register($id, $definition);
    }

    public function get(TaskId $id): ScheduledTask
    {
        if (! isset($this->tasks[$id->toString()])) {
            throw UnknownTask::forId($id);
        }

        return $this->build($id->toString());
    }

    /**
     * @return list<ScheduledTask>
     */
    public function all(): array
    {
        $tasks = [];

        foreach (array_keys($this->tasks) as $key) {
            $tasks[] = $this->build((string) $key);
        }

        return $tasks;
    }

    private function register(TaskId $id, ScheduledTask|\Closure $task): void
    {
        if (isset($this->tasks[$id->toString()])) {
            throw DuplicateTask::forId($id);
        }

        $this->tasks[$id->toString()] = $task;
    }

    private function build(string $key): ScheduledTask
    {
        $task = $this->tasks[$key];

        if ($task instanceof \Closure) {
            $task = $task();

            if ($task->id->toString() !== $key) {
                throw new \LogicException(sprintf('The definition deferred for task %s built task %s.', $key, $task->id->toString()));
            }

            $this->tasks[$key] = $task;
        }

        return $task;
    }
}
