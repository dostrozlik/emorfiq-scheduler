<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Infrastructure;

use Emorfiq\Scheduling\Application\ShutdownSignal;

/**
 * Set from a signal handler; the supervisor reads it in its poll loop.
 */
final class ShutdownFlag implements ShutdownSignal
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
