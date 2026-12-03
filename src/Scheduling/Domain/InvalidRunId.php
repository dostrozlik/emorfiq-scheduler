<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Domain;

final class InvalidRunId extends SchedulingException
{
    public static function forValue(int $value): self
    {
        return new self(sprintf('Run id must be positive, got %d.', $value));
    }
}
