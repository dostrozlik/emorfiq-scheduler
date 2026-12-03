<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SchedulerConfigTest extends TestCase
{
    private const string VERIFY = 'SCHEDULER_MYSQL_SSL_VERIFY';

    protected function tearDown(): void
    {
        unset($_SERVER[self::VERIFY], $_ENV[self::VERIFY]);
        putenv(self::VERIFY);
    }

    /**
     * @return iterable<string, array{?string, ?bool}>
     */
    public static function verifyValues(): iterable
    {
        yield 'unset' => [null, true];
        yield 'empty' => ['', true];
        yield 'blank' => [' ', true];
        yield 'tab' => ["\t", true];
        yield 'true' => ['true', true];
        yield 'one' => ['1', true];
        yield 'false' => ['false', false];
        yield 'zero' => ['0', false];
        yield 'off' => ['off', false];
        yield 'not a boolean' => ['maybe', null];
    }

    #[DataProvider('verifyValues')]
    public function testServerCertificateVerificationIsParsedStrictly(?string $value, ?bool $expected): void
    {
        if ($value !== null) {
            $_SERVER[self::VERIFY] = $_ENV[self::VERIFY] = $value;
            putenv(self::VERIFY . '=' . $value);
        }

        self::assertSame($expected, $this->config()['mysql']['ssl_verify_server_cert']);
    }

    /**
     * @return array{mysql: array{ssl_verify_server_cert: mixed}}
     */
    private function config(): array
    {
        /** @var array{mysql: array{ssl_verify_server_cert: mixed}} */
        return require dirname(__DIR__, 2) . '/config/scheduler.php';
    }
}
