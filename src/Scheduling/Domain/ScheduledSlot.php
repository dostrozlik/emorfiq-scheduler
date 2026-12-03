<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Domain;

final readonly class ScheduledSlot
{
    private const string FORMAT = 'Y-m-d\TH:i\Z';

    private function __construct(
        private \DateTimeImmutable $minute
    ) {}

    public static function fromDateTime(\DateTimeImmutable $dateTime): self
    {
        $utc = $dateTime->setTimezone(new \DateTimeZone('UTC'));

        return new self($utc->setTime((int) $utc->format('G'), (int) $utc->format('i')));
    }

    public static function fromString(string $value): self
    {
        $parsed = \DateTimeImmutable::createFromFormat('!' . self::FORMAT, $value, new \DateTimeZone('UTC'));

        if ($parsed === false || $parsed->format(self::FORMAT) !== $value) {
            throw InvalidScheduledSlot::forValue($value);
        }

        return new self($parsed);
    }

    public function toString(): string
    {
        return $this->minute->format(self::FORMAT);
    }

    public function toDateTime(): \DateTimeImmutable
    {
        return $this->minute;
    }

    public function equals(self $other): bool
    {
        return $this->toString() === $other->toString();
    }
}
