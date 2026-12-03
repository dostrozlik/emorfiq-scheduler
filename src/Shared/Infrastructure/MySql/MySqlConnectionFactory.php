<?php

declare(strict_types=1);

namespace Emorfiq\Shared\Infrastructure\MySql;

final class MySqlConnectionFactory
{
    private const int CONNECT_TIMEOUT_SECONDS = 5;

    /**
     * A CA file turns TLS on; without one the connection is not encrypted.
     */
    public static function create(
        string $host,
        int $port,
        string $database,
        string $username,
        #[\SensitiveParameter]
        string $password,
        ?string $sslCa = null,
        bool $verifyServerCert = true,
    ): \PDO {
        try {
            return new \PDO(
                sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $database),
                $username,
                $password,
                self::options($sslCa, $verifyServerCert),
            );
        } catch (\PDOException) {
            // Not chained: the original exception's trace holds the password as a constructor argument.
            throw new ConnectionFailed(sprintf('Cannot connect to MySQL at %s:%d/%s.', $host, $port, $database));
        }
    }

    /**
     * @return array<int, mixed>
     */
    public static function options(?string $sslCa = null, bool $verifyServerCert = true): array
    {
        $options = [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_EMULATE_PREPARES => false,
            \PDO::ATTR_TIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
        ];

        if ($sslCa !== null && $sslCa !== '') {
            $options[\Pdo\Mysql::ATTR_SSL_CA] = $sslCa;
            $options[\Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT] = $verifyServerCert;
        }

        return $options;
    }
}
