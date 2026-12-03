<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Support\Mutex;

use Emorfiq\Mutex\Domain\LockName;

final class InMemoryLockStore
{
    /**
     * @var array<string, string> lock name => token of the current acquisition
     */
    private array $tokens = [];

    /**
     * @var array<string, int>
     */
    private array $refreshes = [];

    public function take(LockName $name): ?string
    {
        if (isset($this->tokens[$name->toString()])) {
            return null;
        }

        return $this->tokens[$name->toString()] = bin2hex(random_bytes(8));
    }

    public function isCurrent(LockName $name, string $token): bool
    {
        return ($this->tokens[$name->toString()] ?? null) === $token;
    }

    public function drop(LockName $name, string $token): void
    {
        if ($this->isCurrent($name, $token)) {
            unset($this->tokens[$name->toString()]);
        }
    }

    public function expire(LockName $name): void
    {
        unset($this->tokens[$name->toString()]);
    }

    public function recordRefresh(LockName $name): void
    {
        $this->refreshes[$name->toString()] = $this->refreshCount($name) + 1;
    }

    public function refreshCount(LockName $name): int
    {
        return $this->refreshes[$name->toString()] ?? 0;
    }
}
