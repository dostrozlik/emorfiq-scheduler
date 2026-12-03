<?php

declare(strict_types=1);

namespace Emorfiq\Mutex\Domain;

final class LockLost extends MutexException
{
    public static function forName(LockName $name): self
    {
        return new self(sprintf('Lock "%s" is no longer held by this owner.', $name->toString()));
    }
}
