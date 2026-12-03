<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Domain;

final class InvalidScheduledTask extends SchedulingException
{
    public static function forJob(string $job): self
    {
        return new self(sprintf('Job must be an existing class implementing %s, got %s.', Job::class, self::render($job)));
    }
}
