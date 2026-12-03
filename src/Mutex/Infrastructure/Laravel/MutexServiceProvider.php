<?php

declare(strict_types=1);

namespace Emorfiq\Mutex\Infrastructure\Laravel;

use Emorfiq\Mutex\Domain\Mutex;
use Emorfiq\Mutex\Infrastructure\LazyMutex;
use Emorfiq\Mutex\Infrastructure\MySql\MySqlMutex;
use Emorfiq\Mutex\Infrastructure\Redis\RedisMutex;
use Emorfiq\Shared\Infrastructure\MySql\ConnectionFailed;
use Emorfiq\Shared\Infrastructure\MySql\MySqlConnectionFactory;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

final class MutexServiceProvider extends ServiceProvider
{
    private const float REDIS_CONNECT_TIMEOUT_SECONDS = 2.0;

    private const float REDIS_READ_TIMEOUT_SECONDS = 5.0;

    private const int MIN_LOCK_WAIT_TIMEOUT_SECONDS = 10;

    public function register(): void
    {
        $this->app->singleton(Mutex::class, static function (Application $app): Mutex {
            $config = $app->make('config');
            $backend = $config->string('scheduler.mutex');

            // Only the connection is deferred: a misconfiguration fails here, before the supervisor claims a slot.
            $connect = match ($backend) {
                'mysql' => self::mysql($config),
                'redis' => self::redis($config),
                default => throw new \InvalidArgumentException(sprintf('Unknown scheduler mutex "%s"; use "mysql" or "redis".', $backend)),
            };
            self::checkRefreshInterval($config, $backend);

            return new LazyMutex($connect);
        });
    }

    /**
     * The supervisor refreshes its lock every scheduler.supervisor.refresh_interval_ms, but only between two polls of its
     * worker, so a refresh can come up to scheduler.supervisor.poll_interval_ms late; only the backend knows how long a
     * lock survives without a refresh.
     */
    private static function checkRefreshInterval(Repository $config, string $backend): void
    {
        $refreshIntervalMs = $config->integer('scheduler.supervisor.refresh_interval_ms');
        $pollIntervalMs = $config->integer('scheduler.supervisor.poll_interval_ms');
        $budgetMs = $refreshIntervalMs + $pollIntervalMs;

        [$limitMs, $limit] = match ($backend) {
            // At half the TTL or more a single failed refresh already lets the lease expire before the next attempt.
            'redis' => [
                $config->integer('scheduler.redis.ttl_ms'),
                sprintf('scheduler.redis.ttl_ms (%d)', $config->integer('scheduler.redis.ttl_ms')),
            ],
            // mysql (the caller has already rejected any other backend): the server drops a lock connection that stays
            // idle for its wait_timeout, so refreshes must keep it busy.
            default => [
                $config->integer('scheduler.mysql.lock_wait_timeout_s') * 1_000,
                sprintf('scheduler.mysql.lock_wait_timeout_s (%d s)', $config->integer('scheduler.mysql.lock_wait_timeout_s')),
            ],
        };

        if ($budgetMs * 2 >= $limitMs) {
            throw new \InvalidArgumentException(sprintf(
                'scheduler.supervisor.refresh_interval_ms (%d) + scheduler.supervisor.poll_interval_ms (%d) must be less than half of %s.',
                $refreshIntervalMs,
                $pollIntervalMs,
                $limit,
            ));
        }
    }

    /**
     * @return \Closure(): MySqlMutex
     */
    private static function mysql(Repository $config): \Closure
    {
        $lockWaitTimeoutS = $config->integer('scheduler.mysql.lock_wait_timeout_s');
        if ($lockWaitTimeoutS < self::MIN_LOCK_WAIT_TIMEOUT_SECONDS) {
            throw new \InvalidArgumentException(sprintf(
                'scheduler.mysql.lock_wait_timeout_s (%d) must be at least %d seconds.',
                $lockWaitTimeoutS,
                self::MIN_LOCK_WAIT_TIMEOUT_SECONDS,
            ));
        }

        $host = $config->string('scheduler.mysql.host');
        $port = $config->integer('scheduler.mysql.port');
        $database = $config->string('scheduler.mysql.database');
        $username = $config->string('scheduler.mysql.username');
        $password = $config->string('scheduler.mysql.password');
        $sslCa = $config->get('scheduler.mysql.ssl_ca');
        $sslCa = is_string($sslCa) ? $sslCa : null;
        $verifyServerCert = $config->boolean('scheduler.mysql.ssl_verify_server_cert');

        return static function () use ($host, $port, $database, $username, $password, $sslCa, $verifyServerCert, $lockWaitTimeoutS): MySqlMutex {
            // A dedicated connection: the lock lives and dies with it, so nothing else may share it.
            $connection = MySqlConnectionFactory::create($host, $port, $database, $username, $password, $sslCa, $verifyServerCert);
            // A holder that vanished without closing its socket (power loss, partition) keeps the lock until the server
            // drops the idle connection; the default wait_timeout of 8 hours would block the task that long.
            try {
                $connection->exec(sprintf('SET SESSION wait_timeout = %d', $lockWaitTimeoutS));
            } catch (\PDOException) {
                throw new ConnectionFailed('Cannot set wait_timeout on the MySQL lock connection.');
            }

            return new MySqlMutex($connection);
        };
    }

    /**
     * @return \Closure(): RedisMutex
     */
    private static function redis(Repository $config): \Closure
    {
        // Without a prefix lock keys would collide with any other data in the database.
        $prefix = $config->string('scheduler.redis.prefix');
        if ($prefix === '') {
            throw new \InvalidArgumentException('scheduler.redis.prefix must not be empty.');
        }

        $ttlMs = $config->integer('scheduler.redis.ttl_ms');
        if ($ttlMs < 1 || $ttlMs > RedisMutex::MAX_TTL_MS) {
            throw new \InvalidArgumentException(sprintf(
                'scheduler.redis.ttl_ms (%d) must be between 1 and %d milliseconds.',
                $ttlMs,
                RedisMutex::MAX_TTL_MS,
            ));
        }

        $host = $config->string('scheduler.redis.host');
        $port = $config->integer('scheduler.redis.port');
        $username = $config->get('scheduler.redis.username');
        $password = $config->get('scheduler.redis.password');
        $password = is_string($password) ? $password : '';
        // An ACL user authenticates with its name; the default user with the password alone.
        $credentials = is_string($username) && $username !== '' ? [$username, $password] : $password;
        $database = $config->integer('scheduler.redis.database');

        return static function () use ($host, $port, $credentials, $database, $ttlMs, $prefix): RedisMutex {
            $redis = new \Redis();
            $redis->connect($host, $port, self::REDIS_CONNECT_TIMEOUT_SECONDS);
            // Without a read timeout a hung Redis would block the supervisor loop forever.
            $redis->setOption(\Redis::OPT_READ_TIMEOUT, self::REDIS_READ_TIMEOUT_SECONDS);

            // phpredis reports a rejected AUTH or SELECT as false; going on would lock in the wrong database or not at all.
            if ($credentials !== '' && $redis->auth($credentials) === false) {
                throw new \RedisException('Redis rejected the configured credentials.');
            }

            if ($database > 0 && $redis->select($database) === false) {
                throw new \RedisException(sprintf('Redis cannot select database %d.', $database));
            }

            return new RedisMutex($redis, $ttlMs, $prefix);
        };
    }
}
