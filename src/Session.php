<?php

declare(strict_types=1);

namespace Componenta\Session;

final class Session implements SessionInterface
{
    public function __construct(
        private(set) SessionId $id,
        private(set) readonly SessionData $data = new SessionData,
        private(set) readonly SessionMetadata $metadata = new SessionMetadata,
    ) {}

    /** @internal The lifecycle manager alone coordinates identifier changes with storage. */
    public function replaceId(SessionId $id): void
    {
        $this->id = $id;
    }

    public function __debugInfo(): array
    {
        return ['id' => '[redacted]', 'data' => '[redacted]'];
    }

    private function __clone() {}
}
