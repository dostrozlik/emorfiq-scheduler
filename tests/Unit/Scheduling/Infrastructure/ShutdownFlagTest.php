<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Unit\Scheduling\Infrastructure;

use Emorfiq\Scheduling\Infrastructure\ShutdownFlag;
use PHPUnit\Framework\TestCase;

final class ShutdownFlagTest extends TestCase
{
    public function testIsNotRequestedUntilRequested(): void
    {
        $flag = new ShutdownFlag();
        self::assertFalse($flag->requested());

        $flag->request();
        $flag->request();

        self::assertTrue($flag->requested());
    }
}
