<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Application;

use Emorfiq\Scheduling\Domain\Job;

interface JobFactory
{
    /**
     * @param class-string<Job> $class
     */
    public function create(string $class): Job;
}
