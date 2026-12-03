<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Support\Scheduling;

use Emorfiq\Scheduling\Application\RunHistoryPruner;

final class RecordingRunHistoryPruner implements RunHistoryPruner
{
    /**
     * @var list<array{before: \DateTimeImmutable, batchSize: int}>
     */
    public array $calls = [];

    public function __construct(
        private readonly int $deleted = 0
    ) {}

    public function prune(\DateTimeImmutable $before, int $batchSize): int
    {
        $this->calls[] = [
            'before' => $before,
            'batchSize' => $batchSize,
        ];

        return $this->deleted;
    }
}
