<?php

declare(strict_types=1);

use Emorfiq\Tests\EndToEnd\Fixtures\Jobs\RecordingJob;

return [
    [
        'id' => 'fixture.recording',
        'cron' => '* * * * *',
        'job' => RecordingJob::class,
    ],
    [
        'id' => 'fixture.recording',
        'cron' => '0 * * * *',
        'job' => RecordingJob::class,
    ],
];
