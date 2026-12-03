<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Unit\Scheduling\Domain;

use Emorfiq\Scheduling\Domain\CronExpression;
use Emorfiq\Scheduling\Domain\InvalidScheduledTask;
use Emorfiq\Scheduling\Domain\Job;
use Emorfiq\Scheduling\Domain\ScheduledTask;
use Emorfiq\Scheduling\Domain\TaskId;
use Emorfiq\Tests\Support\Scheduling\Jobs\AbstractJob;
use Emorfiq\Tests\Support\Scheduling\Jobs\NoopJob;
use PHPUnit\Framework\TestCase;

final class ScheduledTaskTest extends TestCase
{
    public function testDefaultsToUtcAndOverlapPrevention(): void
    {
        $task = new ScheduledTask(TaskId::fromString('a'), CronExpression::fromString('* * * * *'), NoopJob::class);

        self::assertSame('UTC', $task->timezone->getName());
        self::assertTrue($task->preventOverlap);
        self::assertSame(NoopJob::class, $task->job);
    }

    public function testRejectsClassThatIsNotAJob(): void
    {
        $this->expectException(InvalidScheduledTask::class);

        new ScheduledTask(TaskId::fromString('a'), CronExpression::fromString('* * * * *'), \stdClass::class);
    }

    public function testRejectsUnknownClass(): void
    {
        $this->expectException(InvalidScheduledTask::class);

        new ScheduledTask(TaskId::fromString('a'), CronExpression::fromString('* * * * *'), 'NoSuchClass');
    }

    public function testRejectsJobInterfaceItself(): void
    {
        $this->expectException(InvalidScheduledTask::class);

        new ScheduledTask(TaskId::fromString('a'), CronExpression::fromString('* * * * *'), Job::class);
    }

    public function testRejectsAbstractJob(): void
    {
        $this->expectException(InvalidScheduledTask::class);

        new ScheduledTask(TaskId::fromString('a'), CronExpression::fromString('* * * * *'), AbstractJob::class);
    }

    public function testNormalisesLeadingBackslashInJobClass(): void
    {
        $task = new ScheduledTask(TaskId::fromString('a'), CronExpression::fromString('* * * * *'), '\\' . NoopJob::class);

        self::assertSame(NoopJob::class, $task->job);
    }

    public function testErrorMessageTruncatesAndEncodesJobName(): void
    {
        try {
            new ScheduledTask(TaskId::fromString('a'), CronExpression::fromString('* * * * *'), str_repeat('x', 80) . "\n");
            self::fail('Expected InvalidScheduledTask.');
        } catch (InvalidScheduledTask $e) {
            self::assertStringContainsString(str_repeat('x', 50) . '"...', $e->getMessage());
            self::assertStringNotContainsString("\n", $e->getMessage());
        }
    }
}
