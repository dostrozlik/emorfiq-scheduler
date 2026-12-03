<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

passthru(PHP_BINARY . ' artisan migrate:fresh --force', $exitCode);

if ($exitCode !== 0) {
    fwrite(STDERR, "migrate:fresh failed\n");
    exit(1);
}
