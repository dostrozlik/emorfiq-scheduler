<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Unit\Scheduling\Application;

use Emorfiq\Mutex\Domain\Lock;
use Emorfiq\Mutex\Domain\LockLost;
use Emorfiq\Mutex\Domain\LockName;
use Emorfiq\Mutex\Domain\Mutex;
use Emorfiq\Mutex\Domain\MutexUnavailable;
use Emorfiq\Scheduling\Application\TaskSupervisor;
use Emorfiq\Scheduling\Domain\CronExpression;
use Emorfiq\Scheduling\Domain\RunFailure;
use Emorfiq\Scheduling\Domain\RunId;
use Emorfiq\Scheduling\Domain\RunLedger;
use Emorfiq\Scheduling\Domain\RunNotOpen;
use Emorfiq\Scheduling\Domain\RunOutcome;
use Emorfiq\Scheduling\Domain\ScheduledSlot;
use Emorfiq\Scheduling\Domain\ScheduledTask;
use Emorfiq\Scheduling\Domain\TaskId;
use Emorfiq\Scheduling\Domain\TaskRegistry;
use Emorfiq\Scheduling\Domain\UnknownTask;
use Emorfiq\Tests\Support\Mutex\FlakyMutex;
use Emorfiq\Tests\Support\Mutex\InMemoryLockStore;
use Emorfiq\Tests\Support\Mutex\InMemoryMutex;
use Emorfiq\Tests\Support\Mutex\UnavailableMutex;
use Emorfiq\Tests\Support\Scheduling\FakeClock;
use Emorfiq\Tests\Support\Scheduling\FakeShutdownSignal;
use Emorfiq\Tests\Support\Scheduling\FakeWorker;
use Emorfiq\Tests\Support\Scheduling\FakeWorkerLauncher;
use Emorfiq\Tests\Support\Scheduling\InMemoryRunLedger;
use Emorfiq\Tests\Support\Scheduling\Jobs\NoopJob;
use Emorfiq\Tests\Support\Scheduling\SpyLogger;
use Emorfiq\Tests\Support\Scheduling\UnavailableRunLedger;
use Monolog\Formatter\LineFormatter;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TaskSupervisorTest extends TestCase
{
    private const string SLOT = '2026-12-03T08:00Z';

    private FakeClock $clock;

    private InMemoryRunLedger $ledger;

    private SpyLogger $logger;

    private InMemoryLockStore $store;

    private FakeShutdownSignal $shutdown;

    protected function setUp(): void
    {
        $this->shutdown = new FakeShutdownSignal();
        $this->clock = new FakeClock(new \DateTimeImmutable('2026-12-03T08:00:00Z'));
        $this->ledger = new InMemoryRunLedger();
        $this->logger = new SpyLogger();
        $this->store = new InMemoryLockStore();
    }

    public function testRunsWorkerAndRecordsSuccess(): void
    {
        $outcome = $this->supervisor($this->workerLauncher(1_000, 0))->run(TaskId::fromString('report'), self::slot());

        self::assertSame(RunOutcome::Succeeded, $outcome);
        self::assertSame([[
            'task' => 'report',
            'slot' => self::SLOT,
            'outcome' => RunOutcome::Succeeded,
            'error' => null,
        ]], $this->ledger->rows());
        self::assertNotNull(new InMemoryMutex($this->store)->tryAcquire(self::lockName()), 'lock must be released');
    }

    public function testRecordsOnlyExceptionClassAndExitCode(): void
    {
        $stderr = "RuntimeException: boom password=secret\nscheduler:failed-job-exception=RuntimeException";

        $outcome = $this->supervisor($this->workerLauncher(1_000, 1, $stderr, failureClass: \RuntimeException::class))->run(TaskId::fromString('report'), self::slot());

        self::assertSame(RunOutcome::Failed, $outcome);
        self::assertSame('RuntimeException (exit code 1)', $this->ledger->rows()[0]['error']);
    }

    public function testFailureWithoutReportedClassRecordsExitCode(): void
    {
        $this->supervisor($this->workerLauncher(1_000, 137, 'Killed'))->run(TaskId::fromString('report'), self::slot());

        self::assertSame('exit code 137', $this->ledger->rows()[0]['error']);
    }

    public function testStderrIsNeverParsedForTheRecordedClass(): void
    {
        $this->supervisor($this->workerLauncher(1_000, 1, 'scheduler:failed-job-exception=RuntimeException'))->run(TaskId::fromString('report'), self::slot());

        self::assertSame('exit code 1', $this->ledger->rows()[0]['error']);
    }

    public function testNamespacedFailureClassIsRecorded(): void
    {
        $this->supervisor($this->workerLauncher(1_000, 1, failureClass: LockLost::class))->run(TaskId::fromString('report'), self::slot());

        self::assertSame('Emorfiq\Mutex\Domain\LockLost (exit code 1)', $this->ledger->rows()[0]['error']);
    }

    public function testMalformedFailureClassIsIgnored(): void
    {
        $this->supervisor($this->workerLauncher(1_000, 1, failureClass: 'Foo; DROP TABLE'))->run(TaskId::fromString('report'), self::slot());

        self::assertSame('exit code 1', $this->ledger->rows()[0]['error']);
    }

    public function testStderrTailIsStrippedOfControlCharacters(): void
    {
        $this->supervisor($this->workerLauncher(1_000, 1, "\e[31mred\r\nline"))->run(TaskId::fromString('report'), self::slot());

        self::assertSame(['red', 'line'], $this->logger->atLevel('error')[0]['context']['stderr']);
    }

    public function testStderrTailIsStrippedOfUnicodeControlAndBidiCharacters(): void
    {
        // C1 controls (CSI, NEL), line and paragraph separators, bidi embeddings, overrides and isolates.
        $stderr = "a\u{0085}b\u{009B}31mc\u{2028}d\u{2029}e\u{202A}f\u{202E}g\u{2066}h\u{2069}i\u{0080}\u{009F}ř";

        $this->supervisor($this->workerLauncher(1_000, 1, $stderr))->run(TaskId::fromString('report'), self::slot());

        self::assertSame(['ab31mcdefghiř'], $this->logger->atLevel('error')[0]['context']['stderr']);
    }

    public function testStderrIsLoggedAsLinesSoAJobCannotForgeLogRecords(): void
    {
        $forged = "boom\n[2026-12-09 10:00:00] local.INFO: Task run succeeded {\"task\":\"report\"}";

        $this->supervisor($this->workerLauncher(1_000, 1, $forged))->run(TaskId::fromString('report'), self::slot());

        $record = $this->logger->atLevel('error')[0];
        self::assertSame(['boom', '[2026-12-09 10:00:00] local.INFO: Task run succeeded {"task":"report"}'], $record['context']['stderr']);
        // Laravel's formatter allows inline line breaks and would turn a "\n" inside one string back into a real one.
        $line = new LineFormatter(null, null, true, true, true)->format(new LogRecord(
            new \DateTimeImmutable(),
            'local',
            Level::Error,
            $record['message'],
            $record['context'],
        ));
        self::assertSame(1, substr_count($line, "\n"), $line);
    }

    public function testInvalidUtf8InStderrIsScrubbedInLog(): void
    {
        $this->supervisor($this->workerLauncher(1_000, 1, "ok\xC3\x28bad"))->run(TaskId::fromString('report'), self::slot());

        $tail = $this->logger->atLevel('error')[0]['context']['stderr'];
        self::assertIsList($tail);
        self::assertContainsOnlyString($tail);
        self::assertTrue(mb_check_encoding(implode("\n", $tail), 'UTF-8'));
    }

    public function testLogsStderrTailOnFailure(): void
    {
        $stderr = str_repeat('x', 500) . str_repeat('ř', 2_000) . "\nscheduler:failed-job-exception=RuntimeException";

        $this->supervisor($this->workerLauncher(1_000, 1, $stderr))->run(TaskId::fromString('report'), self::slot());

        $errors = $this->logger->atLevel('error');
        self::assertCount(1, $errors);
        $lines = $errors[0]['context']['stderr'];
        self::assertIsList($lines);
        self::assertContainsOnlyString($lines);
        $tail = implode("\n", $lines);
        self::assertSame(2_000, mb_strlen($tail));
        self::assertTrue(mb_check_encoding($tail, 'UTF-8'));
        self::assertSame(mb_substr($stderr, -2_000), $tail);
        self::assertStringNotContainsString('ř', (string) $this->ledger->rows()[0]['error']);
    }

    public function testSecondRunForSameSlotIsSkippedWithoutStartingWorker(): void
    {
        $launcher = $this->workerLauncher(1_000, 0);
        $supervisor = $this->supervisor($launcher);

        $supervisor->run(TaskId::fromString('report'), self::slot());
        $outcome = $supervisor->run(TaskId::fromString('report'), self::slot());

        self::assertSame(RunOutcome::SkippedAlreadyClaimed, $outcome);
        self::assertSame(1, $launcher->started);
        self::assertCount(1, $this->ledger->rows());
    }

    public function testOverlappingRunIsRecordedAsSkippedOverlap(): void
    {
        $other = new InMemoryMutex($this->store)->tryAcquire(self::lockName());
        self::assertNotNull($other);
        $launcher = $this->workerLauncher(1_000, 0);

        $outcome = $this->supervisor($launcher)->run(TaskId::fromString('report'), self::slot());

        self::assertSame(RunOutcome::SkippedOverlap, $outcome);
        self::assertSame(0, $launcher->started);
        self::assertSame(RunOutcome::SkippedOverlap, $this->ledger->rows()[0]['outcome']);
        self::assertTrue($other->isHeld(), 'the other owner keeps its lock');
    }

    public function testTaskWithoutOverlapPreventionDoesNotTakeLock(): void
    {
        $other = new InMemoryMutex($this->store)->tryAcquire(self::lockName());
        self::assertNotNull($other);

        $outcome = $this->supervisor($this->workerLauncher(1_000, 0), preventOverlap: false)->run(TaskId::fromString('report'), self::slot());

        self::assertSame(RunOutcome::Succeeded, $outcome);
    }

    public function testRefreshesLockEveryRefreshInterval(): void
    {
        $this->supervisor($this->workerLauncher(30_000, 0))->run(TaskId::fromString('report'), self::slot());

        self::assertSame(3, new InMemoryMutex($this->store)->refreshCount(self::lockName()));
    }

    public function testWallClockStepBackDoesNotStallRefreshes(): void
    {
        $launcher = $this->workerLauncher(30_000, 0, callbacksAtMs: [
            5_000 => fn() => $this->clock->setWallTime($this->clock->now()->modify('-1 hour')),
        ]);

        $this->supervisor($launcher)->run(TaskId::fromString('report'), self::slot());

        self::assertSame(3, new InMemoryMutex($this->store)->refreshCount(self::lockName()));
    }

    public function testLostLockIsLoggedAndWorkerIsNotStopped(): void
    {
        $mutex = new InMemoryMutex($this->store);
        $launcher = $this->workerLauncher(30_000, 0, callbacksAtMs: [
            5_000 => static fn() => $mutex->expire(self::lockName()),
        ]);

        $outcome = $this->supervisor($launcher, $mutex)->run(TaskId::fromString('report'), self::slot());

        self::assertSame(RunOutcome::Succeeded, $outcome);
        $errors = $this->logger->atLevel('error');
        self::assertCount(1, $errors);
        self::assertStringContainsString('lock lost', $errors[0]['message']);
        self::assertSame('report', $errors[0]['context']['task']);
        self::assertSame(self::SLOT, $errors[0]['context']['slot']);
    }

    public function testTransientRefreshFailureIsLoggedOncePerStreakAndRefreshingContinues(): void
    {
        $mutex = new FlakyMutex($this->store, refreshFailures: 2);

        $outcome = $this->supervisor($this->workerLauncher(30_000, 0), $mutex)->run(TaskId::fromString('report'), self::slot());

        self::assertSame(RunOutcome::Succeeded, $outcome);
        self::assertSame(3, $mutex->refreshAttempts);
        $errors = $this->logger->atLevel('error');
        self::assertCount(1, $errors);
        self::assertSame('report', $errors[0]['context']['task']);
        self::assertSame(self::SLOT, $errors[0]['context']['slot']);
        self::assertCount(1, $this->logger->atLevel('info'));
    }

    public function testReleaseFailureDoesNotChangeRecordedOutcome(): void
    {
        $mutex = new FlakyMutex($this->store, releaseFails: true);

        $outcome = $this->supervisor($this->workerLauncher(1_000, 0), $mutex)->run(TaskId::fromString('report'), self::slot());

        self::assertSame(RunOutcome::Succeeded, $outcome);
        self::assertCount(1, $this->logger->atLevel('error'));
    }

    public function testFinishFailureAfterSuccessPropagatesAndReleasesLock(): void
    {
        $closeRun = fn() => $this->ledger->finish(new RunId(1), RunOutcome::Failed, $this->clock->now(), RunFailure::fromExitCode(1));

        try {
            $this->supervisor($this->workerLauncher(1_000, 0, callbacksAtMs: [
                500 => $closeRun,
            ]))->run(TaskId::fromString('report'), self::slot());
            self::fail('RunNotOpen expected');
        } catch (RunNotOpen) {
            self::assertNotNull(new InMemoryMutex($this->store)->tryAcquire(self::lockName()), 'lock must be released');
        }
    }

    public function testUnexpectedFailureWhilePollingStopsWorkerBeforeReleasingLock(): void
    {
        $worker = null;
        $launcher = new FakeWorkerLauncher(function () use (&$worker): FakeWorker {
            $failing = static fn() => throw new \RuntimeException('password=secret');

            return $worker = new FakeWorker(30_000, 0, '', $this->clock, [
                500 => $failing,
            ]);
        });

        try {
            $this->supervisor($launcher)->run(TaskId::fromString('report'), self::slot());
            self::fail('RuntimeException expected');
        } catch (\RuntimeException) {
            self::assertNotNull($worker);
            self::assertTrue($worker->stopped);
            self::assertSame(\RuntimeException::class, $this->ledger->rows()[0]['error']);
            self::assertSame(RunOutcome::Failed, $this->ledger->rows()[0]['outcome']);
            self::assertNotNull(new InMemoryMutex($this->store)->tryAcquire(self::lockName()), 'lock must be released');
            self::assertCount(1, $this->logger->atLevel('error'));
        }
    }

    public function testMutexUnavailableAfterClaimRecordsFailureAndRethrows(): void
    {
        $launcher = $this->workerLauncher(1_000, 0);

        try {
            $this->supervisor($launcher, new UnavailableMutex())->run(TaskId::fromString('report'), self::slot());
            self::fail('MutexUnavailable expected');
        } catch (MutexUnavailable) {
            self::assertSame(RunOutcome::Failed, $this->ledger->rows()[0]['outcome']);
            self::assertSame(MutexUnavailable::class, $this->ledger->rows()[0]['error']);
            self::assertStringNotContainsString('backend is down', $this->ledger->rows()[0]['error']);
            self::assertInstanceOf(MutexUnavailable::class, $this->logger->atLevel('error')[0]['context']['exception']);
            self::assertSame(0, $launcher->started);
        }
    }

    public function testLockIsReleasedWhenWorkerLaunchFails(): void
    {
        $launcher = new FakeWorkerLauncher(static fn() => throw new \RuntimeException('cannot fork'));

        try {
            $this->supervisor($launcher)->run(TaskId::fromString('report'), self::slot());
            self::fail('RuntimeException expected');
        } catch (\RuntimeException) {
            self::assertSame(\RuntimeException::class, $this->ledger->rows()[0]['error']);
            self::assertSame(RunOutcome::Failed, $this->ledger->rows()[0]['outcome']);
            self::assertNotNull(new InMemoryMutex($this->store)->tryAcquire(self::lockName()), 'lock must be released');
        }
    }

    public function testFailingFailureRecordIsLoggedAndOriginalExceptionRethrown(): void
    {
        $original = new \RuntimeException('cannot fork');
        $launcher = new FakeWorkerLauncher(function () use ($original): never {
            $this->ledger->finish(new RunId(1), RunOutcome::Failed, $this->clock->now(), RunFailure::fromExitCode(1));

            throw $original;
        });

        try {
            $this->supervisor($launcher)->run(TaskId::fromString('report'), self::slot());
            self::fail('RuntimeException expected');
        } catch (\RuntimeException $e) {
            self::assertSame($original, $e);
            $errors = $this->logger->atLevel('error');
            self::assertCount(2, $errors);
            self::assertSame('Task run failure could not be recorded', $errors[1]['message']);
            self::assertInstanceOf(RunNotOpen::class, $errors[1]['context']['exception']);
            self::assertNotNull(new InMemoryMutex($this->store)->tryAcquire(self::lockName()), 'lock must be released');
        }
    }

    public function testAnonymousExceptionIsRecordedAsNearestNamedAncestor(): void
    {
        $launcher = new FakeWorkerLauncher(static fn() => throw new class('x') extends \RuntimeException {});

        try {
            $this->supervisor($launcher)->run(TaskId::fromString('report'), self::slot());
            self::fail('Exception expected');
        } catch (\RuntimeException) {
            self::assertSame(\RuntimeException::class, $this->ledger->rows()[0]['error']);
        }
    }

    public function testFailingWorkerStopStillRecordsFailureAndRethrowsOriginal(): void
    {
        $launcher = new FakeWorkerLauncher(function (): FakeWorker {
            $worker = new FakeWorker(30_000, 0, '', $this->clock, [
                500 => static fn() => throw new \LogicException('original'),
            ]);
            $worker->stopFails = true;

            return $worker;
        });

        try {
            $this->supervisor($launcher)->run(TaskId::fromString('report'), self::slot());
            self::fail('LogicException expected');
        } catch (\LogicException $e) {
            self::assertSame('original', $e->getMessage());
            self::assertSame(RunOutcome::Failed, $this->ledger->rows()[0]['outcome']);
            self::assertSame(\LogicException::class, $this->ledger->rows()[0]['error']);
        }
    }

    public function testShutdownStopsWorkerAndRecordsInterruptedRun(): void
    {
        $worker = null;
        $launcher = new FakeWorkerLauncher(function () use (&$worker): FakeWorker {
            return $worker = new FakeWorker(30_000, 0, '', $this->clock, [
                5_000 => $this->shutdown->request(...),
            ]);
        });

        $outcome = $this->supervisor($launcher)->run(TaskId::fromString('report'), self::slot());

        self::assertSame(RunOutcome::Failed, $outcome);
        self::assertNotNull($worker);
        self::assertTrue($worker->stopped);
        self::assertSame(RunOutcome::Failed, $this->ledger->rows()[0]['outcome']);
        self::assertSame('interrupted by shutdown', $this->ledger->rows()[0]['error']);
        self::assertNotNull(new InMemoryMutex($this->store)->tryAcquire(self::lockName()), 'lock must be released');
        self::assertSame([], $this->logger->atLevel('error'));
        $warnings = $this->logger->atLevel('warning');
        self::assertCount(1, $warnings);
        self::assertSame('Task run interrupted by shutdown', $warnings[0]['message']);
        self::assertSame('report', $warnings[0]['context']['task']);
        self::assertSame(self::SLOT, $warnings[0]['context']['slot']);
        self::assertArrayHasKey('exit_code', $warnings[0]['context']);
        self::assertArrayNotHasKey('stderr', $warnings[0]['context'], 'the worker wrote nothing to stderr');
    }

    public function testWorkerEndedByTheSameShutdownIsRecordedAsInterrupted(): void
    {
        $launcher = $this->workerLauncher(5_000, 143, 'Terminated', callbacksAtMs: [
            5_000 => $this->shutdown->request(...),
        ]);

        $outcome = $this->supervisor($launcher)->run(TaskId::fromString('report'), self::slot());

        self::assertSame(RunOutcome::Failed, $outcome);
        self::assertSame('interrupted by shutdown', $this->ledger->rows()[0]['error']);
        $warnings = $this->logger->atLevel('warning');
        self::assertCount(1, $warnings);
        self::assertSame(143, $warnings[0]['context']['exit_code']);
        self::assertSame(['Terminated'], $warnings[0]['context']['stderr']);
    }

    public function testWorkerThatSucceededBeforeShutdownIsRecordedAsSucceeded(): void
    {
        $launcher = $this->workerLauncher(5_000, 0, callbacksAtMs: [
            5_000 => $this->shutdown->request(...),
        ]);

        $outcome = $this->supervisor($launcher)->run(TaskId::fromString('report'), self::slot());

        self::assertSame(RunOutcome::Succeeded, $outcome);
        self::assertSame(RunOutcome::Succeeded, $this->ledger->rows()[0]['outcome']);
    }

    public function testShutdownAfterClaimBeforeWorkerStartsRecordsInterruptedRunWithoutWorker(): void
    {
        $launcher = $this->workerLauncher(1_000, 0);
        $shutdown = $this->shutdown;
        $signalledWhileLocking = new readonly class(new InMemoryMutex($this->store), $shutdown) implements Mutex {
            public function __construct(
                private Mutex $mutex,
                private FakeShutdownSignal $shutdown,
            ) {}

            public function tryAcquire(LockName $name): ?Lock
            {
                $this->shutdown->request();

                return $this->mutex->tryAcquire($name);
            }

            public function acquire(LockName $name, int $timeoutMs): ?Lock
            {
                return $this->mutex->acquire($name, $timeoutMs);
            }
        };

        $outcome = $this->supervisor($launcher, $signalledWhileLocking)->run(TaskId::fromString('report'), self::slot());

        self::assertSame(RunOutcome::Failed, $outcome);
        self::assertSame(0, $launcher->started);
        self::assertSame('interrupted by shutdown', $this->ledger->rows()[0]['error']);
        self::assertNotNull(new InMemoryMutex($this->store)->tryAcquire(self::lockName()), 'lock must be released');
        $warnings = $this->logger->atLevel('warning');
        self::assertCount(1, $warnings);
        self::assertArrayNotHasKey('exit_code', $warnings[0]['context'], 'no worker ran');
    }

    public function testShutdownBeforeClaimLeavesTheSlotUnclaimed(): void
    {
        $launcher = $this->workerLauncher(1_000, 0);
        $this->shutdown->request();

        $outcome = $this->supervisor($launcher)->run(TaskId::fromString('report'), self::slot());

        self::assertSame(RunOutcome::SkippedShutdown, $outcome);
        self::assertSame([], $this->ledger->rows());
        self::assertSame(0, $launcher->started);
        $warnings = $this->logger->atLevel('warning');
        self::assertCount(1, $warnings);
        self::assertSame('Task run skipped: shutdown requested before claim', $warnings[0]['message']);
        self::assertSame('report', $warnings[0]['context']['task']);
        self::assertSame(self::SLOT, $warnings[0]['context']['slot']);
        self::assertCount(1, $this->logger->records);
    }

    public function testClaimFailureIsLoggedOnceAndRethrownWithoutRecordingAFailure(): void
    {
        $failure = new \RuntimeException('ledger is down');
        $launcher = $this->workerLauncher(1_000, 0);

        try {
            $this->supervisor($launcher, ledger: new UnavailableRunLedger($failure))->run(TaskId::fromString('report'), self::slot());
            self::fail('RuntimeException expected');
        } catch (\RuntimeException $e) {
            self::assertSame($failure, $e);
            self::assertCount(1, $this->logger->records);
            self::assertSame('error', $this->logger->records[0]['level']);
            self::assertSame('Task run claim failed', $this->logger->records[0]['message']);
            self::assertSame('report', $this->logger->records[0]['context']['task']);
            self::assertSame(self::SLOT, $this->logger->records[0]['context']['slot']);
            self::assertSame($failure, $this->logger->records[0]['context']['exception']);
            self::assertSame(0, $launcher->started);
        }
    }

    public function testUnknownTaskThrowsBeforeClaim(): void
    {
        try {
            $this->supervisor($this->workerLauncher(1_000, 0))->run(TaskId::fromString('missing'), self::slot());
            self::fail('UnknownTask expected');
        } catch (UnknownTask) {
            self::assertSame([], $this->ledger->rows());
        }
    }

    /**
     * @return iterable<string, array{int, int, string}>
     */
    public static function invalidIntervals(): iterable
    {
        yield 'zero poll interval' => [0, 10_000, 'poll'];
        yield 'negative poll interval' => [-1, 10_000, 'poll'];
        yield 'zero refresh interval' => [200, 0, 'refresh'];
        yield 'negative refresh interval' => [200, -5, 'refresh'];
    }

    #[DataProvider('invalidIntervals')]
    public function testRejectsIntervalsBelowOneMillisecond(int $pollIntervalMs, int $refreshIntervalMs, string $named): void
    {
        try {
            new TaskSupervisor(new TaskRegistry(), $this->ledger, new InMemoryMutex($this->store), $this->workerLauncher(1_000, 0), $this->clock, $this->shutdown, $this->logger, 'host-a', $pollIntervalMs, $refreshIntervalMs);
            self::fail('Expected InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString($named, $e->getMessage());
        }
    }

    public function testAcceptsOneMillisecondIntervals(): void
    {
        $registry = new TaskRegistry();
        $registry->add(new ScheduledTask(TaskId::fromString('report'), CronExpression::fromString('* * * * *'), NoopJob::class));
        $supervisor = new TaskSupervisor($registry, $this->ledger, new InMemoryMutex($this->store), $this->workerLauncher(5, 0), $this->clock, $this->shutdown, $this->logger, 'host-a', 1, 1);

        self::assertSame(RunOutcome::Succeeded, $supervisor->run(TaskId::fromString('report'), self::slot()));
    }

    /**
     * @param array<int, \Closure(): void> $callbacksAtMs
     */
    private function workerLauncher(int $runsForMs, int $exitCode, string $stderr = '', array $callbacksAtMs = [], ?string $failureClass = null): FakeWorkerLauncher
    {
        return new FakeWorkerLauncher(fn() => new FakeWorker($runsForMs, $exitCode, $stderr, $this->clock, $callbacksAtMs, $failureClass));
    }

    private function supervisor(FakeWorkerLauncher $launcher, ?Mutex $mutex = null, bool $preventOverlap = true, ?RunLedger $ledger = null): TaskSupervisor
    {
        $registry = new TaskRegistry();
        $registry->add(new ScheduledTask(TaskId::fromString('report'), CronExpression::fromString('* * * * *'), NoopJob::class, preventOverlap: $preventOverlap));

        return new TaskSupervisor($registry, $ledger ?? $this->ledger, $mutex ?? new InMemoryMutex($this->store), $launcher, $this->clock, $this->shutdown, $this->logger, 'host-a');
    }

    private static function slot(): ScheduledSlot
    {
        return ScheduledSlot::fromString(self::SLOT);
    }

    private static function lockName(): LockName
    {
        return LockName::fromString('task.report');
    }
}
