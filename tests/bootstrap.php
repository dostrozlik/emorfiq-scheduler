<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables;

require __DIR__ . '/../vendor/autoload.php';

// PHPUnit applies phpunit.xml <env force> to $_ENV and putenv() only, while Laravel reads $_SERVER first.
foreach ($_ENV as $key => $value) {
    $_SERVER[$key] = $value;
}

// migrate:fresh drops every table, so it runs only where the connection resolves to the test database.
/** @var Application $app */
$app = require __DIR__ . '/../bootstrap/app.php';
$app->bootstrapWith([LoadEnvironmentVariables::class, LoadConfiguration::class]);
$config = $app->make('config');
$connection = $config->array('database.connections.' . $config->string('database.default'));
$database = $connection['database'] ?? null;
$url = $connection['url'] ?? null;
$app->flush();

if ($database !== 'scheduler_test' || ($url !== null && $url !== '')) {
    fwrite(STDERR, sprintf(
        "Refusing to run migrate:fresh on database \"%s\"%s; the tests run only against scheduler_test.\n",
        is_string($database) ? $database : get_debug_type($database),
        $url !== null && $url !== '' ? ' (a database URL is configured)' : '',
    ));
    exit(1);
}

passthru(PHP_BINARY . ' artisan migrate:fresh --force', $exitCode);

if ($exitCode !== 0) {
    fwrite(STDERR, "migrate:fresh failed\n");
    exit(1);
}
