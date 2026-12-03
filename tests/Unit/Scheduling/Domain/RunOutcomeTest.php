<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Unit\Scheduling\Domain;

use Emorfiq\Scheduling\Domain\RunFailure;
use Emorfiq\Scheduling\Domain\RunOutcome;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RunOutcomeTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function values(): iterable
    {
        foreach (['succeeded', 'failed', 'skipped_already_claimed', 'skipped_overlap', 'skipped_shutdown'] as $value) {
            yield $value => [$value];
        }
    }

    #[DataProvider('values')]
    public function testOutcomeHasStableValue(string $value): void
    {
        self::assertSame($value, RunOutcome::from($value)->value);
    }

    /**
     * @return iterable<string, array{RunOutcome, bool}>
     */
    public static function persistence(): iterable
    {
        yield 'succeeded' => [RunOutcome::Succeeded, true];
        yield 'failed' => [RunOutcome::Failed, true];
        yield 'skipped overlap' => [RunOutcome::SkippedOverlap, true];
        yield 'skipped already claimed' => [RunOutcome::SkippedAlreadyClaimed, false];
        yield 'skipped shutdown' => [RunOutcome::SkippedShutdown, false];
    }

    #[DataProvider('persistence')]
    public function testOnlyOutcomesOfAClaimedRunArePersisted(RunOutcome $outcome, bool $persisted): void
    {
        self::assertSame($persisted, $outcome->isPersisted());
    }

    /**
     * @return iterable<string, array{RunOutcome, ?RunFailure}>
     */
    public static function recordableResults(): iterable
    {
        yield 'succeeded' => [RunOutcome::Succeeded, null];
        yield 'skipped overlap' => [RunOutcome::SkippedOverlap, null];
        yield 'failed with exit code' => [RunOutcome::Failed, RunFailure::fromExitCode(1)];
        yield 'failed by shutdown' => [RunOutcome::Failed, RunFailure::interrupted()];
    }

    #[DataProvider('recordableResults')]
    public function testRecordableResultIsAccepted(RunOutcome $outcome, ?RunFailure $failure): void
    {
        $outcome->assertRecordable($failure);

        self::assertTrue($outcome->isPersisted());
    }

    /**
     * @return iterable<string, array{RunOutcome, ?RunFailure, string}>
     */
    public static function unrecordableResults(): iterable
    {
        yield 'already claimed' => [RunOutcome::SkippedAlreadyClaimed, null, 'Outcome "skipped_already_claimed" is never recorded in the run ledger.'];
        yield 'shutdown' => [RunOutcome::SkippedShutdown, null, 'Outcome "skipped_shutdown" is never recorded in the run ledger.'];
        yield 'shutdown with failure' => [RunOutcome::SkippedShutdown, RunFailure::interrupted(), 'Outcome "skipped_shutdown" is never recorded in the run ledger.'];
        yield 'failed without failure' => [RunOutcome::Failed, null, 'Outcome "failed" requires a failure.'];
        yield 'succeeded with failure' => [RunOutcome::Succeeded, RunFailure::fromExitCode(1), 'Outcome "succeeded" takes no failure.'];
        yield 'skipped overlap with failure' => [RunOutcome::SkippedOverlap, RunFailure::fromExitCode(1), 'Outcome "skipped_overlap" takes no failure.'];
    }

    #[DataProvider('unrecordableResults')]
    public function testUnrecordableResultIsRejected(RunOutcome $outcome, ?RunFailure $failure, string $message): void
    {
        try {
            $outcome->assertRecordable($failure);
            self::fail('Expected InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
            self::assertSame($message, $e->getMessage());
        }
    }
}
