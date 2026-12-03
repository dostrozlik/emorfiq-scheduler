<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Application;

interface Worker
{
    public function isRunning(): bool;

    /**
     * Null while the worker is still running.
     */
    public function exitCode(): ?int;

    /**
     * Terminates the worker process; does nothing when it already ended.
     */
    public function stop(): void;

    /**
     * Raw tail of the worker's stderr; untrusted, for logging only.
     */
    public function errorOutput(): string;

    /**
     * Exception class the worker reported for its failure, or null. Implementations must return only a name they have
     * verified to be an existing \Throwable class: RunFailure checks nothing but the format.
     */
    public function failureClass(): ?string;
}
