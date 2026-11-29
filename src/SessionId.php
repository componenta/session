<?php

declare(strict_types=1);

namespace Componenta\Session;

use Componenta\Session\Exception\InvalidSessionIdException;

readonly class SessionId implements \Stringable
{
    public const int MAX_BYTES = 4096;

    private(set) string $value;

    public function __construct(#[\SensitiveParameter] string $value)
    {
        if ($value === '') {
            throw InvalidSessionIdException::empty();
        }
        if (strlen($value) > self::MAX_BYTES || preg_match('/[\x00-\x1F\x7F]/', $value) !== 0) {
            throw InvalidSessionIdException::invalidFormat($value);
        }

        $this->value = $value;
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }

    public function __debugInfo(): array
    {
        return ['value' => '[redacted]'];
    }
}
