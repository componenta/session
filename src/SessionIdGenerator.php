<?php

declare(strict_types=1);

namespace Componenta\Session;

use Componenta\Stdlib\RandomToken;

final class SessionIdGenerator implements SessionIdGeneratorInterface
{
    public function __construct(
        private readonly int $length = 32,
    ) {}

    public function generate(): SessionId
    {
        return new SessionId(RandomToken::generateHex($this->length));
    }
}
