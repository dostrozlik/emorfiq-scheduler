<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Support\Scheduling;

use Emorfiq\Scheduling\Application\ShutdownSignal;

final class FakeShutdownSignal implements ShutdownSignal
{
    private bool $requested = false;

    public function request(): void
    {
        $this->requested = true;
    }

    public function requested(): bool
    {
        return $this->requested;
    }
}
