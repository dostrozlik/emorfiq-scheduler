<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Unit\Scheduling\Domain;

use Emorfiq\Scheduling\Domain\InvalidRunId;
use Emorfiq\Scheduling\Domain\RunId;
use Emorfiq\Scheduling\Domain\SchedulingException;
use PHPUnit\Framework\TestCase;

final class RunIdTest extends TestCase
{
    public function testKeepsPositiveValue(): void
    {
        self::assertSame(1, (new RunId(1))->value);
    }

    public function testRejectsZero(): void
    {
        try {
            new RunId(0);
            self::fail('Expected InvalidRunId.');
        } catch (InvalidRunId $e) {
            self::assertSame('Run id must be positive, got 0.', $e->getMessage());
        }
    }

    public function testRejectsNegative(): void
    {
        $this->expectException(SchedulingException::class);

        new RunId(-5);
    }
}
