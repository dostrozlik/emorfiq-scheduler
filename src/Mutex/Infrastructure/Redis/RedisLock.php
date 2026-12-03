<?php

declare(strict_types=1);

namespace Emorfiq\Mutex\Infrastructure\Redis;

use Emorfiq\Mutex\Domain\Lock;
use Emorfiq\Mutex\Domain\LockLost;
use Emorfiq\Mutex\Domain\LockName;
use Emorfiq\Mutex\Domain\MutexUnavailable;

final readonly class RedisLock implements Lock
{
    private const string RELEASE_SCRIPT = <<<'LUA'
        if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('del', KEYS[1]) end return 0
        LUA;

    private const string REFRESH_SCRIPT = <<<'LUA'
        if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('pexpire', KEYS[1], ARGV[2]) end return 0
        LUA;

    public function __construct(
        private \Redis $redis,
        private LockName $name,
        private string $key,
        private string $token,
        private int $ttlMs,
    ) {}

    public function name(): LockName
    {
        return $this->name;
    }

    public function isHeld(): bool
    {
        try {
            $this->redis->clearLastError();
            $value = $this->redis->get($this->key);
            $this->assertNoError();
        } catch (\RedisException $exception) {
            throw self::unavailable($exception);
        }

        return $value === $this->token;
    }

    public function refresh(): void
    {
        if ($this->runScript(self::REFRESH_SCRIPT, [$this->key, $this->token, (string) $this->ttlMs]) !== 1) {
            throw LockLost::forName($this->name);
        }
    }

    public function release(): void
    {
        $this->runScript(self::RELEASE_SCRIPT, [$this->key, $this->token]);
    }

    /**
     * @param list<string> $arguments keys first, then script arguments
     */
    private function runScript(string $script, array $arguments): mixed
    {
        try {
            $this->redis->clearLastError();
            $result = $this->redis->eval($script, $arguments, 1);
            $this->assertNoError();
        } catch (\RedisException $exception) {
            throw self::unavailable($exception);
        }

        return $result;
    }

    public static function unavailable(\RedisException $cause): MutexUnavailable
    {
        return new MutexUnavailable('Redis lock backend is unavailable.', 0, $cause);
    }

    private function assertNoError(): void
    {
        $error = $this->redis->getLastError();
        if ($error !== null) {
            throw new \RedisException($error);
        }
    }
}
