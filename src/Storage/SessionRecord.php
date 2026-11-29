<?php

declare(strict_types=1);

namespace Componenta\Session\Storage;

/** A snapshot of the stored payload and its opaque revision. */
final readonly class SessionRecord
{
    public function __construct(
        #[\SensitiveParameter]
        public string $data,
        public string $revision,
    ) {
        if ($revision === '') {
            throw new \InvalidArgumentException('Session revision must not be empty.');
        }
    }

    public function __debugInfo(): array
    {
        return ['data' => '[redacted]', 'revision' => $this->revision];
    }
}
