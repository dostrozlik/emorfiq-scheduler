<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Application;

use Emorfiq\Scheduling\Domain\ScheduledSlot;
use Emorfiq\Scheduling\Domain\TaskId;

/**
 * The command line every scheduler backend starts for a due task: `scheduler:run-task <taskId> <slot>`.
 */
final class SupervisorCommand
{
    public const string NAME = 'scheduler:run-task';

    private function __construct() {}

    /**
     * @return list<string>
     */
    public static function arguments(TaskId $id, ScheduledSlot $slot): array
    {
        return [$id->toString(), $slot->toString()];
    }
}
