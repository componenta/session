<?php

declare(strict_types=1);

namespace Componenta\Session;

use Componenta\Clock\Clock;
use Componenta\Session\Exception\SessionConflictException;
use Componenta\Session\Exception\SessionException;
use Componenta\Session\Serializer\PhpSerializer;
use Componenta\Session\Serializer\SessionSerializerInterface;
use Componenta\Session\Storage\SessionStorageInterface;
use Componenta\Session\Storage\VersionedSessionStorageInterface;
use Psr\Clock\ClockInterface;

final class SessionManager implements SessionLifecycleInterface
{
    private const string METADATA_KEY = '_meta';
    private const string DATA_KEY = '_data';

    /** @var \WeakMap<SessionInterface, array{id: SessionId, revision: ?string, destroyed: bool}> */
    private \WeakMap $states;

    public function __construct(
        private readonly SessionStorageInterface $storage,
        private readonly SessionSerializerInterface $serializer = new PhpSerializer(),
        private readonly SessionIdGeneratorInterface $idGenerator = new SessionIdGenerator(),
        private readonly SessionConfig $config = new SessionConfig(),
        private readonly ClockInterface $clock = new Clock(),
    ) {
        $this->states = new \WeakMap();
    }

    public function start(?SessionId $id = null): SessionInterface
    {
        $revision = null;
        $raw = null;
        if ($id !== null) {
            if ($this->storage instanceof VersionedSessionStorageInterface) {
                $record = $this->storage->readVersioned($id);
                $raw = $record?->data;
                $revision = $record?->revision;
            } else {
                $raw = $this->storage->read($id);
            }
        }

        $now = $this->clock->now();
        if ($id === null || $raw === null) {
            $session = new Session($this->idGenerator->generate(), metadata: new SessionMetadata($now, $now));
        } else {
            try {
                $data = $this->serializer->unserialize($raw);
                $session = $this->hydrate($id, $data, $now);
                $session->metadata->touch($now);
            } catch (\Throwable $failure) {
                throw SessionException::startFailed('Invalid session data', $failure);
            }
        }

        $this->remember($session, $revision);
        return $session;
    }

    public function save(SessionInterface $session): void
    {
        $state = $this->state($session);
        if ($state['destroyed']) {
            return;
        }

        $raw = $this->encode($session);
        $revision = null;
        if ($this->storage instanceof VersionedSessionStorageInterface) {
            $revision = $this->storage->compareAndWrite($state['id'], $state['revision'], $raw, $this->config->ttl);
            if ($revision === null) {
                throw new SessionConflictException('Session changed, expired or was destroyed before save.');
            }
        } else {
            $this->storage->write($state['id'], $raw, $this->config->ttl);
        }

        $this->remember($session, $revision);
    }

    public function destroy(SessionInterface $session): void
    {
        $state = $this->state($session);
        if ($state['destroyed']) {
            return;
        }

        $this->destroyMany($state['id']);
        $session->data->clear();
        $this->remember($session, null, destroyed: true);
    }

    public function destroyMany(SessionId ...$ids): void
    {
        foreach ($ids as $id) {
            $this->storage->destroy($id);
            foreach ($this->states as $session => $state) {
                if ($state['id']->equals($id)) {
                    $session->data->clear();
                    $this->states[$session] = ['id' => $state['id'], 'revision' => null, 'destroyed' => true];
                }
            }
        }
    }

    public function regenerate(SessionInterface $session, bool $deleteOld = true): void
    {
        $state = $this->state($session);
        if ($state['destroyed']) {
            throw new SessionConflictException('Cannot regenerate a destroyed session.');
        }

        $old = $state['id'];
        $new = $this->idGenerator->generate();
        if ($old->equals($new)) {
            throw new SessionConflictException('Generated session ID is already in use.');
        }

        $raw = $this->encode($session);
        $revision = null;
        if ($this->storage instanceof VersionedSessionStorageInterface) {
            $revision = $this->storage->rotate($old, $state['revision'], $new, $raw, $this->config->ttl, $deleteOld);
            if ($revision === null) {
                throw new SessionConflictException('Session changed or the generated ID is already in use.');
            }
        } else {
            // A nonversioned backend cannot make this check atomic.
            if ($this->storage->exists($new)) {
                throw new SessionConflictException('Generated session ID is already in use.');
            }
            $this->storage->write($new, $raw, $this->config->ttl);
            if ($deleteOld) {
                try {
                    $this->storage->destroy($old);
                } catch (\Throwable $failure) {
                    try {
                        $this->storage->destroy($new);
                    } catch (\Throwable $cleanup) {
                        throw SessionException::saveFailed('Rotation failed and cleanup of the unpublished session failed', $failure);
                    }
                    throw $failure;
                }
            }
        }

        $session->id = $new;
        $this->remember($session, $revision);
    }

    public function isDestroyed(SessionInterface $session): bool
    {
        return $this->states[$session]['destroyed'] ?? false;
    }

    public function gc(): int
    {
        return $this->storage->gc($this->config->gcMaxLifetime);
    }

    public function getConfig(): SessionConfig
    {
        return $this->config;
    }

    /** @return array{id: SessionId, revision: ?string, destroyed: bool} */
    private function state(SessionInterface $session): array
    {
        $state = $this->states[$session] ?? ['id' => $session->id, 'revision' => null, 'destroyed' => false];
        if (!$state['id']->equals($session->id)) {
            throw new SessionConflictException('Managed session ID must be changed through regenerate().');
        }
        return $state;
    }

    private function remember(SessionInterface $session, ?string $revision, bool $destroyed = false): void
    {
        $this->states[$session] = ['id' => $session->id, 'revision' => $revision, 'destroyed' => $destroyed];
    }

    private function encode(SessionInterface $session): string
    {
        try {
            return $this->serializer->serialize([
                self::METADATA_KEY => $session->metadata->toArray(),
                self::DATA_KEY => $session->data->toArray(),
            ]);
        } catch (\Throwable $failure) {
            throw SessionException::saveFailed('Failed to serialize session data', $failure);
        }
    }

    /** @param array<string, mixed> $data */
    private function hydrate(SessionId $id, array $data, \DateTimeImmutable $now): Session
    {
        $metadata = isset($data[self::METADATA_KEY]) && is_array($data[self::METADATA_KEY])
            ? SessionMetadata::fromArray($data[self::METADATA_KEY], $now)
            : new SessionMetadata($now, $now);
        $sessionData = isset($data[self::DATA_KEY]) && is_array($data[self::DATA_KEY])
            ? SessionData::fromArray($data[self::DATA_KEY])
            : new SessionData();
        return new Session($id, $sessionData, $metadata);
    }
}
