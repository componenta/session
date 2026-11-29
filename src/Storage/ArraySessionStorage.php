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
    /** @var array<array-key, array{data: string, expires: int, revision: string}> */
    private array $sessions = [];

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
        return $this->readAt($id, $this->clock->now()->getTimestamp());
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
        $now = $this->clock->now()->getTimestamp();
        if ($this->readAt($id, $now)?->revision !== $expectedRevision
            || $expiresAt <= $now) {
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
        $now = $this->clock->now()->getTimestamp();
        if ($this->readAt($oldId, $now)?->revision !== $expectedRevision
            || $this->readAt($newId, $now) !== null
            || $expiresAt <= $now) {
            return null;
        }

        $revision = $this->publish($newId, $data, $expiresAt);
        $this->destroy($oldId);
        return $revision;
    }

    public function destroy(SessionId $id): void
    {
        unset($this->sessions[$id->value]);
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
                unset($this->sessions[$key]);
                $count++;
            }
        }
        return $count;
    }

    /** @return array<array-key, array{data: string, expires: int}> */
    public function all(): array
    {
        return array_map(static fn (array $record): array => [
            'data' => $record['data'],
            'expires' => $record['expires'],
        ], $this->sessions);
    }

    public function clear(): void
    {
        $this->sessions = [];
    }

    /**
     * No caller-controlled operation is invoked after sampling the clock.
     * Payload, expiry and revision are observed as one record.
     */
    private function readAt(SessionId $id, int $now): ?SessionRecord
    {
        $session = $this->sessions[$id->value] ?? null;
        if ($session === null) {
            return null;
        }
        if ($session['expires'] <= $now) {
            $this->destroy($id);
            return null;
        }
        return new SessionRecord($session['data'], $session['revision']);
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
        $this->sessions[$id->value] = ['data' => $data, 'expires' => $expires, 'revision' => $revision];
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
