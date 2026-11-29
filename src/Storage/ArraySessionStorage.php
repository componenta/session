<?php

declare(strict_types=1);

namespace Componenta\Session\Storage;

use Componenta\Clock\Clock;
use Componenta\Session\SessionId;
use Componenta\Session\Exception\StorageException;
use Componenta\Stdlib\RandomToken;
use Psr\Clock\ClockInterface;

final class ArraySessionStorage implements VersionedSessionStorageInterface
{
    /** @var array<string, array{data: string, expires: int}> */
    private array $sessions = [];

    /** @var array<string, string> */
    private array $revisions = [];

    public function __construct(
        private readonly ClockInterface $clock = new Clock(),
        private readonly int $maxPayloadBytes = 1048576,
    ) {
        if ($maxPayloadBytes < 1) {
            throw new \InvalidArgumentException('Session payload limit must be positive.');
        }
    }

    public function read(SessionId $id): ?string
    {
        return $this->readVersioned($id)?->data;
    }

    public function readVersioned(SessionId $id): ?SessionRecord
    {
        $session = $this->sessions[$id->value] ?? null;
        if ($session === null) {
            return null;
        }
        if ($session['expires'] <= $this->clock->now()->getTimestamp()) {
            $this->destroy($id);
            return null;
        }

        return new SessionRecord($session['data'], $this->revisions[$id->value]);
    }

    public function write(SessionId $id, #[\SensitiveParameter] string $data, int $ttl): void
    {
        $this->store($id, $data, $ttl);
    }

    public function compareAndWrite(
        SessionId $id,
        ?string $expectedRevision,
        #[\SensitiveParameter] string $data,
        int $expiresAt,
    ): ?string {
        if ($this->readVersioned($id)?->revision !== $expectedRevision
            || $expiresAt <= $this->clock->now()->getTimestamp()) {
            return null;
        }

        return $this->publish($id, $data, $expiresAt);
    }

    public function rotate(
        SessionId $oldId,
        ?string $expectedRevision,
        SessionId $newId,
        #[\SensitiveParameter] string $data,
        int $expiresAt,
    ): ?string {
        if ($oldId->equals($newId)) {
            throw new \InvalidArgumentException('Session rotation requires distinct IDs.');
        }
        if ($this->readVersioned($oldId)?->revision !== $expectedRevision
            || $this->readVersioned($newId) !== null
            || $expiresAt <= $this->clock->now()->getTimestamp()) {
            return null;
        }

        $revision = $this->publish($newId, $data, $expiresAt);
        $this->destroy($oldId);
        return $revision;
    }

    public function destroy(SessionId $id): void
    {
        unset($this->sessions[$id->value], $this->revisions[$id->value]);
    }

    public function exists(SessionId $id): bool
    {
        return $this->readVersioned($id) !== null;
    }

    public function gc(int $maxLifetime): int
    {
        if ($maxLifetime < 1) {
            throw new \InvalidArgumentException('GC lifetime must be positive.');
        }
        // Explicit per-record TTL is authoritative for this backend.
        $count = 0;
        $now = $this->clock->now()->getTimestamp();
        foreach ($this->sessions as $key => $session) {
            if ($session['expires'] <= $now) {
                unset($this->sessions[$key], $this->revisions[$key]);
                $count++;
            }
        }
        return $count;
    }

    /** @return array<string, array{data: string, expires: int}> */
    public function all(): array
    {
        return $this->sessions;
    }

    public function clear(): void
    {
        $this->sessions = [];
        $this->revisions = [];
    }

    private function store(SessionId $id, #[\SensitiveParameter] string $data, int $ttl): void
    {
        $this->publish($id, $data, $this->expiry($ttl));
    }

    private function publish(SessionId $id, #[\SensitiveParameter] string $data, int $expires): string
    {
        if (strlen($data) > $this->maxPayloadBytes) {
            throw new StorageException('Session payload exceeds the configured size limit.');
        }
        $revision = RandomToken::generateHex(16);
        $this->sessions[$id->value] = ['data' => $data, 'expires' => $expires];
        $this->revisions[$id->value] = $revision;
        return $revision;
    }

    private function expiry(int $ttl): int
    {
        $now = $this->clock->now()->getTimestamp();
        if ($ttl < 1 || $now > PHP_INT_MAX - $ttl) {
            throw new \InvalidArgumentException('Session TTL is outside the supported range.');
        }
        return $now + $ttl;
    }
}
