<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Domain;

final class UnknownTask extends SchedulingException
{
    public static function forId(TaskId $id): self
    {
        return new self(sprintf('Task %s is not registered.', self::render($id->toString())));
    }
}
