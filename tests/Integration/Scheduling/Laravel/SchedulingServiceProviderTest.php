<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Integration\Scheduling\Laravel;

use Emorfiq\Mutex\Domain\Mutex;
use Emorfiq\Scheduling\Application\TaskSupervisor;
use Emorfiq\Scheduling\Application\WorkerLauncher;
use Emorfiq\Scheduling\Domain\RunLedger;
use Emorfiq\Scheduling\Domain\Scheduler;
use Emorfiq\Scheduling\Domain\TaskId;
use Emorfiq\Scheduling\Domain\TaskRegistry;
use Emorfiq\Scheduling\Infrastructure\MySql\MySqlRunLedger;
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

    public function testConfigTasksAreBuiltOnlyWhenUsed(): void
    {
        config()->set('scheduler.tasks_path', 'tests/EndToEnd/Fixtures/tasks-with-broken-definitions.php');
        $registry = $this->app->make(TaskRegistry::class);

        self::assertSame('fixture.recording', $registry->get(TaskId::fromString('fixture.recording'))->id->toString());

        try {
            $this->app->make(Scheduler::class)->tasks();
            self::fail('Expected InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringStartsWith('tasks[1].cron is invalid', $e->getMessage());
        }
    }

    public function testLedgerConnectionUsesConfiguredCa(): void
    {
        // The test server's certificate is self-signed, so any CA file turns TLS on as long as verification is off.
        config()->set('scheduler.mysql.ssl_ca', '/etc/ssl/certs/ca-certificates.crt');
        config()->set('scheduler.mysql.ssl_verify_server_cert', false);

        $connection = new \ReflectionProperty(MySqlRunLedger::class, 'connection')->getValue($this->app->make(RunLedger::class));
        self::assertInstanceOf(\PDO::class, $connection);
        $cipher = $connection->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
        self::assertInstanceOf(\PDOStatement::class, $cipher);
        $value = $cipher->fetchColumn(1);
        self::assertIsString($value);
        self::assertNotSame('', $value);
    }

    public function testLedgerRejectsAServerCertificateVerificationThatIsNotABoolean(): void
    {
        // What config/scheduler.php makes of a SCHEDULER_MYSQL_SSL_VERIFY that is not a boolean.
        config()->set('scheduler.mysql.ssl_verify_server_cert', null);

        try {
            $this->app->make(RunLedger::class);
            self::fail('Expected InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('scheduler.mysql.ssl_verify_server_cert', $e->getMessage());
        }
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

    public function testBrokenTasksFileFailsEveryResolveNotJustTheFirst(): void
    {
        config()->set('scheduler.tasks_path', 'tests/EndToEnd/Fixtures/broken-tasks.php');

        foreach ([1, 2] as $attempt) {
            try {
                $this->app->make(TaskRegistry::class);
                self::fail(sprintf('Expected LogicException on resolve %d.', $attempt));
            } catch (\LogicException $e) {
                self::assertSame('tasks file is broken', $e->getMessage());
            }
        }
    }

    public function testRegistryIsCompleteWhenLoadedAfterAFailedLoad(): void
    {
        config()->set('scheduler.tasks_path', 'tests/EndToEnd/Fixtures/broken-tasks.php');

        try {
            $this->app->make(TaskRegistry::class);
            self::fail('Expected LogicException.');
        } catch (\LogicException) {
        }

        config()->set('scheduler.tasks_path', 'tests/EndToEnd/Fixtures/tasks.php');

        self::assertCount(5, $this->app->make(TaskRegistry::class)->all());
        self::assertSame($this->app->make(TaskRegistry::class)->all(), $this->app->make(Scheduler::class)->tasks());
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
