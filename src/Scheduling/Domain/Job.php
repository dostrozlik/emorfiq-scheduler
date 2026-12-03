<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Domain;

interface Job
{
    public function run(JobContext $context): void;
}
