<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Infrastructure\Laravel;

use Emorfiq\Mutex\Domain\Mutex;
use Emorfiq\Scheduling\Application\Clock;
use Emorfiq\Scheduling\Application\JobFactory;
use Emorfiq\Scheduling\Application\ShutdownSignal;
use Emorfiq\Scheduling\Application\TaskSupervisor;
use Emorfiq\Scheduling\Application\WorkerLauncher;
use Emorfiq\Scheduling\Domain\RunLedger;
use Emorfiq\Scheduling\Domain\TaskRegistry;
use Emorfiq\Scheduling\Infrastructure\MySql\MySqlRunLedger;
use Emorfiq\Scheduling\Infrastructure\Process\ProcessWorkerLauncher;
use Emorfiq\Scheduling\Infrastructure\ShutdownFlag;
use Emorfiq\Scheduling\Infrastructure\SystemClock;
use Emorfiq\Shared\Infrastructure\MySql\MySqlConnectionFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Psr\Log\LoggerInterface;

final class SchedulingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TaskRegistry::class, function (Application $app): TaskRegistry {
            $registry = new TaskRegistry();

            foreach (new ConfigTaskLoader()->load($this->definitions($app)) as $task) {
                $registry->add($task);
            }

            return $registry;
        });

        $this->app->singleton(RunLedger::class, function (Application $app): RunLedger {
            $config = $app->make('config');

            $host = $config->string('scheduler.mysql.host');
            $port = $config->integer('scheduler.mysql.port');
            $database = $config->string('scheduler.mysql.database');
            $username = $config->string('scheduler.mysql.username');
            $password = $config->string('scheduler.mysql.password');
            $sslCa = $config->get('scheduler.mysql.ssl_ca');
            $sslCa = is_string($sslCa) ? $sslCa : null;
            $verifyServerCert = $config->boolean('scheduler.mysql.ssl_verify_server_cert');

            return new MySqlRunLedger(static fn(): \PDO => MySqlConnectionFactory::create(
                $host,
                $port,
                $database,
                $username,
                $password,
                $sslCa,
                $verifyServerCert,
            ));
        });

        $this->app->bind(JobFactory::class, ContainerJobFactory::class);
        $this->app->bind(Clock::class, SystemClock::class);
        // One flag per process: RunTaskCommand sets it from its signal handler, the supervisor reads it.
        $this->app->singleton(ShutdownFlag::class);
        $this->app->alias(ShutdownFlag::class, ShutdownSignal::class);
        $this->app->bind(WorkerLauncher::class, static fn(Application $app): WorkerLauncher => new ProcessWorkerLauncher([
            PHP_BINARY,
            // The worker logs job exceptions with their trace; without arguments it cannot leak secrets passed to calls.
            '-d',
            'zend.exception_ignore_args=1',
            $app->basePath('artisan'),
            'scheduler:execute-job',
        ]));

        $this->app->singleton(TaskSupervisor::class, static function (Application $app): TaskSupervisor {
            $config = $app->make('config');
            return new TaskSupervisor(
                $app->make(TaskRegistry::class),
                $app->make(RunLedger::class),
                $app->make(Mutex::class),
                $app->make(WorkerLauncher::class),
                $app->make(Clock::class),
                $app->make(ShutdownSignal::class),
                $app->make(LoggerInterface::class),
                self::hostName(),
                $config->integer('scheduler.supervisor.poll_interval_ms'),
                $config->integer('scheduler.supervisor.refresh_interval_ms'),
            );
        });

        $this->commands([RunTaskCommand::class, ExecuteJobCommand::class]);
    }

    private function definitions(Application $app): mixed
    {
        $configured = $app->make('config')->string('scheduler.tasks_path');
        $path = str_starts_with($configured, '/') ? $configured : $app->basePath($configured);

        if (! is_file($path)) {
            throw new \InvalidArgumentException(sprintf('Scheduler tasks file not found: %s', $path));
        }

        return require $path;
    }

    private static function hostName(): string
    {
        $host = gethostname();

        return $host === false ? 'unknown' : $host;
    }
}
