<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Unit\Shared\Infrastructure\MySql;

use Emorfiq\Shared\Infrastructure\MySql\MySqlConnectionFactory;
use PHPUnit\Framework\TestCase;

final class MySqlConnectionFactoryTest extends TestCase
{
    public function testWithoutCaTheConnectionIsPlain(): void
    {
        foreach ([null, ''] as $sslCa) {
            $options = MySqlConnectionFactory::options($sslCa, true);

            self::assertSame(\PDO::ERRMODE_EXCEPTION, $options[\PDO::ATTR_ERRMODE]);
            self::assertFalse($options[\PDO::ATTR_EMULATE_PREPARES]);
            self::assertSame(5, $options[\PDO::ATTR_TIMEOUT]);
            self::assertArrayNotHasKey(\Pdo\Mysql::ATTR_SSL_CA, $options);
            self::assertArrayNotHasKey(\Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT, $options);
        }
    }

    public function testCaTurnsOnTlsAndVerifiesTheServerByDefault(): void
    {
        $options = MySqlConnectionFactory::options('/etc/mysql/ca.pem');

        self::assertSame('/etc/mysql/ca.pem', $options[\Pdo\Mysql::ATTR_SSL_CA]);
        self::assertTrue($options[\Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT]);
    }

    public function testServerVerificationCanBeTurnedOff(): void
    {
        self::assertFalse(MySqlConnectionFactory::options('/etc/mysql/ca.pem', false)[\Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT]);
    }
}
