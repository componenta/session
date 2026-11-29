<?php

declare(strict_types=1);

namespace Componenta\Session;

use Componenta\Stdlib\RandomToken;

final class SessionIdGenerator implements SessionIdGeneratorInterface
{
    public const int MAX_BYTES = 256;

    public function __construct(private readonly int $length = 32)
    {
        if ($length < 16 || $length > self::MAX_BYTES) {
            throw new \InvalidArgumentException('Session ID generation requires 16 to 256 random bytes.');
        }
    }

    public function generate(): SessionId
    {
        return new SessionId(RandomToken::generateHex($this->length));
    }
}
