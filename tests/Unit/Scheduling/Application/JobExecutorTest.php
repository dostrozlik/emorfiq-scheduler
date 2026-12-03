<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Unit\Scheduling\Application;

use Emorfiq\Scheduling\Application\JobExecutor;
use Emorfiq\Scheduling\Domain\CronExpression;
use Emorfiq\Scheduling\Domain\ScheduledSlot;
use Emorfiq\Scheduling\Domain\ScheduledTask;
use Emorfiq\Scheduling\Domain\TaskId;
use Emorfiq\Scheduling\Domain\TaskRegistry;
use Emorfiq\Scheduling\Domain\UnknownTask;
use Emorfiq\Tests\Support\Scheduling\Jobs\NoopJob;
use Emorfiq\Tests\Support\Scheduling\RecordingJobFactory;
use PHPUnit\Framework\TestCase;

final class JobExecutorTest extends TestCase
{
    public function testCreatesJobAndPassesContext(): void
    {
        $factory = new RecordingJobFactory();
        $slot = ScheduledSlot::fromString('2026-12-03T08:00Z');

        self::executor($factory)->execute(TaskId::fromString('report'), $slot);

        self::assertSame(NoopJob::class, $factory->requestedClass);
        self::assertNotNull($factory->received);
        self::assertSame('report', $factory->received->taskId->toString());
        self::assertSame($slot, $factory->received->slot);
    }

    public function testUnknownTaskThrows(): void
    {
        $this->expectException(UnknownTask::class);

        self::executor(new RecordingJobFactory())->execute(TaskId::fromString('missing'), ScheduledSlot::fromString('2026-12-03T08:00Z'));
    }

    public function testJobExceptionPropagates(): void
    {
        try {
            self::executor(new RecordingJobFactory(new \LogicException('boom')))
                ->execute(TaskId::fromString('report'), ScheduledSlot::fromString('2026-12-03T08:00Z'))
            ;
            self::fail('LogicException expected');
        } catch (\LogicException $e) {
            self::assertSame('boom', $e->getMessage());
        }
    }

    private static function executor(RecordingJobFactory $factory): JobExecutor
    {
        $registry = new TaskRegistry();
        $registry->add(new ScheduledTask(TaskId::fromString('report'), CronExpression::fromString('* * * * *'), NoopJob::class));

        return new JobExecutor($registry, $factory);
    }
}
