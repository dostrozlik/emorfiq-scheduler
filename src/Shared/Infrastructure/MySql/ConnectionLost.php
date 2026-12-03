<?php

declare(strict_types=1);

namespace Emorfiq\Shared\Infrastructure\MySql;

/**
 * Tells a lost connection, which takes the session with its locks, from any other failed query.
 */
final readonly class ConnectionLost
{
    // Server gone away, connection lost during query, disconnected for inactivity (wait_timeout, MySQL 8.0.24+).
    private const array CODES = [2006, 2013, 4031];

    private function __construct() {}

    public static function is(\PDOException $exception): bool
    {
        return in_array($exception->errorInfo[1] ?? null, self::CODES, true);
    }
}
