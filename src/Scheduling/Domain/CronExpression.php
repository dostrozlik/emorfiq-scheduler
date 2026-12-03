<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Domain;

use Cron\CronExpression as CronLib;

final readonly class CronExpression
{
    private function __construct(
        private string $expression
    ) {}

    public static function fromString(string $expression): self
    {
        $canonical = (string) preg_replace('/\s+/', ' ', trim($expression));

        if (! CronLib::isValidExpression($canonical)) {
            throw InvalidCronExpression::forExpression($expression);
        }

        $cron = new CronLib($canonical);

        try {
            $cron->getNextRunDate('2026-01-01 00:00:00', 0, false, 'UTC');
        } catch (\RuntimeException) {
            throw InvalidCronExpression::forExpression($expression);
        }

        // Macros such as @daily are stored expanded: backends (Laravel's schedule:list) expect five fields.
        return new self((string) $cron->getExpression());
    }

    public function toString(): string
    {
        return $this->expression;
    }
}
