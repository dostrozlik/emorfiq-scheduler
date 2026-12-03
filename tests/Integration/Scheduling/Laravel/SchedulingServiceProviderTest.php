<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Integration\Scheduling\Laravel;

use Emorfiq\Mutex\Domain\Mutex;
use Emorfiq\Scheduling\Application\TaskSupervisor;
use Emorfiq\Scheduling\Application\WorkerLauncher;
use Emorfiq\Scheduling\Domain\TaskRegistry;
use Emorfiq\Scheduling\Infrastructure\Process\ProcessWorkerLauncher;
use Emorfiq\Tests\LaravelTestCase;
use Emorfiq\Tests\Support\Mutex\InMemoryLockStore;
use Emorfiq\Tests\Support\Mutex\InMemoryMutex;

final class SchedulingServiceProviderTest extends LaravelTestCase
{
    public function testRelativeTasksPathResolvesAgainstBasePath(): void
    {
        self::assertCount(5, $this->app->make(TaskRegistry::class)->all());
    }

    public function testAbsoluteTasksPathIsUsedAsIs(): void
    {
        $absolute = dirname(__DIR__, 3) . '/EndToEnd/Fixtures/tasks.php';
        config()->set('scheduler.tasks_path', $absolute);

        self::assertCount(5, $this->app->make(TaskRegistry::class)->all());
    }

    public function testWorkerRunsWithExceptionArgumentsDisabledRegardlessOfIni(): void
    {
        $launcher = $this->app->make(WorkerLauncher::class);

        self::assertSame(
            [PHP_BINARY, '-d', 'zend.exception_ignore_args=1', $this->app->basePath('artisan'), 'scheduler:execute-job'],
            new \ReflectionProperty(ProcessWorkerLauncher::class, 'commandPrefix')->getValue($launcher),
        );
    }

    public function testMissingTasksFileNamesPath(): void
    {
        config()->set('scheduler.tasks_path', 'nope/missing-tasks.php');

        try {
            $this->app->make(TaskRegistry::class);
            self::fail('Expected InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('nope/missing-tasks.php', $e->getMessage());
        }
    }

    public function testSupervisorLeavesMutexSettingsToTheMutexWiring(): void
    {
        // Settings the Redis wiring would reject; the supervisor must not look at them.
        config()->set('scheduler.mutex', 'redis');
        config()->set('scheduler.supervisor.refresh_interval_ms', 60_000);
        config()->set('scheduler.redis.ttl_ms', 30_000);
        $this->app->instance(Mutex::class, new InMemoryMutex(new InMemoryLockStore()));

        $this->app->make(TaskSupervisor::class);

        self::assertTrue($this->app->resolved(TaskSupervisor::class));
    }
}
