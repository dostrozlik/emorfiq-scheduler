<?php

declare(strict_types=1);

namespace Emorfiq\Tests\EndToEnd\Fixtures\Jobs;

use Emorfiq\Scheduling\Domain\Job;
use Emorfiq\Scheduling\Domain\JobContext;

/**
 * Runs far longer than any test waits for it; tests stop its supervisor with a signal.
 */
final class LongJob implements Job
{
    public const int SECONDS = 60;

    public function run(JobContext $context): void
    {
        sleep(self::SECONDS);
    }
}
