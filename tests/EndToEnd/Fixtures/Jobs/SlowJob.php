<?php

declare(strict_types=1);

namespace Emorfiq\Tests\EndToEnd\Fixtures\Jobs;

use Emorfiq\Scheduling\Domain\Job;
use Emorfiq\Scheduling\Domain\JobContext;

final class SlowJob implements Job
{
    public function run(JobContext $context): void
    {
        sleep(2);

        new RecordingJob()->run($context);
    }
}
