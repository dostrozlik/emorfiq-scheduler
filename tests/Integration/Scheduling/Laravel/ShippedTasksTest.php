<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Integration\Scheduling\Laravel;

use Emorfiq\Scheduling\Application\JobFactory;
use Emorfiq\Scheduling\Domain\TaskRegistry;
use Emorfiq\Tests\LaravelTestCase;

/**
 * The tests run the fixture tasks file; this one guards the file the application ships.
 */
final class ShippedTasksTest extends LaravelTestCase
{
    public function testEveryShippedTaskBuildsAndItsJobResolvesFromTheContainer(): void
    {
        config()->set('scheduler.tasks_path', 'config/scheduler-tasks.php');
        $factory = $this->app->make(JobFactory::class);
        $ids = [];

        foreach ($this->app->make(TaskRegistry::class)->all() as $task) {
            $ids[] = $task->id->toString();
            self::assertInstanceOf($task->job, $factory->create($task->job));
        }

        self::assertSame(['demo.heartbeat', 'demo.slow-report', 'scheduler.prune-runs'], $ids);
    }
}
