<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Support;

/**
 * Temporary file that fixture jobs append to; exposed to jobs through SCHEDULER_TEST_RECORD_FILE.
 */
final readonly class RecordFile
{
    private const string VARIABLE = 'SCHEDULER_TEST_RECORD_FILE';

    private function __construct(
        private string $path
    ) {}

    public static function create(): self
    {
        $path = tempnam(sys_get_temp_dir(), 'record');
        if ($path === false) {
            throw new \RuntimeException('Cannot create record file.');
        }

        // Symfony Process hands only $_ENV and variables also present in $_SERVER to children.
        putenv(self::VARIABLE . '=' . $path);
        $_ENV[self::VARIABLE] = $path;

        return new self($path);
    }

    public function contents(): string
    {
        return (string) file_get_contents($this->path);
    }

    public function clear(): void
    {
        file_put_contents($this->path, '');
    }

    public function delete(): void
    {
        putenv(self::VARIABLE);
        unset($_ENV[self::VARIABLE]);
        @unlink($this->path);
    }
}
