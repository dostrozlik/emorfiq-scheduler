<?php

declare(strict_types=1);

use Emorfiq\Tests\EndToEnd\Fixtures\Jobs\FailingJob;
use Emorfiq\Tests\EndToEnd\Fixtures\Jobs\NoisyFailingJob;
use Emorfiq\Tests\EndToEnd\Fixtures\Jobs\RecordingJob;
use Emorfiq\Tests\EndToEnd\Fixtures\Jobs\SlowJob;

return [
    [
        'id' => 'fixture.recording',
        'cron' => '* * * * *',
        'job' => RecordingJob::class,
    ],
    [
        'id' => 'fixture.failing',
        'cron' => '* * * * *',
        'job' => FailingJob::class,
    ],
    [
        'id' => 'fixture.noisy',
        'cron' => '* * * * *',
        'job' => NoisyFailingJob::class,
    ],
    [
        'id' => 'fixture.slow',
        'cron' => '* * * * *',
        'job' => SlowJob::class,
    ],
    [
        'id' => 'fixture.unlocked',
        'cron' => '* * * * *',
        'job' => RecordingJob::class,
        'prevent_overlap' => false,
    ],
];
