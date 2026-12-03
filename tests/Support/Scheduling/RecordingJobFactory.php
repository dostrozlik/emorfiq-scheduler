<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Support\Scheduling;

use Emorfiq\Scheduling\Application\JobFactory;
use Emorfiq\Scheduling\Domain\Job;
use Emorfiq\Scheduling\Domain\JobContext;

final class RecordingJobFactory implements JobFactory
{
    public ?JobContext $received = null;

    public ?string $requestedClass = null;

    public function __construct(
        private readonly ?\Throwable $failure = null
    ) {}

    public function create(string $class): Job
    {
        $this->requestedClass = $class;

        return new class($this, $this->failure) implements Job {
            public function __construct(
                private readonly RecordingJobFactory $factory,
                private readonly ?\Throwable $failure,
            ) {}

            public function run(JobContext $context): void
            {
                $this->factory->received = $context;

                if ($this->failure !== null) {
                    throw $this->failure;
                }
            }
        };
    }
}
