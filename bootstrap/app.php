<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(commands: __DIR__ . '/../routes/console.php')
    ->withExceptions()
    ->create();
