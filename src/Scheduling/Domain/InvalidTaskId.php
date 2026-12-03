<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Domain;

final class InvalidTaskId extends SchedulingException
{
    public static function forId(string $id): self
    {
        return new self(sprintf('Task id must be 1-100 characters of lowercase [a-z0-9] groups joined by single ".", "_" or "-", got %s.', self::render($id)));
    }
}
