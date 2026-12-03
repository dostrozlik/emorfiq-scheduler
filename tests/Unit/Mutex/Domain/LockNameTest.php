<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Unit\Mutex\Domain;

use Emorfiq\Mutex\Domain\InvalidLockName;
use Emorfiq\Mutex\Domain\LockName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LockNameTest extends TestCase
{
    public function testAcceptsValidName(): void
    {
        self::assertSame('task.reports-daily:v1', LockName::fromString('task.reports-daily:v1')->toString());
    }

    public function testAcceptsMaximumLength(): void
    {
        self::assertSame(200, strlen(LockName::fromString(str_repeat('a', 200))->toString()));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidNames(): iterable
    {
        yield 'empty' => [''];
        yield 'too long' => [str_repeat('a', 201)];
        yield 'space' => ['with space'];
        yield 'non-ascii' => ['ü'];
        yield 'trailing newline' => ["name\n"];
    }

    #[DataProvider('invalidNames')]
    public function testRejectsInvalidName(string $name): void
    {
        $this->expectException(InvalidLockName::class);

        LockName::fromString($name);
    }

    public function testEqualsComparesCaseSensitively(): void
    {
        self::assertTrue(LockName::fromString('Report')->equals(LockName::fromString('Report')));
        self::assertFalse(LockName::fromString('Report')->equals(LockName::fromString('report')));
    }

    public function testInvalidNameMessageIsShortAndSingleLine(): void
    {
        try {
            LockName::fromString(str_repeat("line\n", 200));
            self::fail('Expected InvalidLockName.');
        } catch (InvalidLockName $e) {
            self::assertStringNotContainsString("\n", $e->getMessage());
            self::assertLessThan(200, strlen($e->getMessage()));
        }
    }
}
