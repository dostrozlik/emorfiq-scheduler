<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Unit\Scheduling\Domain;

use Emorfiq\Scheduling\Domain\CronExpression;
use Emorfiq\Scheduling\Domain\InvalidCronExpression;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CronExpressionTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function validExpressions(): iterable
    {
        yield 'every minute' => ['* * * * *'];
        yield 'step' => ['*/15 * * * *'];
        yield 'weekly' => ['0 8 * * 1'];
    }

    #[DataProvider('validExpressions')]
    public function testAcceptsValidExpression(string $expression): void
    {
        self::assertSame($expression, CronExpression::fromString($expression)->toString());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidExpressions(): iterable
    {
        yield 'empty' => [''];
        yield 'too few fields' => ['* * *'];
        yield 'out of range' => ['61 * * * *'];
        yield 'garbage' => ['not a cron'];
    }

    #[DataProvider('invalidExpressions')]
    public function testRejectsInvalidExpression(string $expression): void
    {
        $this->expectException(InvalidCronExpression::class);

        CronExpression::fromString($expression);
    }

    public function testStoresCanonicalWhitespace(): void
    {
        self::assertSame('* * * * *', CronExpression::fromString("*  * * * *\n")->toString());
        self::assertSame('0 8 * * 1', CronExpression::fromString("\t0 8 * * 1 ")->toString());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function macros(): iterable
    {
        yield 'daily' => ['@daily', '0 0 * * *'];
        yield 'hourly' => ['@hourly', '0 * * * *'];
        yield 'weekly' => ['@weekly', '0 0 * * 0'];
        yield 'upper case' => ['@DAILY', '0 0 * * *'];
        yield 'surrounding whitespace' => [" @monthly\n", '0 0 1 * *'];
    }

    // Backends such as Laravel's schedule:list split the expression into five fields.
    #[DataProvider('macros')]
    public function testMacroIsStoredInItsFiveFieldForm(string $macro, string $expected): void
    {
        self::assertSame($expected, CronExpression::fromString($macro)->toString());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function neverMatchingExpressions(): iterable
    {
        yield 'february 31st' => ['0 0 31 2 *'];
        yield 'february 30th' => ['0 0 30 2 *'];
    }

    #[DataProvider('neverMatchingExpressions')]
    public function testRejectsExpressionThatNeverRuns(string $expression): void
    {
        $this->expectException(InvalidCronExpression::class);

        CronExpression::fromString($expression);
    }

    public function testErrorMessageTruncatesAndEncodesInput(): void
    {
        try {
            CronExpression::fromString(str_repeat('x', 80) . "\n");
            self::fail('Expected InvalidCronExpression.');
        } catch (InvalidCronExpression $e) {
            self::assertStringContainsString(str_repeat('x', 50) . '"...', $e->getMessage());
            self::assertStringNotContainsString("\n", $e->getMessage());
        }
    }
}
