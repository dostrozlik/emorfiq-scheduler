<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Support;

/**
 * The only way tests open MySQL connections; tests truncate tables, so it refuses every database but scheduler_test.
 */
final class MySqlConnections
{
    public const string TEST_DATABASE = 'scheduler_test';

    public static function create(?string $database = null, int $errorMode = \PDO::ERRMODE_EXCEPTION): \PDO
    {
        return new \PDO(...self::arguments($database, $errorMode));
    }

    /**
     * The PDO constructor arguments of create(), for PDO test doubles.
     *
     * @return array{string, string, string, array<int, mixed>}
     */
    public static function arguments(?string $database = null, int $errorMode = \PDO::ERRMODE_EXCEPTION): array
    {
        $database ??= self::env('DB_DATABASE');

        if ($database !== self::TEST_DATABASE) {
            throw new \LogicException(sprintf('Tests connect only to %s, not to %s.', self::TEST_DATABASE, $database));
        }

        return [
            sprintf(
                'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
                self::env('DB_HOST'),
                self::env('DB_PORT'),
                $database,
            ),
            self::env('DB_USERNAME'),
            self::env('DB_PASSWORD'),
            [
                \PDO::ATTR_ERRMODE => $errorMode,
                \PDO::ATTR_EMULATE_PREPARES => false,
            ],
        ];
    }

    private static function env(string $key): string
    {
        $value = getenv($key);

        return $value === false ? '' : $value;
    }
}
