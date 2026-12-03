<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Unit\Scheduling\Domain;

use Emorfiq\Scheduling\Domain\InvalidScheduledSlot;
use Emorfiq\Scheduling\Domain\ScheduledSlot;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ScheduledSlotTest extends TestCase
{
    public function testFromDateTimeConvertsToUtcAndTruncatesToTheMinute(): void
    {
        $slot = ScheduledSlot::fromDateTime(new \DateTimeImmutable('2026-12-03 09:00:42.5', new \DateTimeZone('Europe/Prague')));

        self::assertSame('2026-12-03T08:00Z', $slot->toString());
    }

    public function testFromDateTimeYieldsUtcDateTime(): void
    {
        $slot = ScheduledSlot::fromDateTime(new \DateTimeImmutable('2026-12-03 09:00', new \DateTimeZone('Europe/Prague')));

        self::assertSame('UTC', $slot->toDateTime()->getTimezone()->getName());
    }

    public function testFromDateTimeHandlesHalfHourOffsetZone(): void
    {
        $slot = ScheduledSlot::fromDateTime(new \DateTimeImmutable('2026-12-03 13:30:00', new \DateTimeZone('Asia/Kolkata')));

        self::assertSame('2026-12-03T08:00Z', $slot->toString());
    }

    public function testFromDateTimeStaysInMinuteAtEndOfMinute(): void
    {
        $slot = ScheduledSlot::fromDateTime(new \DateTimeImmutable('2026-12-03 09:00:59.999999', new \DateTimeZone('Europe/Prague')));

        self::assertSame('2026-12-03T08:00Z', $slot->toString());
    }

    public function testFromDateTimeEqualsFromString(): void
    {
        $fromDateTime = ScheduledSlot::fromDateTime(new \DateTimeImmutable('2026-12-03 09:00:42', new \DateTimeZone('Europe/Prague')));

        self::assertTrue($fromDateTime->equals(ScheduledSlot::fromString('2026-12-03T08:00Z')));
    }

    public function testFromStringRoundTrips(): void
    {
        self::assertSame('2026-12-03T08:00Z', ScheduledSlot::fromString('2026-12-03T08:00Z')->toString());
    }

    public function testToDateTimeIsUtcWithoutSeconds(): void
    {
        $dateTime = ScheduledSlot::fromString('2026-12-03T08:00Z')->toDateTime();

        self::assertSame('UTC', $dateTime->getTimezone()->getName());
        self::assertSame('2026-12-03 08:00:00.000000', $dateTime->format('Y-m-d H:i:s.u'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidSlots(): iterable
    {
        yield 'space separated' => ['2026-12-03 08:00'];
        yield 'with seconds' => ['2026-12-03T08:00:00Z'];
        yield 'impossible month' => ['2026-13-03T08:00Z'];
        yield 'impossible day' => ['2026-02-30T08:00Z'];
        yield 'impossible hour' => ['2026-12-03T24:00Z'];
        yield 'no zone marker' => ['2026-12-03T08:00'];
        yield 'trailing newline' => ["2026-12-03T08:00Z\n"];
        yield 'empty' => [''];
    }

    #[DataProvider('invalidSlots')]
    public function testRejectsInvalidString(string $value): void
    {
        $this->expectException(InvalidScheduledSlot::class);

        ScheduledSlot::fromString($value);
    }

    public function testErrorMessageTruncatesAndEncodesInput(): void
    {
        try {
            ScheduledSlot::fromString(str_repeat('x', 80) . "\n");
            self::fail('Expected InvalidScheduledSlot.');
        } catch (InvalidScheduledSlot $e) {
            self::assertStringContainsString(str_repeat('x', 50) . '"...', $e->getMessage());
            self::assertStringNotContainsString("\n", $e->getMessage());
        }
    }

    public function testEquality(): void
    {
        self::assertTrue(ScheduledSlot::fromString('2026-12-03T08:00Z')->equals(ScheduledSlot::fromString('2026-12-03T08:00Z')));
        self::assertFalse(ScheduledSlot::fromString('2026-12-03T08:00Z')->equals(ScheduledSlot::fromString('2026-12-03T08:01Z')));
    }
}
