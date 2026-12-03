<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Integration\Scheduling;

use Emorfiq\Scheduling\Domain\ScheduledSlot;
use Emorfiq\Scheduling\Domain\TaskId;
use Emorfiq\Scheduling\Infrastructure\Process\ProcessWorkerLauncher;
use PHPUnit\Framework\TestCase;

final class ProcessWorkerLauncherTest extends TestCase
{
    public function testAppendsTaskIdAndSlotToCommandPrefix(): void
    {
        $launcher = new ProcessWorkerLauncher([PHP_BINARY, '-r', 'fwrite(STDERR, implode(" ", array_slice($argv, 1))); exit(3);', 'first']);

        $worker = $launcher->start(TaskId::fromString('report'), ScheduledSlot::fromString('2026-12-03T08:00Z'));
        $deadline = microtime(true) + 10;
        while ($worker->isRunning() && microtime(true) < $deadline) {
            usleep(10_000);
        }

        self::assertSame(3, $worker->exitCode());
        self::assertSame('first report 2026-12-03T08:00Z', $worker->errorOutput());
    }

    public function testRejectsEmptyCommandPrefix(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ProcessWorkerLauncher([]);
    }
}
