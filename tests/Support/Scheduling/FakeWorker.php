<?php

declare(strict_types=1);

namespace Emorfiq\Tests\Support\Scheduling;

use Emorfiq\Scheduling\Application\Worker;

final class FakeWorker implements Worker
{
    public bool $stopped = false;

    public bool $stopFails = false;

    private readonly int $startedAtMs;

    /**
     * @param array<int, \Closure(): void> $callbacksAtMs fired once when fake time since start passes the key
     */
    public function __construct(
        private readonly int $runsForMs,
        private readonly int $exitCode,
        private readonly string $stderr,
        private readonly FakeClock $clock,
        private array $callbacksAtMs = [],
        private readonly ?string $failureClass = null,
    ) {
        $this->startedAtMs = $this->clock->monotonicMs();
    }

    public function isRunning(): bool
    {
        $elapsed = $this->clock->monotonicMs() - $this->startedAtMs;

        foreach ($this->callbacksAtMs as $atMs => $callback) {
            if ($elapsed >= $atMs) {
                unset($this->callbacksAtMs[$atMs]);
                $callback();
            }
        }

        return $elapsed < $this->runsForMs;
    }

    public function exitCode(): ?int
    {
        return $this->isRunning() ? null : $this->exitCode;
    }

    public function stop(): void
    {
        $this->stopped = true;

        if ($this->stopFails) {
            throw new \RuntimeException('cannot stop');
        }
    }

    public function errorOutput(): string
    {
        return $this->stderr;
    }

    public function failureClass(): ?string
    {
        return $this->failureClass;
    }
}
