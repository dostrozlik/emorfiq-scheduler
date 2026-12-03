<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Support\Scheduling\Jobs;

use Emorfiq\Scheduling\Domain\Job;
use Emorfiq\Scheduling\Domain\JobContext;

final class NoopJob implements Job
{
    public function run(JobContext $context): void {}
}
