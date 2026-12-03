<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Integration\Scheduling\Laravel;

use Emorfiq\Scheduling\Domain\RunLedger;
use Emorfiq\Tests\LaravelTestCase;
use Emorfiq\Tests\Support\Scheduling\SpyLogger;
use Emorfiq\Tests\Support\Scheduling\UnavailableRunLedger;
use Illuminate\Contracts\Console\Kernel;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Output\BufferedOutput;

final class RunTaskCommandLedgerFailureTest extends LaravelTestCase
{
    public function testFailedClaimIsLoggedOnceAndExitsOne(): void
    {
        $failure = new \PDOException('SQLSTATE[HY000]: General error: 1290 read-only');
        $this->app->instance(RunLedger::class, new UnavailableRunLedger($failure));
        $logger = new SpyLogger();
        $this->app->instance(LoggerInterface::class, $logger);
        $output = new BufferedOutput();

        $exitCode = $this->app->make(Kernel::class)->call('scheduler:run-task', [
            'taskId' => 'fixture.recording',
            'slot' => '2026-12-03T08:00Z',
        ], $output);

        self::assertSame(1, $exitCode);
        self::assertSame("PDOException\n", $output->fetch());
        self::assertCount(1, $logger->records);
        self::assertSame('Task run claim failed', $logger->records[0]['message']);
        self::assertSame($failure, $logger->records[0]['context']['exception']);
    }
}
