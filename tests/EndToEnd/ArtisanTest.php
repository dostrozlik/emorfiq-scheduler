<?php

declare(strict_types=1);

namespace Emorfiq\Tests\EndToEnd;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class ArtisanTest extends TestCase
{
    public function testArtisanBootsLaravel13(): void
    {
        $process = new Process([PHP_BINARY, 'artisan', '--version']);
        $process->mustRun();

        self::assertStringContainsString('Laravel Framework 13.', $process->getOutput());
    }
}
