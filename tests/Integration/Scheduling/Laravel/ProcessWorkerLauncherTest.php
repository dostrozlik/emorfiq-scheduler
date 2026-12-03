<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Integration\Scheduling\Laravel;

use Emorfiq\Scheduling\Application\Worker;
use Emorfiq\Scheduling\Application\WorkerLauncher;
use Emorfiq\Scheduling\Domain\ScheduledSlot;
use Emorfiq\Scheduling\Domain\TaskId;
use Emorfiq\Tests\LaravelTestCase;
use Emorfiq\Tests\Support\RecordFile;

final class ProcessWorkerLauncherTest extends LaravelTestCase
{
    private RecordFile $recordFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->recordFile = RecordFile::create();
    }

    protected function tearDown(): void
    {
        $this->recordFile->delete();

        parent::tearDown();
    }

    public function testRunsSuccessfulJobInSeparateProcess(): void
    {
        $worker = $this->start('fixture.recording');
        $this->waitFor($worker);

        self::assertSame(0, $worker->exitCode());
        self::assertNull($worker->failureClass());
        self::assertSame("fixture.recording 2026-12-03T08:00Z\n", $this->recordFile->contents());
    }

    public function testReportsFailureWithMarkerAsLastStderrLine(): void
    {
        $worker = $this->start('fixture.failing');
        $this->waitFor($worker);

        self::assertSame(1, $worker->exitCode());
        self::assertStringContainsString('RuntimeException: boom', $worker->errorOutput());
        self::assertStringEndsWith("scheduler:failed-job-exception=RuntimeException\n", $worker->errorOutput());
        self::assertSame(\RuntimeException::class, $worker->failureClass());
    }

    public function testExitCodeIsNullWhileRunningAndStopTerminatesWorker(): void
    {
        $worker = $this->start('fixture.slow');

        self::assertTrue($worker->isRunning());
        self::assertNull($worker->exitCode());

        $worker->stop();

        self::assertFalse($worker->isRunning());
        self::assertNotSame(0, $worker->exitCode());
        self::assertSame('', $this->recordFile->contents());
    }

    public function testKeepsOnlyBoundedStderrTailAndDiscardsStdout(): void
    {
        $worker = $this->start('fixture.noisy');
        $this->waitFor($worker);

        self::assertSame(1, $worker->exitCode());
        self::assertLessThanOrEqual(65_536, strlen($worker->errorOutput()));
        self::assertStringEndsWith("scheduler:failed-job-exception=RuntimeException\n", $worker->errorOutput());
    }

    private function start(string $taskId): Worker
    {
        return $this->app->make(WorkerLauncher::class)->start(
            TaskId::fromString($taskId),
            ScheduledSlot::fromString('2026-12-03T08:00Z'),
        );
    }

    private function waitFor(Worker $worker): void
    {
        $deadline = microtime(true) + 30;

        while ($worker->isRunning() && microtime(true) < $deadline) {
            usleep(20_000);
        }

        self::assertFalse($worker->isRunning(), 'Worker did not finish in time.');
    }
}
