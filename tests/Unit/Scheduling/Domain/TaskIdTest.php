<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Unit\Scheduling\Domain;

use Emorfiq\Scheduling\Domain\InvalidTaskId;
use Emorfiq\Scheduling\Domain\TaskId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TaskIdTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function validIds(): iterable
    {
        yield 'dotted and dashed' => ['reports.daily-summary'];
        yield 'single char' => ['a'];
        yield 'underscore and digit' => ['x_1'];
        yield 'maximum length' => [str_repeat('a', 100)];
    }

    #[DataProvider('validIds')]
    public function testAcceptsValidId(string $id): void
    {
        self::assertSame($id, TaskId::fromString($id)->toString());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidIds(): iterable
    {
        yield 'empty' => [''];
        yield 'uppercase' => ['Reports'];
        yield 'leading separator' => ['-a'];
        yield 'doubled separator' => ['a..b'];
        yield 'trailing separator' => ['a.'];
        yield 'too long' => [str_repeat('a', 101)];
        yield 'trailing newline' => ["a\n"];
    }

    #[DataProvider('invalidIds')]
    public function testRejectsInvalidId(string $id): void
    {
        $this->expectException(InvalidTaskId::class);

        TaskId::fromString($id);
    }

    public function testErrorMessageTruncatesAndEncodesInput(): void
    {
        try {
            TaskId::fromString(str_repeat('A', 80) . "\n");
            self::fail('Expected InvalidTaskId.');
        } catch (InvalidTaskId $e) {
            self::assertStringContainsString(str_repeat('A', 50) . '"...', $e->getMessage());
            self::assertStringNotContainsString("\n", $e->getMessage());
        }
    }

    public function testEquality(): void
    {
        self::assertTrue(TaskId::fromString('a')->equals(TaskId::fromString('a')));
        self::assertFalse(TaskId::fromString('a')->equals(TaskId::fromString('b')));
    }
}
