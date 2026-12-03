<?php

declare(strict_types=1);

namespace App\Jobs\Scheduled;

use Emorfiq\Scheduling\Domain\Job;
use Emorfiq\Scheduling\Domain\JobContext;
use Psr\Log\LoggerInterface;

final readonly class WriteHeartbeat implements Job
{
    public function __construct(
        private LoggerInterface $logger
    ) {}

    public function run(JobContext $context): void
    {
        $this->logger->info(sprintf('heartbeat %s', $context->slot->toString()));
    }
}
