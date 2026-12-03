<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Integration\Scheduling;

use Emorfiq\Scheduling\Infrastructure\Process\ProcessWorker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class ProcessWorkerTest extends TestCase
{
    #[DataProvider('stderrTails')]
    public function testFailureClassComesOnlyFromATrustedMarkerOnTheLastStderrLine(string $stderr, ?string $expected): void
    {
        $worker = ProcessWorker::start(new Process([PHP_BINARY, '-r', 'fwrite(STDERR, $argv[1]); exit(1);', $stderr]));
        $deadline = microtime(true) + 10;

        while ($worker->isRunning() && microtime(true) < $deadline) {
            usleep(10_000);
        }

        self::assertSame(1, $worker->exitCode());
        self::assertSame($stderr, $worker->errorOutput());
        self::assertSame($expected, $worker->failureClass());
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function stderrTails(): iterable
    {
        yield 'marker last' => ["RuntimeException: boom\nscheduler:failed-job-exception=RuntimeException\n", \RuntimeException::class];
        yield 'namespaced marker' => ["noise\nscheduler:failed-job-exception=Emorfiq\\Scheduling\\Domain\\UnknownTask", 'Emorfiq\Scheduling\Domain\UnknownTask'];
        yield 'no marker' => ['Killed', null];
        yield 'marker not last' => ["scheduler:failed-job-exception=RuntimeException\nmore output", null];
        yield 'not a class name' => ['scheduler:failed-job-exception=Foo; DROP TABLE', null];
        yield 'not a throwable' => ['scheduler:failed-job-exception=stdClass', null];
        yield 'unknown class' => ['scheduler:failed-job-exception=Does\Not\Exist', null];
        yield 'facade alias' => ['scheduler:failed-job-exception=Facades\Foo', null];
        yield 'too long' => ['scheduler:failed-job-exception=' . str_repeat('A', 201), null];
    }
}
