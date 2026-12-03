<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Integration\Support;

use Emorfiq\Tests\Support\RedisConnections;
use PHPUnit\Framework\TestCase;

final class RedisConnectionsTest extends TestCase
{
    public function testSelectsTheTestDatabase(): void
    {
        self::assertSame(RedisConnections::TEST_DATABASE, RedisConnections::create()->getDBNum());
    }

    public function testRefusesAConnectionWhoseDatabaseCannotBeSelected(): void
    {
        // Tests flush the selected database; a failed SELECT would leave them on database 0.
        try {
            RedisConnections::create(99);
            self::fail('Expected RuntimeException.');
        } catch (\RuntimeException $e) {
            self::assertSame('Cannot select Redis database 99.', $e->getMessage());
        }
    }
}
