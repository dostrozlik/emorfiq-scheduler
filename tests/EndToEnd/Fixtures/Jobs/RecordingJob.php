<?php

declare(strict_types=1);

namespace Emorfiq\Tests\EndToEnd\Fixtures\Jobs;

use Emorfiq\Scheduling\Domain\Job;
use Emorfiq\Scheduling\Domain\JobContext;

final class RecordingJob implements Job
{
    public function run(JobContext $context): void
    {
        $file = getenv('SCHEDULER_TEST_RECORD_FILE');

        if ($file === false || $file === '') {
            throw new \LogicException('SCHEDULER_TEST_RECORD_FILE is not set.');
        }

        file_put_contents($file, sprintf("%s %s\n", $context->taskId->toString(), $context->slot->toString()), FILE_APPEND | LOCK_EX);
    }
}
