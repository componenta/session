<?php

declare(strict_types=1);

namespace Componenta\Session;

readonly class SessionConfig
{
    /**
     * @param positive-int $ttl Session TTL in seconds
     * @param positive-int $gcMaxLifetime GC max lifetime in seconds
     * @param int<0, 100> $gcProbability GC probability percentage (0 = never, 100 = always)
     * @param positive-int $absoluteLifetime Maximum age from initial creation, in seconds
     */
    public function __construct(
        public int $ttl = 3600,
        public int $gcMaxLifetime = 3600,
        public int $gcProbability = 1,
        public int $absoluteLifetime = 86400,
    ) {
        if ($ttl < 1 || $gcMaxLifetime < 1 || $absoluteLifetime < 1) {
            throw new \InvalidArgumentException('Session idle, absolute and GC lifetimes must be positive.');
        }
        if ($gcProbability < 0 || $gcProbability > 100) {
            throw new \InvalidArgumentException('Session GC probability must be between 0 and 100.');
        }
    }
}
