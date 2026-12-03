<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Application;

/**
 * Tells the supervisor that its process was asked to stop (SIGTERM, SIGINT, SIGQUIT, SIGHUP).
 */
interface ShutdownSignal
{
    public function requested(): bool;
}
