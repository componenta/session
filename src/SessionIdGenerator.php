<?php

declare(strict_types=1);

namespace Componenta\Session;

use Componenta\Stdlib\RandomToken;

final class SessionIdGenerator implements SessionIdGeneratorInterface
{
    public function __construct(private readonly int $length = 32)
    {
        if ($length < 16 || $length > intdiv(SessionId::MAX_BYTES, 2)) {
            throw new \InvalidArgumentException('Session ID generation requires 16 to 2048 random bytes.');
        }
    }

    public function generate(): SessionId
    {
        return new SessionId(RandomToken::generateHex($this->length));
    }
}
