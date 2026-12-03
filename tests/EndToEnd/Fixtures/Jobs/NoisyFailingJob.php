<?php

declare(strict_types=1);

namespace Emorfiq\Tests\EndToEnd\Fixtures\Jobs;

use Emorfiq\Scheduling\Domain\Job;
use Emorfiq\Scheduling\Domain\JobContext;

final class NoisyFailingJob implements Job
{
    public function run(JobContext $context): void
    {
        $chunk = str_repeat('x', 1023) . "\n";

        for ($i = 0; $i < 1500; ++$i) {
            fwrite(STDOUT, $chunk);
            fwrite(STDERR, $chunk);
        }

        throw new \RuntimeException('boom');
    }
}
