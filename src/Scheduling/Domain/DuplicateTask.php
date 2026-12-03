<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Domain;

final class DuplicateTask extends SchedulingException
{
    public static function forId(TaskId $id): self
    {
        return new self(sprintf('Task %s is already registered.', self::render($id->toString())));
    }
}
