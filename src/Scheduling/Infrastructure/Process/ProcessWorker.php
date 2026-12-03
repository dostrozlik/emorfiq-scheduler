<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Infrastructure\Process;

use Emorfiq\Scheduling\Application\Worker;
use Emorfiq\Scheduling\Domain\RunFailure;
use Symfony\Component\Process\Process;

final class ProcessWorker implements Worker
{
    private const int STDERR_TAIL_BYTES = 65_536;

    private string $stderrTail = '';

    private function __construct(
        private readonly Process $process
    ) {}

    public static function start(Process $process): self
    {
        $worker = new self($process);
        $process->start($worker->collect(...));

        return $worker;
    }

    public function isRunning(): bool
    {
        return $this->process->isRunning();
    }

    public function exitCode(): ?int
    {
        return $this->process->isRunning() ? null : $this->process->getExitCode();
    }

    public function stop(): void
    {
        $this->process->stop();
    }

    public function errorOutput(): string
    {
        return $this->stderrTail;
    }

    public function failureClass(): ?string
    {
        $lines = preg_split('/\R/', rtrim($this->stderrTail));
        $last = $lines === false ? '' : (array_pop($lines) ?? '');

        if (! str_starts_with($last, WorkerProtocol::FAILURE_MARKER)) {
            return null;
        }

        $class = substr($last, strlen(WorkerProtocol::FAILURE_MARKER));

        return self::isExceptionClass($class) ? $class : null;
    }

    /**
     * The name comes from another process, so its format is checked before the autoloader ever sees it.
     */
    private static function isExceptionClass(string $class): bool
    {
        return RunFailure::isWellFormedClassName($class)
            // Laravel's facade autoloader writes stub files for unknown Facades\ names.
            && ! str_starts_with(strtolower(ltrim($class, '\\')), 'facades\\')
            && class_exists($class) && is_a($class, \Throwable::class, true);
    }

    // Process buffers all output; clearing after each chunk keeps the supervisor's memory bounded.
    private function collect(string $type, string $buffer): void
    {
        if ($type === Process::ERR) {
            $this->stderrTail = substr($this->stderrTail . $buffer, -self::STDERR_TAIL_BYTES);
            $this->process->clearErrorOutput();

            return;
        }

        $this->process->clearOutput();
    }
}
