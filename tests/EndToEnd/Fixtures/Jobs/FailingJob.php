<?php

declare(strict_types=1);

namespace Emorfiq\Tests\EndToEnd\Fixtures\Jobs;

use Emorfiq\Scheduling\Domain\Job;
use Emorfiq\Scheduling\Domain\JobContext;

final class FailingJob implements Job
{
    public function run(JobContext $context): void
    {
        throw new \RuntimeException('boom');
    }
}
