<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Infrastructure\Laravel;

use Emorfiq\Scheduling\Application\JobExecutor;
use Emorfiq\Scheduling\Domain\RunFailure;
use Emorfiq\Scheduling\Domain\ScheduledSlot;
use Emorfiq\Scheduling\Domain\TaskId;
use Emorfiq\Scheduling\Infrastructure\Process\WorkerProtocol;
use Illuminate\Console\Command;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class ExecuteJobCommand extends Command
{
    protected $signature = 'scheduler:execute-job {taskId} {slot}';

    protected $description = 'Run the job of a scheduled task (worker process of scheduler:run-task)';

    protected $hidden = true;

    public function handle(LoggerInterface $logger): int
    {
        try {
            // Resolved inside the try so a broken tasks file or container error still ends with the marker.
            $this->laravel->make(JobExecutor::class)->execute(
                TaskId::fromString($this->stringArgument('taskId')),
                ScheduledSlot::fromString($this->stringArgument('slot')),
            );
        } catch (\Throwable $e) {
            $this->log($logger, $e);
            $stderr = $this->output->getErrorStyle();
            $stderr->writeln($e::class . ': ' . $e->getMessage(), OutputInterface::OUTPUT_RAW);
            // The supervisor reads the exception class from the last stderr line, so nothing may follow it.
            $stderr->writeln(WorkerProtocol::FAILURE_MARKER . RunFailure::fromException($e)->exceptionClass, OutputInterface::OUTPUT_RAW);

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    // The supervisor logs only the stderr tail, so the trace survives only here.
    private function log(LoggerInterface $logger, \Throwable $e): void
    {
        try {
            $logger->error('Task job failed', [
                'task' => $this->stringArgument('taskId'),
                'slot' => $this->stringArgument('slot'),
                'exception' => $e,
            ]);
        } catch (\Throwable) {
            // A broken log must not cost the supervisor the marker.
        }
    }

    private function stringArgument(string $name): string
    {
        $value = $this->argument($name);

        return is_string($value) ? $value : '';
    }
}
