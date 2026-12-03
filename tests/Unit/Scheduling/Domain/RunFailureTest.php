<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Unit\Scheduling\Domain;

use Emorfiq\Scheduling\Domain\RunFailure;
use Emorfiq\Scheduling\Domain\UnknownTask;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RunFailureTest extends TestCase
{
    public function testExceptionIsDescribedByItsClassOnly(): void
    {
        $failure = RunFailure::fromException(new \RuntimeException('password=secret'));

        self::assertSame(\RuntimeException::class, $failure->toString());
        self::assertSame(\RuntimeException::class, $failure->exceptionClass);
        self::assertNull($failure->exitCode);
    }

    public function testExceptionWithExitCodeNamesBoth(): void
    {
        self::assertSame('LogicException (exit code 3)', RunFailure::fromException(new \LogicException('x'), 3)->toString());
    }

    public function testAnonymousExceptionIsDescribedByNearestNamedAncestor(): void
    {
        $failure = RunFailure::fromException(new class('x') extends \InvalidArgumentException {});

        self::assertSame(\InvalidArgumentException::class, $failure->toString());
    }

    public function testExitCodeAloneIsDescribedByIt(): void
    {
        $failure = RunFailure::fromExitCode(137);

        self::assertSame('exit code 137', $failure->toString());
        self::assertNull($failure->exceptionClass);
        self::assertSame(137, $failure->exitCode);
    }

    public function testExitCodeWithExceptionClassNamesBoth(): void
    {
        self::assertSame('Emorfiq\Scheduling\Domain\UnknownTask (exit code 1)', RunFailure::fromExitCode(1, UnknownTask::class)->toString());
    }

    public function testInterruptedRunIsDescribedByAFixedLabel(): void
    {
        $failure = RunFailure::interrupted();

        self::assertSame('interrupted by shutdown', $failure->toString());
        self::assertNull($failure->exceptionClass);
        self::assertNull($failure->exitCode);
    }

    public function testWellFormedClassFromAnotherProcessIsKeptWithoutLoadingIt(): void
    {
        $failure = RunFailure::fromExitCode(1, 'Vendor\\Gone\\JobFailed');

        self::assertSame('Vendor\Gone\JobFailed (exit code 1)', $failure->toString());
        self::assertFalse(class_exists('Vendor\\Gone\\JobFailed', false));
    }

    #[DataProvider('malformedClasses')]
    public function testMalformedExceptionClassIsIgnored(string $class): void
    {
        $failure = RunFailure::fromExitCode(1, $class);

        self::assertSame('exit code 1', $failure->toString());
        self::assertNull($failure->exceptionClass);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedClasses(): iterable
    {
        yield 'too long' => [str_repeat('A', 201)];
        yield 'not a class name' => ['RuntimeException; DROP TABLE'];
        yield 'trailing separator' => ['Foo\\'];
        yield 'empty' => [''];
    }

    #[DataProvider('classNames')]
    public function testClassNameFormatIsRecognised(string $class, bool $wellFormed): void
    {
        self::assertSame($wellFormed, RunFailure::isWellFormedClassName($class));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function classNames(): iterable
    {
        yield 'global' => [\RuntimeException::class, true];
        yield 'namespaced' => [UnknownTask::class, true];
        yield 'leading separator' => ['\\RuntimeException', true];
        yield 'unknown but well formed' => ['Does\\Not\\Exist', true];
        yield 'longest allowed' => [str_repeat('A', 200), true];
        yield 'too long' => [str_repeat('A', 201), false];
        yield 'not a class name' => ['Foo; DROP TABLE', false];
    }
}
