<?php

declare(strict_types=1);

namespace Emorfiq\Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase;

abstract class LaravelTestCase extends TestCase
{
    private string|false $mysqlReadTimeout = false;

    public function createApplication(): Application
    {
        /** @var Application $app */
        $app = require __DIR__ . '/../bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        $this->mysqlReadTimeout = ini_get('mysqlnd.net_read_timeout');

        parent::setUp();
    }

    /**
     * scheduler:run-task sets the process-wide mysqlnd read timeout; a command run in-process must not leak it.
     */
    protected function tearDown(): void
    {
        parent::tearDown();

        if ($this->mysqlReadTimeout !== false) {
            ini_set('mysqlnd.net_read_timeout', $this->mysqlReadTimeout);
        }
    }
}
