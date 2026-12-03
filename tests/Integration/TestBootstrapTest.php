<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class TestBootstrapTest extends TestCase
{
    public function testRefusesToWipeAnyDatabaseButTheTestDatabase(): void
    {
        // The scheduler user has no rights on this schema, so even a missing guard cannot wipe anything.
        $process = new Process([PHP_BINARY, 'tests/bootstrap.php'], dirname(__DIR__, 2), [
            'DB_DATABASE' => 'scheduler_guard_probe',
        ]);
        $process->run();

        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString('Refusing to run migrate:fresh on database "scheduler_guard_probe"', $process->getErrorOutput());
        self::assertStringNotContainsString('Dropping all tables', $process->getOutput());
    }
}
