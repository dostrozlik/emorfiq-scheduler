<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Support\Mutex;

use Emorfiq\Mutex\Domain\Lock;
use Emorfiq\Mutex\Domain\LockLost;
use Emorfiq\Mutex\Domain\LockName;

final readonly class InMemoryLock implements Lock
{
    public function __construct(
        private LockName $name,
        private string $token,
        private InMemoryLockStore $store,
    ) {}

    public function name(): LockName
    {
        return $this->name;
    }

    public function isHeld(): bool
    {
        return $this->store->isCurrent($this->name, $this->token);
    }

    public function refresh(): void
    {
        if (! $this->isHeld()) {
            throw LockLost::forName($this->name);
        }

        $this->store->recordRefresh($this->name);
    }

    public function release(): void
    {
        $this->store->drop($this->name, $this->token);
    }
}
