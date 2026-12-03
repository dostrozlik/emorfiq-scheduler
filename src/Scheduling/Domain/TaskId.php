<?php

declare(strict_types=1);

namespace Emorfiq\Scheduling\Domain;

final readonly class TaskId
{
    private function __construct(
        private string $id
    ) {}

    public static function fromString(string $id): self
    {
        if (strlen($id) > 100 || preg_match('/^[a-z0-9]+([._-][a-z0-9]+)*$/D', $id) !== 1) {
            throw InvalidTaskId::forId($id);
        }

        return new self($id);
    }

    public function toString(): string
    {
        return $this->id;
    }

    public function equals(self $other): bool
    {
        return $this->id === $other->id;
    }
}
