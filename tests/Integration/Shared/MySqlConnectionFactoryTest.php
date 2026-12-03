<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Integration\Shared;

use Emorfiq\Shared\Infrastructure\MySql\ConnectionFailed;
use Emorfiq\Shared\Infrastructure\MySql\MySqlConnectionFactory;
use PHPUnit\Framework\TestCase;

final class MySqlConnectionFactoryTest extends TestCase
{
    private const string SYSTEM_CA_BUNDLE = '/etc/ssl/certs/ca-certificates.crt';

    public function testCreatesStrictUtf8Connection(): void
    {
        $pdo = $this->create(password: $this->env('DB_PASSWORD'));

        self::assertSame(\PDO::ERRMODE_EXCEPTION, $pdo->getAttribute(\PDO::ATTR_ERRMODE));
        self::assertFalse($pdo->getAttribute(\PDO::ATTR_EMULATE_PREPARES));
        $statement = $pdo->query('SELECT @@character_set_client');
        self::assertNotFalse($statement);
        self::assertSame('utf8mb4', $statement->fetchColumn());
    }

    public function testConnectFailureHidesPasswordInMessageAndTrace(): void
    {
        $secret = 'sup3r-s3cret-pw';
        ini_set('zend.exception_ignore_args', '0');

        try {
            MySqlConnectionFactory::create(
                $this->env('DB_HOST'),
                (int) $this->env('DB_PORT'),
                $this->env('DB_DATABASE'),
                $this->env('DB_USERNAME'),
                $secret,
            );
            self::fail('Expected connection failure.');
        } catch (ConnectionFailed $e) {
            self::assertStringContainsString($this->env('DB_HOST') . ':' . $this->env('DB_PORT') . '/' . $this->env('DB_DATABASE'), $e->getMessage());
            self::assertNull($e->getPrevious());
            self::assertStringNotContainsString($secret, $e->getMessage());
            self::assertStringNotContainsString($secret, $e->getTraceAsString());
            self::assertStringNotContainsString($secret, print_r($e->getTrace(), true));
        }
    }

    public function testCaTurnsOnTls(): void
    {
        // The test server's certificate is self-signed, so any CA file turns TLS on as long as verification is off.
        $pdo = $this->create(password: $this->env('DB_PASSWORD'), sslCa: self::SYSTEM_CA_BUNDLE, verifyServerCert: false);

        $cipher = $pdo->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
        self::assertInstanceOf(\PDOStatement::class, $cipher);
        $value = $cipher->fetchColumn(1);
        self::assertIsString($value);
        self::assertNotSame('', $value);
    }

    public function testServerCertificateIsVerifiedByDefault(): void
    {
        $this->expectException(ConnectionFailed::class);

        $this->create(password: $this->env('DB_PASSWORD'), sslCa: self::SYSTEM_CA_BUNDLE);
    }

    private function create(string $password, ?string $sslCa = null, bool $verifyServerCert = true): \PDO
    {
        return MySqlConnectionFactory::create(
            $this->env('DB_HOST'),
            (int) $this->env('DB_PORT'),
            $this->env('DB_DATABASE'),
            $this->env('DB_USERNAME'),
            $password,
            $sslCa,
            $verifyServerCert,
        );
    }

    private function env(string $key): string
    {
        $value = getenv($key);

        return $value === false ? '' : $value;
    }
}
