<?php

declare(strict_types=1);

namespace App\Jobs\Scheduled;

use Emorfiq\Scheduling\Application\Clock;
use Emorfiq\Scheduling\Domain\Job;
use Emorfiq\Scheduling\Domain\JobContext;
use Psr\Log\LoggerInterface;

final readonly class GenerateSlowReport implements Job
{
    private const int DURATION_MS = 150_000;

    public function __construct(
        private LoggerInterface $logger,
        private Clock $clock,
    ) {}

    public function run(JobContext $context): void
    {
        $this->clock->sleep(self::DURATION_MS);

        $this->logger->info(sprintf('slow report generated for %s', $context->slot->toString()));
    }
}
