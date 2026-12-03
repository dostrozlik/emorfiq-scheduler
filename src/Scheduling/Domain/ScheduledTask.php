<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Domain;

final readonly class ScheduledTask
{
    /**
     * @var class-string<Job>
     */
    public string $job;

    public function __construct(
        public TaskId $id,
        public CronExpression $cron,
        string $job,
        public \DateTimeZone $timezone = new \DateTimeZone('UTC'),
        public bool $preventOverlap = true,
    ) {
        $class = ltrim($job, '\\');

        if (! class_exists($class) || ! is_subclass_of($class, Job::class) || ! new \ReflectionClass($class)->isInstantiable()) {
            throw InvalidScheduledTask::forJob($job);
        }

        $this->job = $class;
    }
}
