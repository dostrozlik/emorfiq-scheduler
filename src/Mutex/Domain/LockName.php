<?php

declare(strict_types=1);

namespace Emorfiq\Mutex\Domain;

final readonly class LockName
{
    private function __construct(
        private string $name
    ) {}

    public static function fromString(string $name): self
    {
        if (preg_match('/^[A-Za-z0-9._:-]{1,200}$/D', $name) !== 1) {
            throw InvalidLockName::forName($name);
        }

        return new self($name);
    }

    public function toString(): string
    {
        return $this->name;
    }

    public function equals(self $other): bool
    {
        return $this->name === $other->name;
    }
}
