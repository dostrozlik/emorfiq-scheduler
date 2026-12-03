<?php

declare(strict_types=1);

namespace Emorfiq\Mutex\Domain;

final class InvalidLockName extends MutexException
{
    public static function forName(string $name): self
    {
        return new self(sprintf('Lock name must be 1-200 characters of [A-Za-z0-9._:-], got %s.', self::render($name)));
    }

    private static function render(string $name): string
    {
        $shown = json_encode(substr($name, 0, 50), JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);

        return strlen($name) > 50 ? $shown . '...' : $shown;
    }
}
