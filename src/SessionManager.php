<?php

declare(strict_types=1);

namespace Componenta\Session;

use Componenta\Clock\Clock;
use Componenta\Session\Exception\SessionConflictException;
use Componenta\Session\Exception\SessionException;
use Componenta\Session\Serializer\JsonSerializer;
use Componenta\Session\Serializer\SessionSerializerInterface;
use Componenta\Session\Storage\VersionedSessionStorageInterface;
use Psr\Clock\ClockInterface;

use function min;

final class SessionManager implements SessionManagerInterface
{
    private const string METADATA_KEY = '_meta';
    private const string DATA_KEY = '_data';

    /** @var \WeakMap<Session, array{id: SessionId, revision: ?string, destroyed: bool}> */
    private \WeakMap $states;
    /** @var \WeakMap<Session, true> */
    private \WeakMap $busy;

    public function __construct(
        private readonly VersionedSessionStorageInterface $storage,
        private readonly SessionSerializerInterface $serializer = new JsonSerializer(),
        private readonly SessionIdGeneratorInterface $idGenerator = new SessionIdGenerator(),
        private readonly SessionConfig $config = new SessionConfig(),
        private readonly ClockInterface $clock = new Clock(),
    ) {
        $this->states = new \WeakMap();
        $this->busy = new \WeakMap();
    }

    public function start(?SessionId $id = null): SessionInterface
    {
        $record = $id === null ? null : $this->storage->readVersioned($id);
        $now = $this->clock->now();
        if ($record !== null) {
            try {
                $session = $this->hydrate($id, $this->serializer->unserialize($record->data), $now);
            } catch (\Throwable $failure) {
                throw SessionException::startFailed('Invalid session data', $failure);
            }

            $now = $this->clock->now();
            if ($session->metadata->lastUsedAt->getTimestamp() > $now->getTimestamp()) {
                throw SessionException::startFailed('Stored session timestamps exceed the current time.');
            }
            if ($this->remainingLifetime($session, $now) > 0
                && $this->remainingSince($session->metadata->lastUsedAt->getTimestamp(), $this->config->ttl, $now->getTimestamp()) > 0) {
                $session->metadata->touch($now);
                $this->remember($session, $record->revision);
                return $session;
            }
            // Do not unconditionally delete the old record here: it could
            // have been replaced since the snapshot was taken.
        }

        $session = new Session($this->generateId($id), metadata: new SessionMetadata($now, $now));
        $this->remember($session, null);
        return $session;
    }

    public function save(SessionInterface $session): void
    {
        $session = $this->managed($session);
        $this->mutate($session, function () use ($session): void {
            $state = $this->state($session);
            if ($state['destroyed']) {
                return;
            }

            $now = $this->clock->now();
            $raw = $this->encode($session, $now);
            $this->state($session);
            $revision = $this->storage->compareAndWrite(
                $state['id'], $state['revision'], $raw, $this->expiresAt($session, $now),
            );
            if ($revision === null) {
                throw new SessionConflictException('Session changed, expired or was destroyed before save.');
            }

            $session->metadata->touch($now);
            $this->remember($session, $revision);
        });
    }

    public function destroy(SessionInterface $session): void
    {
        $session = $this->managed($session);
        $this->mutate($session, function () use ($session): void {
            $state = $this->state($session);
            if ($state['destroyed']) {
                return;
            }

            if ($state['revision'] !== null) {
                $this->revoke($state['id'], $session);
            } else {
                // An unpublished ID is not owned by this manager in storage.
                $session->data->clear();
                $this->remember($session, null, destroyed: true);
            }
        });
    }

    public function destroyMany(SessionId ...$ids): void
    {
        foreach ($ids as $id) {
            $this->revoke($id);
        }
    }

    public function regenerate(SessionInterface $session): void
    {
        $session = $this->managed($session);
        $this->mutate($session, function () use ($session): void {
            $state = $this->state($session);
            if ($state['destroyed']) {
                throw new SessionConflictException('Cannot regenerate a destroyed session.');
            }

            $old = $state['id'];
            $new = $this->generateId($old);
            $now = $this->clock->now();
            $raw = $this->encode($session, $now);
            $this->state($session);
            $revision = $this->storage->rotate(
                $old, $state['revision'], $new, $raw, $this->expiresAt($session, $now),
            );
            if ($revision === null) {
                throw new SessionConflictException('Session changed or the generated ID is already in use.');
            }

            $session->replaceId($new);
            $session->metadata->touch($now);
            $this->remember($session, $revision);
        });
    }

    public function isDestroyed(SessionInterface $session): bool
    {
        return $this->state($this->managed($session))['destroyed'];
    }

    public function gc(): int
    {
        return $this->storage->gc($this->config->gcMaxLifetime);
    }

    public function getConfig(): SessionConfig
    {
        return $this->config;
    }

    private function managed(SessionInterface $session): Session
    {
        if (!$session instanceof Session || !isset($this->states[$session])) {
            throw new SessionConflictException('Session does not belong to this manager.');
        }
        return $session;
    }

    /** @return array{id: SessionId, revision: ?string, destroyed: bool} */
    private function state(Session $session): array
    {
        $state = $this->states[$session];
        if (!$state['id']->equals($session->id)) {
            throw new SessionConflictException('Managed session ID must be changed through regenerate().');
        }
        return $state;
    }

    private function remember(Session $session, ?string $revision, bool $destroyed = false): void
    {
        $this->states[$session] = ['id' => $session->id, 'revision' => $revision, 'destroyed' => $destroyed];
    }

    private function mutate(Session $session, \Closure $operation): void
    {
        if (isset($this->busy[$session])) {
            throw new SessionConflictException('A session lifecycle operation is already in progress.');
        }
        $this->busy[$session] = true;
        try {
            $operation();
        } finally {
            unset($this->busy[$session]);
        }
    }

    private function revoke(SessionId $id, ?Session $owner = null): void
    {
        // Refuse a reentrant local revocation of an object in a save/rotation.
        foreach ($this->states as $session => $state) {
            if ($session !== $owner && $state['id']->equals($id) && isset($this->busy[$session])) {
                throw new SessionConflictException('A session lifecycle operation is already in progress.');
            }
        }
        $this->storage->destroy($id);
        foreach ($this->states as $session => $state) {
            if ($state['id']->equals($id)) {
                $session->data->clear();
                $this->states[$session] = ['id' => $state['id'], 'revision' => null, 'destroyed' => true];
            }
        }
    }

    private function generateId(?SessionId $excluded): SessionId
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $id = $this->idGenerator->generate();
            if (($excluded === null || !$excluded->equals($id)) && !$this->storage->exists($id)) {
                return $id;
            }
        }
        throw new SessionConflictException('Could not allocate an unused session ID.');
    }

    private function remainingLifetime(Session $session, \DateTimeImmutable $now): int
    {
        return $this->remainingSince(
            $session->metadata->createdAt->getTimestamp(),
            $this->config->absoluteLifetime,
            $now->getTimestamp(),
        );
    }

    private function remainingSince(int $start, int $lifetime, int $current): int
    {
        $deadline = $this->deadline($start, $lifetime);

        if ($current >= $deadline) {
            return 0;
        }
        // Clamp before the subtraction result is converted to an integer.
        return (int) min($lifetime, $deadline - $current);
    }

    private function expiresAt(Session $session, \DateTimeImmutable $activity): int
    {
        $created = $session->metadata->createdAt->getTimestamp();
        $absolute = $this->deadline($created, $this->config->absoluteLifetime);
        $idle = $this->deadline($activity->getTimestamp(), $this->config->ttl);
        $expiresAt = min($absolute, $idle);
        if ($expiresAt <= $this->clock->now()->getTimestamp()) {
            throw new SessionConflictException('Session reached its expiration deadline.');
        }
        return $expiresAt;
    }

    private function deadline(int $start, int $lifetime): int
    {
        return $start > PHP_INT_MAX - $lifetime ? PHP_INT_MAX : $start + $lifetime;
    }

    private function encode(Session $session, \DateTimeImmutable $now): string
    {
        try {
            $metadata = $session->metadata->toArray();
            if ($metadata['last_used_at'] > $now->getTimestamp()) {
                throw new \UnexpectedValueException('Session activity exceeds the current time.');
            }
            $metadata['last_used_at'] = $now->getTimestamp();
            return $this->serializer->serialize([
                self::METADATA_KEY => $metadata,
                self::DATA_KEY => $session->data->toArray(),
            ]);
        } catch (\Throwable $failure) {
            throw SessionException::saveFailed('Failed to serialize session data', $failure);
        }
    }

    /** @param array<array-key, mixed> $data */
    private function hydrate(SessionId $id, array $data, \DateTimeImmutable $now): Session
    {
        if (!is_array($data[self::METADATA_KEY] ?? null) || !is_array($data[self::DATA_KEY] ?? null)) {
            throw new \UnexpectedValueException('Invalid session record structure.');
        }
        return new Session(
            $id,
            SessionData::fromArray($data[self::DATA_KEY]),
            SessionMetadata::fromArray($data[self::METADATA_KEY], $now),
        );
    }

    private function __clone() {}
}
