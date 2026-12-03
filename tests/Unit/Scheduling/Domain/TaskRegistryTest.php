<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Unit\Scheduling\Domain;

use Emorfiq\Scheduling\Domain\CronExpression;
use Emorfiq\Scheduling\Domain\DuplicateTask;
use Emorfiq\Scheduling\Domain\ScheduledTask;
use Emorfiq\Scheduling\Domain\TaskId;
use Emorfiq\Scheduling\Domain\TaskRegistry;
use Emorfiq\Scheduling\Domain\UnknownTask;
use Emorfiq\Tests\Support\Scheduling\Jobs\NoopJob;
use PHPUnit\Framework\TestCase;

final class TaskRegistryTest extends TestCase
{
    public function testGetReturnsAddedTask(): void
    {
        $registry = new TaskRegistry();
        $task = self::task('a');
        $registry->add($task);

        self::assertSame($task, $registry->get(TaskId::fromString('a')));
    }

    public function testRejectsDuplicateId(): void
    {
        $registry = new TaskRegistry();
        $registry->add(self::task('a'));

        $this->expectException(DuplicateTask::class);

        $registry->add(self::task('a'));
    }

    public function testRejectsUnknownId(): void
    {
        $this->expectException(UnknownTask::class);

        (new TaskRegistry())->get(TaskId::fromString('missing'));
    }

    public function testAllPreservesInsertionOrder(): void
    {
        $registry = new TaskRegistry();
        $registry->add($b = self::task('b'));
        $registry->add($a = self::task('a'));
        $registry->add($c = self::task('c'));

        self::assertSame([$b, $a, $c], $registry->all());
    }

    public function testDeferredDefinitionIsBuiltOnlyForTheTaskThatIsAskedFor(): void
    {
        $registry = new TaskRegistry();
        $registry->defer(TaskId::fromString('a'), static fn(): ScheduledTask => self::task('a'));
        $registry->defer(TaskId::fromString('broken'), static fn(): ScheduledTask => throw new \InvalidArgumentException('broken definition'));

        $task = $registry->get(TaskId::fromString('a'));

        self::assertSame('a', $task->id->toString());
        self::assertSame($task, $registry->get(TaskId::fromString('a')), 'a definition is built once');
    }

    public function testAllBuildsEveryDeferredDefinition(): void
    {
        $registry = new TaskRegistry();
        $registry->defer(TaskId::fromString('a'), static fn(): ScheduledTask => self::task('a'));
        $registry->defer(TaskId::fromString('broken'), static fn(): ScheduledTask => throw new \InvalidArgumentException('broken definition'));

        try {
            $registry->all();
            self::fail('Expected InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('broken definition', $e->getMessage());
        }
    }

    public function testAllKeepsRegistrationOrderOfAddedAndDeferredTasks(): void
    {
        $registry = new TaskRegistry();
        $registry->add($b = self::task('b'));
        $registry->defer(TaskId::fromString('20'), static fn(): ScheduledTask => self::task('20'));
        $registry->add($a = self::task('a'));

        self::assertSame(['b', '20', 'a'], array_map(static fn(ScheduledTask $task): string => $task->id->toString(), $registry->all()));
        self::assertSame($b, $registry->all()[0]);
        self::assertSame($a, $registry->all()[2]);
    }

    public function testDeferredIdIsCheckedForDuplicatesAtOnce(): void
    {
        $registry = new TaskRegistry();
        $registry->add(self::task('a'));

        $this->expectException(DuplicateTask::class);

        $registry->defer(TaskId::fromString('a'), static fn(): ScheduledTask => self::task('a'));
    }

    public function testDeferredDefinitionMustBuildTheTaskItWasRegisteredFor(): void
    {
        $registry = new TaskRegistry();
        $registry->defer(TaskId::fromString('a'), static fn(): ScheduledTask => self::task('b'));

        $this->expectException(\LogicException::class);

        $registry->get(TaskId::fromString('a'));
    }

    private static function task(string $id): ScheduledTask
    {
        return new ScheduledTask(TaskId::fromString($id), CronExpression::fromString('* * * * *'), NoopJob::class);
    }
}
