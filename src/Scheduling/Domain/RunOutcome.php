<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Domain;

/**
 * Succeeded, Failed and SkippedOverlap are recorded in the RunLedger; SkippedAlreadyClaimed (the row belongs to the
 * host that won the claim) and SkippedShutdown (the slot was left unclaimed) are only returned by the supervisor.
 */
enum RunOutcome: string
{
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case SkippedAlreadyClaimed = 'skipped_already_claimed';
    case SkippedOverlap = 'skipped_overlap';
    case SkippedShutdown = 'skipped_shutdown';

    /**
     * Whether RunLedger::finish() records this outcome; the others belong to runs this host never claimed.
     */
    public function isPersisted(): bool
    {
        return match ($this) {
            self::Succeeded, self::Failed, self::SkippedOverlap => true,
            self::SkippedAlreadyClaimed, self::SkippedShutdown => false,
        };
    }

    /**
     * The result contract of RunLedger::finish(): a persisted outcome, with a failure for Failed and none otherwise.
     *
     * @throws \InvalidArgumentException when the outcome is not persisted or the failure does not fit it
     */
    public function assertRecordable(?RunFailure $failure): void
    {
        if (! $this->isPersisted()) {
            throw new \InvalidArgumentException(sprintf('Outcome "%s" is never recorded in the run ledger.', $this->value));
        }

        if (($this === self::Failed) !== ($failure !== null)) {
            throw new \InvalidArgumentException(sprintf(
                'Outcome "%s" %s.',
                $this->value,
                $this === self::Failed ? 'requires a failure' : 'takes no failure',
            ));
        }
    }
}
