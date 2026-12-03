<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Integration\Scheduling\Laravel;

use Emorfiq\Scheduling\Application\ScheduleRun;
use Emorfiq\Scheduling\Domain\CronExpression;
use Emorfiq\Scheduling\Domain\DuplicateTask;
use Emorfiq\Scheduling\Domain\ScheduledTask;
use Emorfiq\Scheduling\Domain\Scheduler;
use Emorfiq\Scheduling\Domain\TaskId;
use Emorfiq\Scheduling\Domain\TaskRegistry;
use Emorfiq\Scheduling\Infrastructure\Laravel\LaravelScheduler;
use Emorfiq\Tests\EndToEnd\Fixtures\Jobs\RecordingJob;
use Emorfiq\Tests\LaravelTestCase;
use Emorfiq\Tests\Support\Scheduling\FakeClock;
use Illuminate\Console\Application;
use Illuminate\Console\Scheduling\Schedule;

final class LaravelSchedulerTest extends LaravelTestCase
{
    public function testRegistersEveryTaskAsDetachedSupervisorWithSameSlot(): void
    {
        $scheduler = new LaravelScheduler(new TaskRegistry());
        $scheduler->schedule($this->task('report.daily', '0 3 * * *', 'Europe/Prague'));
        $scheduler->schedule($this->task('report.hourly', '15 * * * *'));
        $schedule = new Schedule();

        $scheduler->registerWith($schedule, ScheduleRun::start($this->clockAt('2026-12-03 08:00:10')));

        $events = $schedule->events();
        self::assertCount(2, $events);

        // A foreground event whose own shell detaches the supervisor: runInBackground() would add a schedule:finish process.
        self::assertSame(
            sprintf("(%s 'report.daily' '2026-12-03T08:00Z' &)", Application::formatCommandString('scheduler:run-task')),
            $events[0]->command,
        );
        self::assertStringEndsWith(
            sprintf(" 'report.daily' '2026-12-03T08:00Z' &) >> '%s' 2>&1", storage_path('logs/scheduler.log')),
            $events[0]->buildCommand(),
        );
        self::assertSame('0 3 * * *', $events[0]->expression);
        self::assertEquals(new \DateTimeZone('Europe/Prague'), $events[0]->timezone);
        self::assertFalse($events[0]->runInBackground);
        self::assertSame('report.daily', $events[0]->description);
        self::assertSame(storage_path('logs/scheduler.log'), $events[0]->output);
        self::assertTrue($events[0]->shouldAppendOutput);

        self::assertStringContainsString('report.hourly', (string) $events[1]->command);
        self::assertStringContainsString('2026-12-03T08:00Z', (string) $events[1]->command);
        self::assertSame('15 * * * *', $events[1]->expression);
        self::assertEquals(new \DateTimeZone('UTC'), $events[1]->timezone);
        self::assertFalse($events[1]->runInBackground);
        self::assertSame('report.hourly', $events[1]->description);
    }

    public function testTaskScheduledAfterAttachmentIsRegisteredOnTheAttachedSchedule(): void
    {
        $scheduler = new LaravelScheduler(new TaskRegistry());
        $scheduler->schedule($this->task('report.daily', '0 3 * * *'));
        $scheduler->schedule($this->task('report.hourly', '15 * * * *'));
        $schedule = new Schedule();
        $scheduler->registerWith($schedule, ScheduleRun::start($this->clockAt('2026-12-03 08:00:10')));

        $scheduler->schedule($this->task('report.late', '30 7 * * 1', 'Asia/Tokyo'));

        self::assertCount(3, $scheduler->tasks());
        $events = $schedule->events();
        self::assertCount(3, $events);
        self::assertStringEndsWith(" scheduler:run-task 'report.late' '2026-12-03T08:00Z' &)", (string) $events[2]->command);
        self::assertSame('30 7 * * 1', $events[2]->expression);
        self::assertEquals(new \DateTimeZone('Asia/Tokyo'), $events[2]->timezone);
        self::assertFalse($events[2]->runInBackground);
        self::assertSame('report.late', $events[2]->description);
    }

    public function testTaskIsNeverRegisteredTwiceOnTheSameSchedule(): void
    {
        $scheduler = new LaravelScheduler(new TaskRegistry());
        $scheduler->schedule($this->task('report.daily', '0 3 * * *'));
        $schedule = new Schedule();
        $run = ScheduleRun::start($this->clockAt('2026-12-03 08:00:10'));

        $scheduler->registerWith($schedule, $run);
        $scheduler->schedule($this->task('report.late', '15 * * * *'));
        $scheduler->registerWith($schedule, $run);

        $names = array_map(static fn($event): ?string => $event->description, $schedule->events());
        self::assertSame(['report.daily', 'report.late'], $names);
    }

    public function testScheduleIsBoundToTheFirstRunItWasAttachedWith(): void
    {
        $scheduler = new LaravelScheduler(new TaskRegistry());
        $scheduler->schedule($this->task('report.daily', '* * * * *'));
        $schedule = new Schedule();
        $scheduler->registerWith($schedule, ScheduleRun::start($this->clockAt('2026-12-03 08:00:10')));

        try {
            $scheduler->registerWith($schedule, ScheduleRun::start($this->clockAt('2026-12-03 08:01:10')));
            self::fail('Expected LogicException.');
        } catch (\LogicException) {
        }

        self::assertCount(1, $schedule->events());
        self::assertStringContainsString('2026-12-03T08:00Z', (string) $schedule->events()[0]->command);
    }

    public function testAnotherScheduleMayUseAnotherRun(): void
    {
        $scheduler = new LaravelScheduler(new TaskRegistry());
        $scheduler->schedule($this->task('report.daily', '* * * * *'));
        $scheduler->registerWith(new Schedule(), ScheduleRun::start($this->clockAt('2026-12-03 08:00:10')));
        $next = new Schedule();

        $scheduler->registerWith($next, ScheduleRun::start($this->clockAt('2026-12-03 08:01:10')));

        self::assertCount(1, $next->events());
        self::assertStringContainsString('2026-12-03T08:01Z', (string) $next->events()[0]->command);
    }

    public function testDuplicateTaskScheduledAfterAttachmentAddsNoEvent(): void
    {
        $scheduler = new LaravelScheduler(new TaskRegistry());
        $scheduler->schedule($this->task('report.daily', '0 3 * * *'));
        $schedule = new Schedule();
        $scheduler->registerWith($schedule, ScheduleRun::start($this->clockAt('2026-12-03 08:00:10')));

        try {
            $scheduler->schedule($this->task('report.daily', '15 * * * *'));
            self::fail('Expected DuplicateTask.');
        } catch (DuplicateTask) {
        }

        self::assertCount(1, $schedule->events());
    }

    public function testEventIsSkippedOnceTheClockLeavesTheRegisteredSlot(): void
    {
        $clock = $this->clockAt('2026-12-03 08:00:59');
        $scheduler = new LaravelScheduler(new TaskRegistry());
        $scheduler->schedule($this->task('report.daily', '* * * * *'));
        $schedule = new Schedule();
        $scheduler->registerWith($schedule, ScheduleRun::start($clock));
        $event = $schedule->events()[0];

        self::assertTrue($event->filtersPass($this->app));

        $clock->sleep(1000);

        self::assertFalse($event->filtersPass($this->app));
    }

    public function testScheduleAddsToRegistryAndTasksListsThem(): void
    {
        $registry = new TaskRegistry();
        $scheduler = new LaravelScheduler($registry);
        $task = $this->task('report.daily', '0 3 * * *');

        $scheduler->schedule($task);

        self::assertSame([$task], $scheduler->tasks());
        self::assertSame($task, $registry->get($task->id));
    }

    public function testContainerSharesOneRegistryBetweenSchedulerAndLaravelSchedule(): void
    {
        $task = $this->task('wiring.extra', '* * * * *');

        $this->app->make(Scheduler::class)->schedule($task);

        $registry = $this->app->make(TaskRegistry::class);
        self::assertSame($task, $registry->get($task->id));

        $ids = array_map(static fn(ScheduledTask $registered): string => $registered->id->toString(), $registry->all());
        $names = array_map(static fn($event): ?string => $event->description, $this->app->make(Schedule::class)->events());
        self::assertSame($ids, $names);
        self::assertContains('wiring.extra', $names);
    }

    public function testTaskScheduledAfterLaravelScheduleWasResolvedBecomesAnEvent(): void
    {
        $schedule = $this->app->make(Schedule::class);
        $before = count($schedule->events());

        $this->app->make(Scheduler::class)->schedule($this->task('wiring.late', '* * * * *'));

        $events = $schedule->events();
        self::assertCount($before + 1, $events);
        self::assertSame('wiring.late', $events[$before]->description);
        $ids = array_map(static fn(ScheduledTask $registered): string => $registered->id->toString(), $this->app->make(TaskRegistry::class)->all());
        $names = array_map(static fn($event): ?string => $event->description, $events);
        self::assertSame($ids, $names);
    }

    private function clockAt(string $time): FakeClock
    {
        return new FakeClock(new \DateTimeImmutable($time, new \DateTimeZone('UTC')));
    }

    private function task(string $id, string $cron, string $timezone = 'UTC'): ScheduledTask
    {
        return new ScheduledTask(TaskId::fromString($id), CronExpression::fromString($cron), RecordingJob::class, new \DateTimeZone($timezone));
    }
}
