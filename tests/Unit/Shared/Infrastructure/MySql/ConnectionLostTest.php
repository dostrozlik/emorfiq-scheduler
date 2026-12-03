<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Unit\Shared\Infrastructure\MySql;

use Emorfiq\Shared\Infrastructure\MySql\ConnectionLost;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConnectionLostTest extends TestCase
{
    /**
     * @return iterable<string, array{?int, bool}>
     */
    public static function errors(): iterable
    {
        yield 'server has gone away' => [2006, true];
        yield 'lost connection during query' => [2013, true];
        yield 'disconnected for inactivity' => [4031, true];
        yield 'query interrupted' => [1317, false];
        yield 'duplicate entry' => [1062, false];
        yield 'no driver error' => [null, false];
    }

    #[DataProvider('errors')]
    public function testRecognisesOnlyALostConnection(?int $code, bool $lost): void
    {
        $exception = new \PDOException('failure');
        $exception->errorInfo = $code === null ? null : ['HY000', $code, 'failure'];

        self::assertSame($lost, ConnectionLost::is($exception));
    }
}
