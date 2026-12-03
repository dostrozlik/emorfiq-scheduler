<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Support;

final class RedisConnections
{
    public const int TEST_DATABASE = 15;

    /**
     * Throws unless both the connection and the SELECT succeed, so a flush can never hit another database.
     */
    public static function create(int $database = self::TEST_DATABASE): \Redis
    {
        $redis = new \Redis();

        if ($redis->connect(self::env('REDIS_HOST'), (int) self::env('REDIS_PORT')) !== true) {
            throw new \RuntimeException('Cannot connect to Redis.');
        }

        if ($redis->select($database) !== true) {
            throw new \RuntimeException(sprintf('Cannot select Redis database %d.', $database));
        }

        return $redis;
    }

    private static function env(string $key): string
    {
        $value = getenv($key);

        return $value === false ? '' : $value;
    }
}
