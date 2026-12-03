<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Domain;

final class RunNotOpen extends SchedulingException
{
    public static function forRun(RunId $run): self
    {
        return new self(sprintf('Run %d does not exist or is already finished.', $run->value));
    }
}
