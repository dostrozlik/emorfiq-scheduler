<?php

declare(strict_types=1);

use Emorfiq\Tests\EndToEnd\Fixtures\Jobs\RecordingJob;

// Structurally valid, but two tasks can never be built: a cron that never matches and a job that is no class.
return [
    [
        'id' => 'fixture.recording',
        'cron' => '* * * * *',
        'job' => RecordingJob::class,
    ],
    [
        'id' => 'fixture.never',
        'cron' => '0 0 31 2 *',
        'job' => RecordingJob::class,
    ],
    [
        'id' => 'fixture.classless',
        'cron' => '* * * * *',
        'job' => 'Emorfiq\Tests\EndToEnd\Fixtures\Jobs\MissingJob',
    ],
];
