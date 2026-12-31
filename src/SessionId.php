<?php

declare(strict_types=1);

namespace Componenta\Session;

use Componenta\Session\Exception\InvalidSessionIdException;

use function preg_match;

final readonly class SessionId implements \Stringable
{
    public const int MAX_BYTES = 4096;

    private(set) string $value;

    public function __construct(#[\SensitiveParameter] string $value)
    {
        self::assertValid($value);
        $this->value = $value;
    }

    private static function assertValid(#[\SensitiveParameter] string $value): void
    {
        if ($value === '') {
            throw InvalidSessionIdException::empty();
        }
        if (strlen($value) > self::MAX_BYTES || preg_match('/[\x00-\x1F\x7F]/', $value) !== 0) {
            throw InvalidSessionIdException::invalidFormat($value);
        }

    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }

    /** @return array{value: string} */
    public function __serialize(): array
    {
        return ['value' => $this->value];
    }

    /** @param array<array-key, mixed> $data */
    public function __unserialize(#[\SensitiveParameter] array $data): void
    {
        if (count($data) !== 1 || !is_string($data['value'] ?? null)) {
            throw new InvalidSessionIdException('Invalid serialized session identifier.');
        }
        self::assertValid($data['value']);
        $this->value = $data['value'];
    }

    public function __debugInfo(): array
    {
        return ['value' => '[redacted]'];
    }
}
