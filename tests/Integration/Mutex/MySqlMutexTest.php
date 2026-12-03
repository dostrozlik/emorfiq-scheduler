<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Integration\Mutex;

use Emorfiq\Mutex\Domain\LockLost;
use Emorfiq\Mutex\Domain\LockName;
use Emorfiq\Mutex\Domain\Mutex;
use Emorfiq\Mutex\Domain\MutexUnavailable;
use Emorfiq\Mutex\Infrastructure\MySql\MySqlMutex;
use Emorfiq\Tests\Contract\Mutex\MutexContractTestCase;
use Emorfiq\Tests\Support\Mutex\InterruptingPdo;
use Emorfiq\Tests\Support\MySqlConnections;
use Symfony\Component\Process\Process;

final class MySqlMutexTest extends MutexContractTestCase
{
    protected function createMutex(): Mutex
    {
        return new MySqlMutex(MySqlConnections::create());
    }

    public function testLockIsFreedWhenHoldingProcessExits(): void
    {
        $name = 'exit.' . bin2hex(random_bytes(8));
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            $mutex = new Emorfiq\Mutex\Infrastructure\MySql\MySqlMutex(Emorfiq\Tests\Support\MySqlConnections::create());
            exit($mutex->tryAcquire(Emorfiq\Mutex\Domain\LockName::fromString($argv[1])) === null ? 1 : 0);
            PHP;
        $child = new Process([PHP_BINARY, '-r', $script, $name], dirname(__DIR__, 3));

        $child->run();

        $firstErrorLine = explode("\n", $child->getErrorOutput())[0];
        self::assertSame(0, $child->getExitCode(), 'Child failed: ' . substr($firstErrorLine, 0, 200));
        $lock = $this->createMutex()->tryAcquire(LockName::fromString($name));
        self::assertNotNull($lock);
        $lock->release();
    }

    public function testServerFreesLockOfHolderIdleLongerThanWaitTimeout(): void
    {
        $name = LockName::fromString('idle.' . bin2hex(random_bytes(8)));
        $lock = (new MySqlMutex($this->connectionWithWaitTimeout(2)))->tryAcquire($name);
        self::assertNotNull($lock);

        usleep(2_500_000);

        self::assertTrue($this->waitUntilFree($name, 5.0), 'The server must drop an idle holder after its wait_timeout.');
        self::assertFalse($lock->isHeld());
    }

    public function testRefreshingHolderKeepsLockBeyondWaitTimeout(): void
    {
        $name = LockName::fromString('busy.' . bin2hex(random_bytes(8)));
        $lock = (new MySqlMutex($this->connectionWithWaitTimeout(2)))->tryAcquire($name);
        self::assertNotNull($lock);

        try {
            for ($i = 0; $i < 7; ++$i) {
                usleep(500_000);
                $lock->refresh();
            }

            self::assertFalse($this->waitUntilFree($name, 0.0));
            self::assertTrue($lock->isHeld());
        } finally {
            $lock->release();
        }
    }

    public function testKilledConnectionMeansLockLost(): void
    {
        $name = LockName::fromString('killed.' . bin2hex(random_bytes(8)));
        $connection = MySqlConnections::create();
        $lock = (new MySqlMutex($connection))->tryAcquire($name);
        self::assertNotNull($lock);

        $this->killConnection($connection);

        self::assertFalse($lock->isHeld());
        try {
            $lock->refresh();
            self::fail('Refreshing a lock on a killed connection must throw LockLost.');
        } catch (LockLost) {
        }
        $other = $this->createMutex()->tryAcquire($name);
        self::assertNotNull($other);
        $other->release();
    }

    public function testFailedOwnershipQueryOnLiveSessionRaisesMutexUnavailableAndKeepsTheLock(): void
    {
        $name = LockName::fromString('interrupted.' . bin2hex(random_bytes(8)));
        $connection = new InterruptingPdo(...MySqlConnections::arguments());
        $lock = (new MySqlMutex($connection))->tryAcquire($name);
        self::assertNotNull($lock);
        $connection->interruptOwnershipQueries();

        try {
            $lock->isHeld();
            self::fail('Expected MutexUnavailable.');
        } catch (MutexUnavailable) {
        }

        self::assertNull($this->createMutex()->tryAcquire($name));
        self::assertTrue($lock->isHeld());
        $lock->release();
        $other = $this->createMutex()->tryAcquire($name);
        self::assertNotNull($other);
        $other->release();
    }

    public function testFailedOwnershipQueryOnLiveSessionFailsRefreshAndReleaseWithoutLosingTheLock(): void
    {
        $name = LockName::fromString('interrupted.' . bin2hex(random_bytes(8)));
        $connection = new InterruptingPdo(...MySqlConnections::arguments());
        $lock = (new MySqlMutex($connection))->tryAcquire($name);
        self::assertNotNull($lock);

        foreach ([$lock->refresh(...), $lock->release(...)] as $operation) {
            $connection->interruptOwnershipQueries();

            try {
                $operation();
                self::fail('Expected MutexUnavailable.');
            } catch (MutexUnavailable) {
            }

            self::assertNull($this->createMutex()->tryAcquire($name));
        }

        $lock->refresh();
        $lock->release();
        $other = $this->createMutex()->tryAcquire($name);
        self::assertNotNull($other);
        $other->release();
    }

    public function testFailedOwnershipQueryOfAHeldLockFailsTheNextAcquireOnTheSameConnection(): void
    {
        $name = LockName::fromString('interrupted.' . bin2hex(random_bytes(8)));
        $connection = new InterruptingPdo(...MySqlConnections::arguments());
        $mutex = new MySqlMutex($connection);
        $lock = $mutex->tryAcquire($name);
        self::assertNotNull($lock);
        $connection->interruptOwnershipQueries();

        try {
            $mutex->tryAcquire($name);
            self::fail('Expected MutexUnavailable.');
        } catch (MutexUnavailable) {
        }

        self::assertNull($mutex->tryAcquire($name));
        $lock->release();
    }

    public function testFailedOwnershipQueryOfAnotherHeldLockDoesNotFailAcquiringADifferentName(): void
    {
        $held = LockName::fromString('interrupted.' . bin2hex(random_bytes(8)));
        $other = LockName::fromString('unrelated.' . bin2hex(random_bytes(8)));
        $connection = new InterruptingPdo(...MySqlConnections::arguments());
        $mutex = new MySqlMutex($connection);
        $lock = $mutex->tryAcquire($held);
        self::assertNotNull($lock);
        $connection->interruptOwnershipQueries();

        $otherLock = $mutex->tryAcquire($other);

        self::assertNotNull($otherLock);
        $connection->interruptOwnershipQueries(0);
        self::assertTrue($lock->isHeld());
        $otherLock->release();
        $lock->release();
    }

    public function testBackendFailureRaisesMutexUnavailable(): void
    {
        $connection = MySqlConnections::create();
        $mutex = new MySqlMutex($connection);
        $this->killConnection($connection);

        $this->expectException(MutexUnavailable::class);

        $mutex->tryAcquire(LockName::fromString('unavailable.' . bin2hex(random_bytes(8))));
    }

    public function testBackendFailureRaisesMutexUnavailableForSilentConnection(): void
    {
        $connection = MySqlConnections::create(null, \PDO::ERRMODE_SILENT);
        $mutex = new MySqlMutex($connection);
        $this->killConnection($connection);

        $this->expectException(MutexUnavailable::class);

        $mutex->tryAcquire(LockName::fromString('silent.' . bin2hex(random_bytes(8))));
    }

    public function testTwoMutexesSharingOneConnectionExcludeEachOther(): void
    {
        $name = LockName::fromString('shared.' . bin2hex(random_bytes(8)));
        $connection = MySqlConnections::create();
        $firstMutex = new MySqlMutex($connection);
        $secondMutex = new MySqlMutex($connection);
        $first = $firstMutex->tryAcquire($name);
        self::assertNotNull($first);

        self::assertNull($secondMutex->tryAcquire($name));

        $first->release();
        $second = $secondMutex->acquire($name, 0);
        self::assertNotNull($second);
        $second->release();
    }

    public function testSameNameInDifferentDatabasesIsDistinct(): void
    {
        $name = LockName::fromString('schema.' . bin2hex(random_bytes(8)));
        // Tests may connect only to scheduler_test; the read-only system schema stands in for a second database.
        $otherSchema = MySqlConnections::create();
        $otherSchema->exec('USE information_schema');
        $first = (new MySqlMutex($otherSchema))->tryAcquire($name);
        $second = (new MySqlMutex(MySqlConnections::create()))->tryAcquire($name);

        self::assertNotNull($first);
        self::assertNotNull($second);
        $first->release();
        $second->release();
    }

    private function connectionWithWaitTimeout(int $seconds): \PDO
    {
        $connection = MySqlConnections::create();
        $connection->exec('SET SESSION wait_timeout = ' . $seconds);

        return $connection;
    }

    private function waitUntilFree(LockName $name, float $seconds): bool
    {
        $database = MySqlConnections::create()->query('SELECT DATABASE()');
        self::assertInstanceOf(\PDOStatement::class, $database);
        $statement = MySqlConnections::create()->prepare('SELECT IS_FREE_LOCK(?)');
        $backendName = sha1($database->fetchColumn() . "\0" . $name->toString());
        $deadline = microtime(true) + $seconds;

        do {
            $statement->execute([$backendName]);
            if ((int) $statement->fetchColumn() === 1) {
                return true;
            }
            usleep(100_000);
        } while (microtime(true) < $deadline);

        return false;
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
        self::fail('Killed connection did not terminate.');
    }
}
