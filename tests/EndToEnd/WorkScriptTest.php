<?php

declare(strict_types=1);

namespace Emorfiq\Tests\EndToEnd;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class WorkScriptTest extends TestCase
{
    private string $binDirectory;

    protected function setUp(): void
    {
        $this->binDirectory = sys_get_temp_dir() . '/work-script-' . bin2hex(random_bytes(4));
        mkdir($this->binDirectory);
        // Stands in for "php artisan schedule:work" so the script's own exit status can be observed.
        file_put_contents($this->binDirectory . '/php', "#!/bin/sh\nexit 3\n");
        chmod($this->binDirectory . '/php', 0o755);
    }

    protected function tearDown(): void
    {
        unlink($this->binDirectory . '/php');
        rmdir($this->binDirectory);
    }

    public function testExitsWithTheStatusOfScheduleWork(): void
    {
        $process = new Process(['sh', 'docker/scheduler/work.sh'], dirname(__DIR__, 2), [
            'PATH' => $this->binDirectory . ':' . getenv('PATH'),
        ]);
        $process->run();

        self::assertSame(3, $process->getExitCode(), $process->getErrorOutput());
    }
}
