<?php

declare(strict_types=1);

namespace Componenta\Session;

final class SessionMetadata
{
    public function __construct(
        public \DateTimeImmutable $createdAt = new \DateTimeImmutable(),
        public \DateTimeImmutable $lastUsedAt = new \DateTimeImmutable(),
    ) {}

    public function touch(?\DateTimeImmutable $now = null): void
    {
        $this->lastUsedAt = $now ?? new \DateTimeImmutable();
    }

    public function toArray(): array
    {
        return [
            'created_at' => $this->createdAt->getTimestamp(),
            'last_used_at' => $this->lastUsedAt->getTimestamp(),
        ];
    }

    public static function fromArray(array $data, ?\DateTimeImmutable $now = null): self
    {
        $now ??= new \DateTimeImmutable();
        return new self(
            $now->setTimestamp($data['created_at'] ?? $now->getTimestamp()),
            $now->setTimestamp($data['last_used_at'] ?? $now->getTimestamp()),
        );
    }
}
