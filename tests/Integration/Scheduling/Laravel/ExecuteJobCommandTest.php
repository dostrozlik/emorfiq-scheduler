<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Integration\Scheduling\Laravel;

use Emorfiq\Scheduling\Application\JobFactory;
use Emorfiq\Tests\LaravelTestCase;
use Emorfiq\Tests\Support\RecordFile;
use Emorfiq\Tests\Support\Scheduling\RecordingJobFactory;
use Emorfiq\Tests\Support\Scheduling\SpyLogger;
use Illuminate\Contracts\Console\Kernel;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Output\BufferedOutput;

final class ExecuteJobCommandTest extends LaravelTestCase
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

    public function testRunsJobAndExitsZero(): void
    {
        $exitCode = $this->execute('fixture.recording');

        self::assertSame(0, $exitCode);
        self::assertSame("fixture.recording 2026-12-03T08:00Z\n", $this->recordFile->contents());
    }

    public function testFailureWritesMessageThenMarkerAsLastStderrLine(): void
    {
        [$exitCode, $stderr] = $this->capture('fixture.failing');

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('RuntimeException: boom', $stderr);
        $lines = explode("\n", rtrim($stderr, "\n"));
        self::assertSame('scheduler:failed-job-exception=RuntimeException', end($lines));
    }

    public function testAnonymousExceptionIsReportedAsNearestNamedClass(): void
    {
        $this->app->instance(JobFactory::class, new RecordingJobFactory(new class('boom') extends \RuntimeException {}));

        [$exitCode, $stderr] = $this->capture('fixture.recording');

        self::assertSame(1, $exitCode);
        $lines = explode("\n", rtrim($stderr, "\n"));
        self::assertSame('scheduler:failed-job-exception=RuntimeException', end($lines));
    }

    public function testFailureIsLoggedWithTaskSlotAndFullException(): void
    {
        $logger = new SpyLogger();
        $this->app->instance(LoggerInterface::class, $logger);

        $this->capture('fixture.failing');

        $errors = $logger->atLevel('error');
        self::assertCount(1, $errors);
        self::assertSame('fixture.failing', $errors[0]['context']['task']);
        self::assertSame('2026-12-03T08:00Z', $errors[0]['context']['slot']);
        $exception = $errors[0]['context']['exception'];
        self::assertInstanceOf(\RuntimeException::class, $exception);
        self::assertSame('boom', $exception->getMessage());
        self::assertStringContainsString('FailingJob->run(', $exception->getTraceAsString());
    }

    public function testFailingLoggerStillEndsWithMarker(): void
    {
        $this->app->instance(LoggerInterface::class, new class() extends AbstractLogger {
            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                throw new \LogicException('log is broken');
            }
        });

        [$exitCode, $stderr] = $this->capture('fixture.failing');

        self::assertSame(1, $exitCode);
        self::assertStringEndsWith("scheduler:failed-job-exception=RuntimeException\n", $stderr);
    }

    public function testUnknownTaskIsAFailureWithMarker(): void
    {
        [$exitCode, $stderr] = $this->capture('no.such-task');

        self::assertSame(1, $exitCode);
        self::assertStringEndsWith("scheduler:failed-job-exception=Emorfiq\\Scheduling\\Domain\\UnknownTask\n", $stderr);
    }

    private function execute(string $taskId): int
    {
        return $this->app->make(Kernel::class)->call('scheduler:execute-job', [
            'taskId' => $taskId,
            'slot' => '2026-12-03T08:00Z',
        ]);
    }

    public function testBrokenTasksFileStillEndsWithMarker(): void
    {
        config()->set('scheduler.tasks_path', dirname(__DIR__, 3) . '/EndToEnd/Fixtures/broken-tasks.php');

        [$exitCode, $stderr] = $this->capture('fixture.recording');

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('tasks file is broken', $stderr);
        self::assertStringEndsWith("scheduler:failed-job-exception=LogicException\n", $stderr);
    }

    /**
     * @return array{int, string}
     */
    private function capture(string $taskId): array
    {
        $output = new BufferedOutput();
        $exitCode = $this->app->make(Kernel::class)->call(
            'scheduler:execute-job',
            [
                'taskId' => $taskId,
                'slot' => '2026-12-03T08:00Z',
            ],
            $output,
        );

        return [$exitCode, $output->fetch()];
    }
}
