<?php

declare(strict_types=1);

namespace Emorfiq\Mutex\Infrastructure\Redis;

use Emorfiq\Mutex\Domain\Lock;
use Emorfiq\Mutex\Domain\LockName;
use Emorfiq\Mutex\Domain\Mutex;

final readonly class RedisMutex implements Mutex
{
    private const int MIN_BACKOFF_MS = 10;

    private const int MAX_BACKOFF_MS = 100;

    public const int MAX_TTL_MS = 86_400_000;

    public function __construct(
        private \Redis $redis,
        private int $ttlMs = 30_000,
        private string $keyPrefix = 'mutex:',
    ) {
        if ($ttlMs < 1 || $ttlMs > self::MAX_TTL_MS) {
            throw new \InvalidArgumentException('TTL must be between 1 millisecond and 1 day.');
        }
        // Lua scripts compare raw bytes, so a serializing client would store a token the scripts never match.
        if ($redis->getOption(\Redis::OPT_SERIALIZER) !== \Redis::SERIALIZER_NONE) {
            throw new \InvalidArgumentException('Redis client must not use a serializer.');
        }
    }

    public function tryAcquire(LockName $name): ?Lock
    {
        $key = $this->keyPrefix . $name->toString();
        $token = bin2hex(random_bytes(16));

        try {
            $this->redis->clearLastError();
            $stored = $this->redis->set($key, $token, [
                'nx',
                'px' => $this->ttlMs,
            ]);
            // phpredis returns false both for "key exists" and for some failures; only the last error tells them apart.
            $error = $this->redis->getLastError();
            if ($stored === false && $error !== null) {
                throw new \RedisException($error);
            }
        } catch (\RedisException $exception) {
            throw RedisLock::unavailable($exception);
        }

        return $stored === false ? null : new RedisLock($this->redis, $name, $key, $token, $this->ttlMs);
    }

    public function acquire(LockName $name, int $timeoutMs): ?Lock
    {
        if ($timeoutMs < 0) {
            throw new \InvalidArgumentException('Timeout must not be negative.');
        }

        $deadline = hrtime(true) + $timeoutMs * 1_000_000;
        $backoffMs = self::MIN_BACKOFF_MS;

        while (true) {
            $lock = $this->tryAcquire($name);
            if ($lock !== null) {
                return $lock;
            }

            $remainingMs = (int) ceil(($deadline - hrtime(true)) / 1_000_000);
            if ($remainingMs <= 0) {
                return null;
            }

            usleep(min($backoffMs, $remainingMs) * 1_000);
            $backoffMs = min($backoffMs * 2, self::MAX_BACKOFF_MS);
        }
    }
}
