<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Unit\Scheduling\Application;

use Emorfiq\Scheduling\Application\SupervisorCommand;
use Emorfiq\Scheduling\Domain\ScheduledSlot;
use Emorfiq\Scheduling\Domain\TaskId;
use PHPUnit\Framework\TestCase;

final class SupervisorCommandTest extends TestCase
{
    public function testArgumentsAreTaskIdAndSlot(): void
    {
        self::assertSame(
            ['billing.send-invoices', '2026-12-03T08:00Z'],
            SupervisorCommand::arguments(TaskId::fromString('billing.send-invoices'), ScheduledSlot::fromString('2026-12-03T08:00Z')),
        );
    }
}
