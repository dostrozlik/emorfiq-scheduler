<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Application;

use Psr\Log\LoggerInterface;

/**
 * Keeps the run history to a number of days, for scheduler:prune-runs and the scheduled pruning job.
 */
final readonly class RunHistoryRetention
{
    private const int MAX_DAYS = 36_500;

    private const int MIN_BATCH_SIZE = 100;

    private const int MAX_BATCH_SIZE = 50_000;

    public function __construct(
        private RunHistoryPruner $pruner,
        private Clock $clock,
        private LoggerInterface $logger,
        private int $days,
        private int $batchSize,
    ) {
        self::check($days, $batchSize);
    }

    /**
     * Deletes the runs whose slot is older than $days (default: the configured retention) before now.
     *
     * @throws \InvalidArgumentException when $days is outside 1 to 36 500 or $batchSize outside 100 to 50 000
     */
    public function prune(?int $days = null, ?int $batchSize = null): int
    {
        $days ??= $this->days;
        $batchSize ??= $this->batchSize;
        self::check($days, $batchSize);

        $before = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->modify(sprintf('-%d days', $days));
        $deleted = $this->pruner->prune($before, $batchSize);

        $this->logger->info('Run history pruned', [
            'before' => $before->format(\DATE_ATOM),
            'deleted' => $deleted,
        ]);

        return $deleted;
    }

    private static function check(int $days, int $batchSize): void
    {
        // The cap keeps the boundary a valid date.
        if ($days < 1 || $days > self::MAX_DAYS) {
            throw new \InvalidArgumentException(sprintf('Retention (%d days) must be between 1 and %d days.', $days, self::MAX_DAYS));
        }

        if ($batchSize < self::MIN_BATCH_SIZE || $batchSize > self::MAX_BATCH_SIZE) {
            throw new \InvalidArgumentException(sprintf(
                'Batch size (%d) must be between %d and %d.',
                $batchSize,
                self::MIN_BATCH_SIZE,
                self::MAX_BATCH_SIZE,
            ));
        }
    }
}
