<?php

declare(strict_types=1);

namespace Componenta\Session;

final class SessionMetadata
{
    public readonly \DateTimeImmutable $createdAt;
    private(set) \DateTimeImmutable $lastUsedAt;

    public function __construct(
        ?\DateTimeImmutable $createdAt = null,
        ?\DateTimeImmutable $lastUsedAt = null,
    ) {
        $this->createdAt = $createdAt ?? new \DateTimeImmutable();
        $this->lastUsedAt = $lastUsedAt ?? $this->createdAt;
        if ($this->lastUsedAt < $this->createdAt) {
            throw new \InvalidArgumentException('Session activity precedes creation.');
        }
    }

    public function touch(?\DateTimeImmutable $now = null): void
    {
        $now ??= new \DateTimeImmutable();
        if ($now > $this->lastUsedAt) {
            $this->lastUsedAt = $now;
        }
    }

    /** @return array{created_at: int, last_used_at: int} */
    public function toArray(): array
    {
        return [
            'created_at' => $this->createdAt->getTimestamp(),
            'last_used_at' => $this->lastUsedAt->getTimestamp(),
        ];
    }

    /** @param array<array-key, mixed> $data */
    public static function fromArray(array $data, ?\DateTimeImmutable $now = null): self
    {
        if (!is_int($data['created_at'] ?? null) || !is_int($data['last_used_at'] ?? null)) {
            throw new \InvalidArgumentException('Invalid stored session timestamps.');
        }
        $now ??= new \DateTimeImmutable();
        return new self(
            $now->setTimestamp($data['created_at']),
            $now->setTimestamp($data['last_used_at']),
        );
    }
}
