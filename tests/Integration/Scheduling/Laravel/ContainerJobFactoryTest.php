<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Integration\Scheduling\Laravel;

use Emorfiq\Scheduling\Application\JobFactory;
use Emorfiq\Tests\EndToEnd\Fixtures\Jobs\RecordingJob;
use Emorfiq\Tests\LaravelTestCase;

final class ContainerJobFactoryTest extends LaravelTestCase
{
    public function testCreatesJobFromContainer(): void
    {
        $job = $this->app->make(JobFactory::class)->create(RecordingJob::class);

        self::assertInstanceOf(RecordingJob::class, $job);
    }

    public function testRejectsClassThatIsNotAJob(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        // @phpstan-ignore argument.type
        $this->app->make(JobFactory::class)->create(\stdClass::class);
    }
}
