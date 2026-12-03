<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Infrastructure\Laravel;

use Emorfiq\Scheduling\Application\JobFactory;
use Emorfiq\Scheduling\Domain\Job;
use Illuminate\Contracts\Container\Container;

final readonly class ContainerJobFactory implements JobFactory
{
    public function __construct(
        private Container $container
    ) {}

    public function create(string $class): Job
    {
        $job = $this->container->make($class);

        if (! $job instanceof Job) {
            throw new \InvalidArgumentException(sprintf('%s does not implement %s.', $class, Job::class));
        }

        return $job;
    }
}
