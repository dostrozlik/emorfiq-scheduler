<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Unit\Scheduling;

use Emorfiq\Scheduling\Domain\RunFailure;
use Emorfiq\Scheduling\Domain\RunOutcome;
use Emorfiq\Scheduling\Domain\ScheduledSlot;
use Emorfiq\Scheduling\Domain\TaskId;
use Emorfiq\Tests\Support\Scheduling\InMemoryRunLedger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The fake enforces the RunLedger::finish() contract like the MySQL ledger, so supervisor tests catch a violation.
 */
final class InMemoryRunLedgerTest extends TestCase
{
    /**
     * @return iterable<string, array{RunOutcome, ?RunFailure}>
     */
    public static function invalidResults(): iterable
    {
        yield 'already claimed' => [RunOutcome::SkippedAlreadyClaimed, null];
        yield 'shutdown' => [RunOutcome::SkippedShutdown, null];
        yield 'failed without failure' => [RunOutcome::Failed, null];
        yield 'succeeded with failure' => [RunOutcome::Succeeded, RunFailure::fromExitCode(1)];
        yield 'skipped overlap with failure' => [RunOutcome::SkippedOverlap, RunFailure::fromExitCode(1)];
    }

    #[DataProvider('invalidResults')]
    public function testFinishRejectsAnInvalidResult(RunOutcome $outcome, ?RunFailure $failure): void
    {
        $ledger = new InMemoryRunLedger();
        $run = $ledger->claim(TaskId::fromString('report'), ScheduledSlot::fromString('2026-12-03T08:00Z'), 'host-a', new \DateTimeImmutable());
        self::assertNotNull($run);

        try {
            $ledger->finish($run, $outcome, new \DateTimeImmutable(), $failure);
            self::fail('Expected InvalidArgumentException.');
        } catch (\InvalidArgumentException) {
        }

        self::assertNull($ledger->rows()[0]['outcome']);
    }
}
