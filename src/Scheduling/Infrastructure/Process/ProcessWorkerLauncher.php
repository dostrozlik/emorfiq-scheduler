<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Infrastructure\Process;

use Emorfiq\Scheduling\Application\Worker;
use Emorfiq\Scheduling\Application\WorkerLauncher;
use Emorfiq\Scheduling\Domain\ScheduledSlot;
use Emorfiq\Scheduling\Domain\TaskId;
use Symfony\Component\Process\Process;

final readonly class ProcessWorkerLauncher implements WorkerLauncher
{
    /**
     * @param list<string> $commandPrefix worker command line without the task id and slot, which are appended
     */
    public function __construct(
        private array $commandPrefix
    ) {
        if ($commandPrefix === []) {
            throw new \InvalidArgumentException('Worker command must not be empty.');
        }
    }

    public function start(TaskId $id, ScheduledSlot $slot): Worker
    {
        // An argument array bypasses the shell, so ids and slots can never be interpreted as commands.
        $process = new Process([...$this->commandPrefix, $id->toString(), $slot->toString()]);
        $process->setTimeout(null);

        return ProcessWorker::start($process);
    }
}
