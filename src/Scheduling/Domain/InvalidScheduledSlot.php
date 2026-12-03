<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Domain;

final class InvalidScheduledSlot extends SchedulingException
{
    public static function forValue(string $value): self
    {
        return new self(sprintf('Scheduled slot must match Y-m-d\\TH:i\\Z and be a real date, got %s.', self::render($value)));
    }
}
