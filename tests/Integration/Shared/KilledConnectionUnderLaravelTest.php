<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Integration\Shared;

use Emorfiq\Mutex\Domain\LockName;
use Emorfiq\Mutex\Infrastructure\MySql\MySqlMutex;
use Emorfiq\Scheduling\Domain\RunOutcome;
use Emorfiq\Scheduling\Domain\ScheduledSlot;
use Emorfiq\Scheduling\Domain\TaskId;
use Emorfiq\Scheduling\Infrastructure\MySql\MySqlRunLedger;
use Emorfiq\Tests\LaravelTestCase;
use Emorfiq\Tests\Support\MySqlConnections;

/**
 * The supervisor runs under Laravel, whose error handler turns every PHP notice or warning into an ErrorException. A
 * warning raised by the driver before its PDOException would hide the lost connection from ConnectionLost.
 */
final class KilledConnectionUnderLaravelTest extends LaravelTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        MySqlConnections::create()->exec('TRUNCATE TABLE scheduled_task_runs');
    }

    public function testWarningsBecomeExceptionsHere(): void
    {
        $this->expectException(\ErrorException::class);

        trigger_error('probe', E_USER_WARNING);
    }

    public function testLedgerFinishReconnectsAfterTheConnectionWasKilled(): void
    {
        $first = MySqlConnections::create();
        $connections = [$first];
        $ledger = new MySqlRunLedger(static function () use (&$connections): \PDO {
            return array_shift($connections) ?? MySqlConnections::create();
        });
        $run = $ledger->claim(TaskId::fromString('report'), ScheduledSlot::fromString('2026-12-03T08:00Z'), 'host-a', new \DateTimeImmutable());
        self::assertNotNull($run);

        $this->killConnection($first);
        $ledger->finish($run, RunOutcome::Succeeded, new \DateTimeImmutable(), null);

        $outcome = MySqlConnections::create()->query('SELECT outcome FROM scheduled_task_runs WHERE id = ' . $run->value);
        self::assertInstanceOf(\PDOStatement::class, $outcome);
        self::assertSame('succeeded', $outcome->fetchColumn());
    }

    public function testMySqlLockOnAKilledConnectionIsNoLongerHeld(): void
    {
        $connection = MySqlConnections::create();
        $lock = new MySqlMutex($connection)->tryAcquire(LockName::fromString('killed.' . bin2hex(random_bytes(8))));
        self::assertNotNull($lock);

        $this->killConnection($connection);

        self::assertFalse($lock->isHeld());
    }

    private function killConnection(\PDO $connection): void
    {
        $id = $connection->query('SELECT CONNECTION_ID()');
        self::assertInstanceOf(\PDOStatement::class, $id);
        $threadId = (int) $id->fetchColumn();
        $admin = MySqlConnections::create();
        $admin->exec('KILL ' . $threadId);

        for ($attempt = 0; $attempt < 40; ++$attempt) {
            $probe = $admin->query('SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID = ' . $threadId);
            self::assertInstanceOf(\PDOStatement::class, $probe);
            if ((int) $probe->fetchColumn() === 0) {
                return;
            }
            usleep(50_000);
        }

        self::fail('The killed connection is still listed.');
    }
}
