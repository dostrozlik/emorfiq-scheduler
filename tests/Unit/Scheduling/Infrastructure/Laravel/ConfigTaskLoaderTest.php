<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Unit\Scheduling\Infrastructure\Laravel;

use Emorfiq\Scheduling\Domain\ScheduledTask;
use Emorfiq\Scheduling\Infrastructure\Laravel\ConfigTaskLoader;
use Emorfiq\Tests\Support\Scheduling\Jobs\NoopJob;
use PHPUnit\Framework\TestCase;

final class ConfigTaskLoaderTest extends TestCase
{
    public function testMapsFullDefinition(): void
    {
        $tasks = $this->load([
            [
                'id' => 'report.daily',
                'cron' => '0 8 * * *',
                'job' => NoopJob::class,
                'timezone' => 'Europe/Prague',
                'prevent_overlap' => false,
            ],
        ]);

        self::assertCount(1, $tasks);
        self::assertSame('report.daily', $tasks[0]->id->toString());
        self::assertSame('0 8 * * *', $tasks[0]->cron->toString());
        self::assertSame(NoopJob::class, $tasks[0]->job);
        self::assertSame('Europe/Prague', $tasks[0]->timezone->getName());
        self::assertFalse($tasks[0]->preventOverlap);
    }

    public function testAppliesDefaults(): void
    {
        $tasks = $this->load([
            [
                'id' => 'report.daily',
                'cron' => '* * * * *',
                'job' => NoopJob::class,
            ],
        ]);

        self::assertSame('UTC', $tasks[0]->timezone->getName());
        self::assertTrue($tasks[0]->preventOverlap);
    }

    public function testEmptyListYieldsNoTasks(): void
    {
        self::assertSame([], $this->load([]));
    }

    public function testInvalidCronNamesIndexAndKey(): void
    {
        self::assertStringContainsString('tasks[1].cron', $this->failureMessage([
            [
                'id' => 'a',
                'cron' => '* * * * *',
                'job' => NoopJob::class,
            ],
            [
                'id' => 'b',
                'cron' => 'not a cron',
                'job' => NoopJob::class,
            ],
        ]));
    }

    public function testNonJobClassNamesIndexAndKey(): void
    {
        self::assertStringContainsString('tasks[0].job', $this->failureMessage([
            [
                'id' => 'a',
                'cron' => '* * * * *',
                'job' => \stdClass::class,
            ],
        ]));
    }

    public function testUnknownTimezoneNamesIndexAndKey(): void
    {
        self::assertStringContainsString('tasks[0].timezone', $this->failureMessage([
            [
                'id' => 'a',
                'cron' => '* * * * *',
                'job' => NoopJob::class,
                'timezone' => 'Mars/Base',
            ],
        ]));
    }

    public function testInvalidIdNamesIndexAndKey(): void
    {
        self::assertStringContainsString('tasks[0].id', $this->failureMessage([
            [
                'id' => 'Bad Id',
                'cron' => '* * * * *',
                'job' => NoopJob::class,
            ],
        ]));
    }

    public function testMissingKeyNamesIndexAndKey(): void
    {
        self::assertStringContainsString('tasks[0].cron', $this->failureMessage([
            [
                'id' => 'a',
                'job' => NoopJob::class,
            ],
        ]));
    }

    public function testNonBooleanPreventOverlapNamesIndexAndKey(): void
    {
        self::assertStringContainsString('tasks[0].prevent_overlap', $this->failureMessage([
            [
                'id' => 'a',
                'cron' => '* * * * *',
                'job' => NoopJob::class,
                'prevent_overlap' => 'yes',
            ],
        ]));
    }

    public function testExplicitNullPreventOverlapIsRejected(): void
    {
        self::assertStringContainsString('tasks[0].prevent_overlap must be a boolean', $this->failureMessage([
            [
                'id' => 'a',
                'cron' => '* * * * *',
                'job' => NoopJob::class,
                'prevent_overlap' => null,
            ],
        ]));
    }

    public function testNonListInputIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ConfigTaskLoader()->load([
            'first' => [
                'id' => 'a',
                'cron' => '* * * * *',
                'job' => NoopJob::class,
            ],
        ]);
    }

    public function testNonArrayDefinitionIsRejected(): void
    {
        self::assertStringContainsString('tasks[0]', $this->failureMessage(['nope']));
    }

    public function testNonArrayInputIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ConfigTaskLoader()->load('nope');
    }

    public function testUnknownKeyIsRejected(): void
    {
        self::assertStringContainsString('tasks[0].cronn is not supported', $this->failureMessage([
            [
                'id' => 'a',
                'cron' => '* * * * *',
                'job' => NoopJob::class,
                'cronn' => '* * * * *',
            ],
        ]));
    }

    public function testMissingRequiredKeyIsReportedAsRequired(): void
    {
        self::assertStringContainsString('tasks[0].cron is required', $this->failureMessage([
            [
                'id' => 'a',
                'job' => NoopJob::class,
            ],
        ]));
    }

    public function testDuplicateIdNamesIndexAndKey(): void
    {
        self::assertStringContainsString('tasks[1].id', $this->failureMessage([
            [
                'id' => 'a',
                'cron' => '* * * * *',
                'job' => NoopJob::class,
            ],
            [
                'id' => 'a',
                'cron' => '* * * * *',
                'job' => NoopJob::class,
            ],
        ]));
    }

    public function testCronAndJobAreCheckedOnlyWhenTheTaskIsBuilt(): void
    {
        $definitions = new ConfigTaskLoader()->load([
            [
                'id' => 'a',
                'cron' => '* * * * *',
                'job' => NoopJob::class,
            ],
            [
                'id' => 'never',
                'cron' => '0 0 31 2 *',
                'job' => 'Missing\\Job',
            ],
        ]);

        self::assertSame(['a', 'never'], array_map(static fn(array $definition): string => $definition[0]->toString(), $definitions));
        self::assertSame('a', $definitions[0][1]()->id->toString());

        try {
            $definitions[1][1]();
            self::fail('Expected InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringStartsWith('tasks[1].cron is invalid', $e->getMessage());
        }
    }

    /**
     * Loads and builds every task, as TaskRegistry::all() does.
     *
     * @return list<ScheduledTask>
     */
    private function load(mixed $definitions): array
    {
        return array_map(static fn(array $definition): ScheduledTask => $definition[1](), new ConfigTaskLoader()->load($definitions));
    }

    private function failureMessage(mixed $definitions): string
    {
        try {
            $this->load($definitions);
        } catch (\InvalidArgumentException $e) {
            return $e->getMessage();
        }

        self::fail('Expected InvalidArgumentException.');
    }
}
