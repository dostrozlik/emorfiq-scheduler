<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Infrastructure\Laravel;

use Emorfiq\Mutex\Domain\Mutex;
use Emorfiq\Scheduling\Application\Clock;
use Emorfiq\Scheduling\Application\JobFactory;
use Emorfiq\Scheduling\Application\RunHistoryPruner;
use Emorfiq\Scheduling\Application\RunHistoryRetention;
use Emorfiq\Scheduling\Application\ScheduleRun;
use Emorfiq\Scheduling\Application\ShutdownSignal;
use Emorfiq\Scheduling\Application\TaskSupervisor;
use Emorfiq\Scheduling\Application\WorkerLauncher;
use Emorfiq\Scheduling\Domain\RunLedger;
use Emorfiq\Scheduling\Domain\Scheduler;
use Emorfiq\Scheduling\Domain\TaskRegistry;
use Emorfiq\Scheduling\Infrastructure\MySql\MySqlRunHistoryPruner;
use Emorfiq\Scheduling\Infrastructure\MySql\MySqlRunLedger;
use Emorfiq\Scheduling\Infrastructure\Process\ProcessWorkerLauncher;
use Emorfiq\Scheduling\Infrastructure\ShutdownFlag;
use Emorfiq\Scheduling\Infrastructure\SystemClock;
use Emorfiq\Shared\Infrastructure\MySql\MySqlConnectionFactory;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Application as LaravelApplication;
use Illuminate\Support\ServiceProvider;
use Psr\Log\LoggerInterface;

final class SchedulingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TaskRegistry::class, static fn(): TaskRegistry => new TaskRegistry());

        // Loaded on first use, so a broken tasks file fails only the commands that need tasks. Definitions are deferred:
        // a supervisor or worker builds only its own task, schedule:run and schedule:list build all before using any.
        $this->callAfterResolving(TaskRegistry::class, function (TaskRegistry $registry, LaravelApplication $app): void {
            try {
                foreach (new ConfigTaskLoader()->load($this->definitions($app)) as [$id, $definition]) {
                    $registry->defer($id, $definition);
                }
            } catch (\Throwable $e) {
                // The container caches both singletons before this callback; a later resolve must start from scratch
                // instead of returning a partly filled registry, also through a cached scheduler.
                $app->forgetInstance(TaskRegistry::class);
                $app->forgetInstance(LaravelScheduler::class);

                throw $e;
            }
        });

        $this->app->singleton(RunLedger::class, static fn(Application $app): RunLedger => new MySqlRunLedger(self::connector($app)));

        $this->app->singleton(RunHistoryPruner::class, static fn(Application $app): RunHistoryPruner => new MySqlRunHistoryPruner(
            self::connector($app),
            $app->make(Clock::class),
            $app->make('config')->integer('scheduler.retention.pause_ms'),
        ));
        $this->app->singleton(RunHistoryRetention::class, static fn(Application $app): RunHistoryRetention => new RunHistoryRetention(
            $app->make(RunHistoryPruner::class),
            $app->make(Clock::class),
            $app->make(LoggerInterface::class),
            $app->make('config')->integer('scheduler.retention.days'),
            $app->make('config')->integer('scheduler.retention.batch_size'),
        ));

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

        $this->app->singleton(LaravelScheduler::class, static fn(Application $app): LaravelScheduler => new LaravelScheduler(
            $app->make(TaskRegistry::class),
        ));
        $this->app->bind(Scheduler::class, LaravelScheduler::class);

        // Resolved once per schedule:run process, so every task of one run shares the same slot.
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule, Application $app): void {
            $app->make(LaravelScheduler::class)->registerWith($schedule, ScheduleRun::start($app->make(Clock::class)));
        });

        $this->commands([RunTaskCommand::class, ExecuteJobCommand::class, PruneRunsCommand::class]);
    }

    /**
     * A dedicated connection, never Laravel's: the ledger sets up its own session and must survive the app's reconnects.
     *
     * @return \Closure(): \PDO
     */
    private static function connector(Application $app): \Closure
    {
        $config = $app->make('config');
        $host = $config->string('scheduler.mysql.host');
        $port = $config->integer('scheduler.mysql.port');
        $database = $config->string('scheduler.mysql.database');
        $username = $config->string('scheduler.mysql.username');
        $password = $config->string('scheduler.mysql.password');
        $sslCa = $config->get('scheduler.mysql.ssl_ca');
        $sslCa = is_string($sslCa) ? $sslCa : null;
        $verifyServerCert = $config->boolean('scheduler.mysql.ssl_verify_server_cert');

        return static fn(): \PDO => MySqlConnectionFactory::create($host, $port, $database, $username, $password, $sslCa, $verifyServerCert);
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
