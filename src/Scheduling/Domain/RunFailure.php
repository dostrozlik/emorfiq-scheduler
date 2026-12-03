<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Domain;

/**
 * What the run ledger records about a failed run: an exception class and/or an exit code, or the fixed label of a run
 * stopped by a shutdown; never a message or output, which may hold secrets.
 */
final readonly class RunFailure
{
    private const int MAX_CLASS_NAME_LENGTH = 200;

    private const string CLASS_NAME_PATTERN = '/^\\\\?[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D';

    private const string INTERRUPTED = 'interrupted by shutdown';

    private function __construct(
        public ?string $exceptionClass,
        public ?int $exitCode,
        private bool $interrupted = false,
    ) {}

    public static function fromException(\Throwable $exception, ?int $exitCode = null): self
    {
        return new self(self::namedClass($exception), $exitCode);
    }

    /**
     * The exception class is kept only when it is a well-formed class name; whoever reads it from another process
     * must check that it names an existing \Throwable before passing it here.
     */
    public static function fromExitCode(int $exitCode, ?string $exceptionClass = null): self
    {
        return new self($exceptionClass !== null && self::isWellFormedClassName($exceptionClass) ? $exceptionClass : null, $exitCode);
    }

    /**
     * The supervisor stopped the run because its process was asked to shut down.
     */
    public static function interrupted(): self
    {
        return new self(null, null, true);
    }

    /**
     * Checks the format only; the class is never loaded.
     */
    public static function isWellFormedClassName(string $class): bool
    {
        return strlen($class) <= self::MAX_CLASS_NAME_LENGTH && preg_match(self::CLASS_NAME_PATTERN, $class) === 1;
    }

    public function toString(): string
    {
        if ($this->interrupted) {
            return self::INTERRUPTED;
        }

        $exitCode = $this->exitCode === null ? null : sprintf('exit code %d', $this->exitCode);

        return match (true) {
            $this->exceptionClass === null => (string) $exitCode,
            $exitCode === null => $this->exceptionClass,
            default => sprintf('%s (%s)', $this->exceptionClass, $exitCode),
        };
    }

    /**
     * Anonymous class names contain a NUL byte and the declaring file path.
     */
    private static function namedClass(\Throwable $exception): string
    {
        $class = $exception::class;

        while (str_contains($class, '@anonymous')) {
            $parent = get_parent_class($class);
            if ($parent === false || ! is_a($parent, \Throwable::class, true)) {
                return \Throwable::class;
            }
            $class = $parent;
        }

        return $class;
    }
}
