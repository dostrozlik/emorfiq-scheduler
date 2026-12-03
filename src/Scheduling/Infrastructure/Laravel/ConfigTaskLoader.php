<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Infrastructure\Laravel;

use Emorfiq\Scheduling\Domain\CronExpression;
use Emorfiq\Scheduling\Domain\InvalidScheduledTask;
use Emorfiq\Scheduling\Domain\ScheduledTask;
use Emorfiq\Scheduling\Domain\SchedulingException;
use Emorfiq\Scheduling\Domain\TaskId;

final class ConfigTaskLoader
{
    private const array REQUIRED_KEYS = ['id', 'cron', 'job'];

    private const array OPTIONAL_KEYS = ['timezone', 'prevent_overlap'];

    /**
     * Checks the shape, types, ids (including duplicates) and timezones of every definition at once; the cron
     * expression and the job class, which cost the most, are checked when the registry builds the task
     * (TaskRegistry::defer()). Both raise \InvalidArgumentException naming the definition, e.g. tasks[1].cron.
     *
     * @return list<array{TaskId, \Closure(): ScheduledTask}>
     */
    public function load(mixed $definitions): array
    {
        if (! is_array($definitions) || ! array_is_list($definitions)) {
            throw new \InvalidArgumentException('Scheduler tasks must be a list of task definitions.');
        }

        $tasks = [];
        $firstIndexById = [];

        foreach ($definitions as $index => $definition) {
            $task = $this->task($index, $definition);
            $id = $task[0]->toString();

            if (isset($firstIndexById[$id])) {
                throw $this->invalid($index, 'id', sprintf('duplicates tasks[%d].id', $firstIndexById[$id]));
            }

            $firstIndexById[$id] = $index;
            $tasks[] = $task;
        }

        return $tasks;
    }

    /**
     * @return array{TaskId, \Closure(): ScheduledTask}
     */
    private function task(int $index, mixed $definition): array
    {
        if (! is_array($definition)) {
            throw new \InvalidArgumentException(sprintf('tasks[%d] must be an array.', $index));
        }

        foreach (array_keys($definition) as $key) {
            if (! in_array($key, [...self::REQUIRED_KEYS, ...self::OPTIONAL_KEYS], true)) {
                throw $this->invalid($index, (string) $key, 'is not supported');
            }
        }

        foreach (self::REQUIRED_KEYS as $key) {
            if (! array_key_exists($key, $definition)) {
                throw $this->invalid($index, $key, 'is required');
            }
        }

        $id = $this->string($definition, $index, 'id');
        $cron = $this->string($definition, $index, 'cron');
        $job = $this->string($definition, $index, 'job');
        $timezone = array_key_exists('timezone', $definition) ? $this->string($definition, $index, 'timezone') : 'UTC';
        $preventOverlap = array_key_exists('prevent_overlap', $definition) ? $definition['prevent_overlap'] : true;

        if (! is_bool($preventOverlap)) {
            throw $this->invalid($index, 'prevent_overlap', 'must be a boolean');
        }

        try {
            $taskId = TaskId::fromString($id);
        } catch (SchedulingException $e) {
            throw $this->invalid($index, 'id', 'is invalid: ' . $e->getMessage(), $e);
        }

        try {
            $zone = new \DateTimeZone($timezone);
        } catch (\DateInvalidTimeZoneException $e) {
            throw $this->invalid($index, 'timezone', 'is an unknown timezone', $e);
        }

        return [$taskId, function () use ($index, $taskId, $cron, $job, $zone, $preventOverlap): ScheduledTask {
            try {
                $expression = CronExpression::fromString($cron);
            } catch (SchedulingException $e) {
                throw $this->invalid($index, 'cron', 'is invalid: ' . $e->getMessage(), $e);
            }

            try {
                return new ScheduledTask($taskId, $expression, $job, $zone, $preventOverlap);
            } catch (InvalidScheduledTask $e) {
                throw $this->invalid($index, 'job', 'is invalid: ' . $e->getMessage(), $e);
            }
        }];
    }

    /**
     * @param array<array-key, mixed> $definition
     */
    private function string(array $definition, int $index, string $key): string
    {
        $value = $definition[$key] ?? null;

        if (! is_string($value)) {
            throw $this->invalid($index, $key, 'must be a string');
        }

        return $value;
    }

    private function invalid(int $index, string $key, string $reason, ?\Throwable $previous = null): \InvalidArgumentException
    {
        return new \InvalidArgumentException(sprintf('tasks[%d].%s %s', $index, $key, $reason), 0, $previous);
    }
}
