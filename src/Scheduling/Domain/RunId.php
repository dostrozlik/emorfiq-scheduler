<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Domain;

final readonly class RunId
{
    public function __construct(
        public int $value
    ) {
        if ($value < 1) {
            throw InvalidRunId::forValue($value);
        }
    }
}
