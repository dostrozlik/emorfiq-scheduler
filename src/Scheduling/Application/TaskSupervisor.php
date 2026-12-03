<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Application;

use Emorfiq\Mutex\Domain\Lock;
use Emorfiq\Mutex\Domain\LockLost;
use Emorfiq\Mutex\Domain\LockName;
use Emorfiq\Mutex\Domain\Mutex;
use Emorfiq\Mutex\Domain\MutexException;
use Emorfiq\Mutex\Domain\MutexUnavailable;
use Emorfiq\Scheduling\Domain\RunFailure;
use Emorfiq\Scheduling\Domain\RunId;
use Emorfiq\Scheduling\Domain\RunLedger;
use Emorfiq\Scheduling\Domain\RunOutcome;
use Emorfiq\Scheduling\Domain\ScheduledSlot;
use Emorfiq\Scheduling\Domain\TaskId;
use Emorfiq\Scheduling\Domain\TaskRegistry;
use Psr\Log\LoggerInterface;

final readonly class TaskSupervisor
{
    private const int LOGGED_STDERR_CHARS = 2_000;

    public function __construct(
        private TaskRegistry $tasks,
        private RunLedger $ledger,
        private Mutex $mutex,
        private WorkerLauncher $launcher,
        private Clock $clock,
        private ShutdownSignal $shutdown,
        private LoggerInterface $logger,
        private string $host,
        private int $pollIntervalMs = 200,
        private int $refreshIntervalMs = 10_000,
    ) {
        // Built before any claim, so a bad interval never consumes a slot: 0 would busy-loop, a negative one would fail
        // in usleep() with the worker already running.
        if ($pollIntervalMs < 1) {
            throw new \InvalidArgumentException(sprintf('The poll interval (%d ms) must be at least 1 ms.', $pollIntervalMs));
        }

        if ($refreshIntervalMs < 1) {
            throw new \InvalidArgumentException(sprintf('The refresh interval (%d ms) must be at least 1 ms.', $refreshIntervalMs));
        }
    }

    /**
     * Returns SkippedShutdown without claiming the slot when a shutdown was requested before the claim, so that a host
     * which is not shutting down can still take it.
     */
    public function run(TaskId $id, ScheduledSlot $slot): RunOutcome
    {
        $task = $this->tasks->get($id);

        if ($this->skippedForShutdown($id, $slot)) {
            return RunOutcome::SkippedShutdown;
        }

        try {
            $run = $this->ledger->claim($id, $slot, $this->host, $this->clock->now());
        } catch (\Throwable $e) {
            // No RunId came back, so no run can be recorded as failed and this log entry is the only trace; an INSERT that
            // committed before its reply was lost still leaves an open row that nobody finishes.
            $this->logger->error('Task run claim failed', [
                'task' => $id->toString(),
                'slot' => $slot->toString(),
                'exception' => $e,
            ]);

            throw $e;
        }

        if ($run === null) {
            return RunOutcome::SkippedAlreadyClaimed;
        }

        $lock = null;
        $worker = null;
        $finished = false;

        try {
            if ($task->preventOverlap) {
                $lock = $this->mutex->tryAcquire(LockName::fromString('task.' . $id->toString()));

                if ($lock === null) {
                    $finished = true;
                    $this->ledger->finish($run, RunOutcome::SkippedOverlap, $this->clock->now(), null);

                    return RunOutcome::SkippedOverlap;
                }
            }

            if ($this->shutdown->requested()) {
                [$outcome, $failure] = $this->interrupted($id, $slot);
            } else {
                $worker = $this->launcher->start($id, $slot);
                [$outcome, $failure] = $this->supervise($worker, $id, $slot, $lock);
            }

            $finished = true;
            $this->ledger->finish($run, $outcome, $this->clock->now(), $failure);

            return $outcome;
        } catch (\Throwable $e) {
            $this->logger->error('Task run aborted', [
                'task' => $id->toString(),
                'slot' => $slot->toString(),
                'exception' => $e,
            ]);

            if (! $finished) {
                // The lock must outlive the worker, so stop it before the finally block releases the lock.
                $this->stop($worker, $id, $slot);
                $this->recordFailure($run, $e, $id, $slot);
            }

            throw $e;
        } finally {
            $this->release($lock, $id, $slot);
        }
    }

    /**
     * @return array{RunOutcome, ?RunFailure}
     */
    private function supervise(Worker $worker, TaskId $id, ScheduledSlot $slot, ?Lock $lock): array
    {
        $lastRefreshMs = $this->clock->monotonicMs();
        $refreshFailing = false;

        while ($worker->isRunning() && ! $this->shutdown->requested()) {
            $this->clock->sleep($this->pollIntervalMs);

            if ($lock === null || $this->clock->monotonicMs() - $lastRefreshMs < $this->refreshIntervalMs) {
                continue;
            }

            $lastRefreshMs = $this->clock->monotonicMs();

            try {
                $lock->refresh();

                if ($refreshFailing) {
                    $this->logger->info('Task lock refresh recovered', [
                        'task' => $id->toString(),
                        'slot' => $slot->toString(),
                    ]);
                    $refreshFailing = false;
                }
            } catch (LockLost $e) {
                $this->logger->error('Task lock lost during run; worker keeps running', [
                    'task' => $id->toString(),
                    'slot' => $slot->toString(),
                    'exception' => $e,
                ]);
                $lock = null;
            } catch (MutexUnavailable $e) {
                if (! $refreshFailing) {
                    $this->logger->error('Task lock refresh failed; will retry', [
                        'task' => $id->toString(),
                        'slot' => $slot->toString(),
                        'exception' => $e,
                    ]);
                }

                $refreshFailing = true;
            }
        }

        // A worker that already succeeded keeps its outcome; one that failed most likely got the same signal.
        if ($this->shutdown->requested() && $worker->exitCode() !== 0) {
            $worker->stop();

            return $this->interrupted($id, $slot, $worker);
        }

        $exitCode = $worker->exitCode() ?? 1;

        if ($exitCode === 0) {
            return [RunOutcome::Succeeded, null];
        }

        $this->logger->error('Task worker failed', [
            'task' => $id->toString(),
            'slot' => $slot->toString(),
            'exit_code' => $exitCode,
            'stderr' => $this->loggableTail($worker->errorOutput()),
        ]);

        return [RunOutcome::Failed, RunFailure::fromExitCode($exitCode, $worker->failureClass())];
    }

    private function skippedForShutdown(TaskId $id, ScheduledSlot $slot): bool
    {
        if (! $this->shutdown->requested()) {
            return false;
        }

        $this->logger->warning('Task run skipped: shutdown requested before claim', [
            'task' => $id->toString(),
            'slot' => $slot->toString(),
        ]);

        return true;
    }

    /**
     * @return array{RunOutcome, RunFailure}
     */
    private function interrupted(TaskId $id, ScheduledSlot $slot, ?Worker $worker = null): array
    {
        $context = [
            'task' => $id->toString(),
            'slot' => $slot->toString(),
        ];

        if ($worker !== null) {
            $context['exit_code'] = $worker->exitCode();
            $stderr = $this->loggableTail($worker->errorOutput());

            if ($stderr !== []) {
                $context['stderr'] = $stderr;
            }
        }

        $this->logger->warning('Task run interrupted by shutdown', $context);

        return [RunOutcome::Failed, RunFailure::interrupted()];
    }

    private function recordFailure(RunId $run, \Throwable $cause, TaskId $id, ScheduledSlot $slot): void
    {
        try {
            $this->ledger->finish($run, RunOutcome::Failed, $this->clock->now(), RunFailure::fromException($cause));
        } catch (\Throwable $e) {
            // The caller rethrows the cause; a failed record must not replace it.
            $this->logger->error('Task run failure could not be recorded', [
                'task' => $id->toString(),
                'slot' => $slot->toString(),
                'exception' => $e,
            ]);
        }
    }

    private function stop(?Worker $worker, TaskId $id, ScheduledSlot $slot): void
    {
        try {
            $worker?->stop();
        } catch (\Throwable $e) {
            $this->logger->error('Task worker stop failed', [
                'task' => $id->toString(),
                'slot' => $slot->toString(),
                'exception' => $e,
            ]);
        }
    }

    private function release(?Lock $lock, TaskId $id, ScheduledSlot $slot): void
    {
        try {
            $lock?->release();
        } catch (MutexException $e) {
            $this->logger->error('Task lock release failed', [
                'task' => $id->toString(),
                'slot' => $slot->toString(),
                'exception' => $e,
            ]);
        }
    }

    /**
     * Lines, not one string: a log formatter that allows line breaks turns a newline inside a context value back into a
     * real one, so a job could write lines that look like records of their own.
     *
     * @return list<string>
     */
    private function loggableTail(string $stderr): array
    {
        $clean = mb_scrub(trim($stderr));
        $clean = preg_replace('/\e\[[0-9;?]*[ -\/]*[@-~]/', '', $clean) ?? '';
        $clean = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', $clean) ?? '';
        // C1 controls, line and paragraph separators and bidi controls could break or visually reorder a log line.
        $clean = preg_replace('/[\x{80}-\x{9F}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $clean) ?? '';
        $clean = mb_substr($clean, -self::LOGGED_STDERR_CHARS);

        return $clean === '' ? [] : explode("\n", $clean);
    }
}
