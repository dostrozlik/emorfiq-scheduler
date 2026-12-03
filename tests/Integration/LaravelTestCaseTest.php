<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Integration;

use Emorfiq\Tests\LaravelTestCase;
use PHPUnit\Framework\Attributes\Depends;

final class LaravelTestCaseTest extends LaravelTestCase
{
    private static string|false $readTimeoutBeforeTests = false;

    public static function setUpBeforeClass(): void
    {
        self::$readTimeoutBeforeTests = ini_get('mysqlnd.net_read_timeout');
    }

    public function testCommandMayChangeTheMySqlReadTimeout(): void
    {
        ini_set('mysqlnd.net_read_timeout', '3');

        self::assertSame('3', ini_get('mysqlnd.net_read_timeout'));
    }

    #[Depends('testCommandMayChangeTheMySqlReadTimeout')]
    public function testNextTestStartsWithTheOriginalMySqlReadTimeout(): void
    {
        self::assertSame(self::$readTimeoutBeforeTests, ini_get('mysqlnd.net_read_timeout'));
    }
}
