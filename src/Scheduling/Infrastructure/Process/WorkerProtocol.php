<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Infrastructure\Process;

/**
 * How a worker process reports a failed job to its supervisor.
 */
final class WorkerProtocol
{
    /**
     * Prefix of the last stderr line of a failed worker; the exception class follows it.
     */
    public const string FAILURE_MARKER = 'scheduler:failed-job-exception=';
}
