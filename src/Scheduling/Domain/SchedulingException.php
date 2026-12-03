<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Domain;

abstract class SchedulingException extends \RuntimeException
{
    protected static function render(string $input): string
    {
        $shown = json_encode(substr($input, 0, 50), JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);

        return strlen($input) > 50 ? $shown . '...' : $shown;
    }
}
