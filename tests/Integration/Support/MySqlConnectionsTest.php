<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Integration\Support;

use Emorfiq\Tests\Support\MySqlConnections;
use PHPUnit\Framework\TestCase;

final class MySqlConnectionsTest extends TestCase
{
    public function testConnectsToTheTestDatabase(): void
    {
        $database = MySqlConnections::create()->query('SELECT DATABASE()');
        self::assertInstanceOf(\PDOStatement::class, $database);

        self::assertSame('scheduler_test', $database->fetchColumn());
    }

    public function testRefusesAnyOtherDatabase(): void
    {
        // Tests truncate the tables they use; a connection to another database must never exist.
        foreach (['scheduler', 'information_schema'] as $database) {
            try {
                MySqlConnections::arguments($database);
                self::fail(sprintf('Expected LogicException for %s.', $database));
            } catch (\LogicException $e) {
                self::assertSame(sprintf('Tests connect only to scheduler_test, not to %s.', $database), $e->getMessage());
            }
        }
    }
}
