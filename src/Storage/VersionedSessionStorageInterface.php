<?php

declare(strict_types=1);

namespace Componenta\Session\Storage;

use Componenta\Session\SessionId;

/**
 * Optimistic concurrency contract for cooperating session managers.
 * Revisions must change on every successful write, including identical payloads.
 */
interface VersionedSessionStorageInterface extends SessionStorageInterface
{
    public function readVersioned(SessionId $id): ?SessionRecord;

    /**
     * Atomically write only if the live record has the expected revision.
     * Null expected revision requires absence; null result means a conflict.
     * expiresAt is an absolute Unix timestamp in seconds, not a relative TTL.
     * A deadline reached before the conditional write must return null without publication.
     * On success return the new opaque revision.
     */
    public function compareAndWrite(SessionId $id, ?string $expectedRevision, string $data, int $expiresAt): ?string;

    /**
     * Verify the old revision and absence of the new ID, publish the new record,
     * and invalidate the old ID in the same synchronized operation.
     * Return the new revision or null on conflict. IDs must be distinct.
     * An expired expiresAt is a conflict, not an extension of the lifetime.
     * A conflict must leave both live records unchanged. No dual-valid grace period.
     */
    public function rotate(
        SessionId $oldId,
        ?string $expectedRevision,
        SessionId $newId,
        string $data,
        int $expiresAt,
    ): ?string;
}
