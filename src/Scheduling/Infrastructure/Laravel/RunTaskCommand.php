<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Infrastructure\Laravel;

use Emorfiq\Scheduling\Application\SupervisorCommand;
use Emorfiq\Scheduling\Application\TaskSupervisor;
use Emorfiq\Scheduling\Domain\RunFailure;
use Emorfiq\Scheduling\Domain\RunOutcome;
use Emorfiq\Scheduling\Domain\ScheduledSlot;
use Emorfiq\Scheduling\Domain\SchedulingException;
use Emorfiq\Scheduling\Domain\TaskId;
use Emorfiq\Scheduling\Domain\TaskRegistry;
use Emorfiq\Scheduling\Infrastructure\ShutdownFlag;
use Illuminate\Config\Repository;
use Illuminate\Console\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class RunTaskCommand extends Command implements SignalableCommandInterface
{
    protected $signature = SupervisorCommand::NAME . ' {taskId : Task id} {slot : Scheduled minute, e.g. 2026-12-03T08:00Z}';

    protected $description = 'Supervise one run of a scheduled task for one slot';

    private const int MIN_READ_TIMEOUT_SECONDS = 5;

    public function __construct(
        private readonly ShutdownFlag $shutdown
    ) {
        parent::__construct();
    }

    public function handle(TaskRegistry $registry, Repository $config): int
    {
        // Invalid input must never reach the ledger, so it is rejected before the supervisor claims the slot.
        try {
            $id = TaskId::fromString($this->stringArgument('taskId'));
            $slot = ScheduledSlot::fromString($this->stringArgument('slot'));
            $registry->get($id);
        } catch (SchedulingException $e) {
            $this->output->getErrorStyle()->writeln($e->getMessage(), OutputInterface::OUTPUT_RAW);

            return self::INVALID;
        }

        $this->limitMySqlReads($config->integer('scheduler.mysql.read_timeout_s'));

        // Resolving the supervisor opens the ledger connection, whose failure must not hide the validation errors above.
        $supervisor = $this->laravel->make(TaskSupervisor::class);

        try {
            $outcome = $supervisor->run($id, $slot);
        } catch (\Throwable $e) {
            // The supervisor has already logged it with its trace; reporting it again would log the failure twice.
            $this->output->getErrorStyle()->writeln(RunFailure::fromException($e)->toString(), OutputInterface::OUTPUT_RAW);

            return self::FAILURE;
        }

        // A host shutting down leaves the slot to the others, but it did not run the task.
        return match ($outcome) {
            RunOutcome::Failed, RunOutcome::SkippedShutdown => self::FAILURE,
            RunOutcome::Succeeded, RunOutcome::SkippedAlreadyClaimed, RunOutcome::SkippedOverlap => self::SUCCESS,
        };
    }

    /**
     * @return list<int>
     */
    public function getSubscribedSignals(): array
    {
        return [SIGTERM, SIGINT, SIGQUIT, SIGHUP];
    }

    /**
     * Never exits here: the supervisor stops its worker, records the run and releases the lock first.
     */
    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        $this->shutdown->request();

        return false;
    }

    /**
     * Without a read timeout a query on a connection that died silently (network partition) waits for the operating
     * system's TCP timeout. mysqlnd applies it to every connection this process opens from now on (ledger, MySQL lock);
     * the job runs in a separate worker process, so its long queries are not affected.
     */
    private function limitMySqlReads(int $seconds): void
    {
        if ($seconds < self::MIN_READ_TIMEOUT_SECONDS) {
            throw new \InvalidArgumentException(sprintf(
                'scheduler.mysql.read_timeout_s (%d) must be at least %d seconds.',
                $seconds,
                self::MIN_READ_TIMEOUT_SECONDS,
            ));
        }

        if (ini_set('mysqlnd.net_read_timeout', (string) $seconds) === false) {
            throw new \RuntimeException('Cannot set mysqlnd.net_read_timeout.');
        }
    }

    private function stringArgument(string $name): string
    {
        $value = $this->argument($name);

        return is_string($value) ? $value : '';
    }
}
