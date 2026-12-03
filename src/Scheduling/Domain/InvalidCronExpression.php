<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Domain;

final class InvalidCronExpression extends SchedulingException
{
    public static function forExpression(string $expression): self
    {
        return new self(sprintf('Invalid cron expression %s.', self::render($expression)));
    }
}
