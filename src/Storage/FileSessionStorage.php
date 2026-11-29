<?php

declare(strict_types=1);

namespace Componenta\Session\Storage;

use Componenta\Clock\Clock;
use Componenta\Clock\Deadline;
use Componenta\Clock\MonotonicClock;
use Componenta\Clock\MonotonicClockInterface;
use Componenta\Clock\NativeSleeper;
use Componenta\Clock\SleeperInterface;
use Componenta\Session\Exception\StorageException;
use Componenta\Session\Exception\StorageLockTimeoutException;
use Componenta\Session\SessionId;
use Componenta\Stdlib\FileReader;
use Componenta\Stdlib\FileWriter;
use Componenta\Stdlib\RandomToken;
use Psr\Clock\ClockInterface;

/**
 * Local regular files in an application-private directory.
 * All cooperating processes must use the same locking and storage format.
 */
final readonly class FileSessionStorage implements VersionedSessionStorageInterface
{
    private const string MAGIC = "\0Componenta.Session.1\0";
    private const int REVISION_BYTES = 32;
    private const int MAX_OVERHEAD = 64;
    private string $savePath;

    /** @param MonotonicClockInterface $monotonicClock Source must progress during real lock waits. */
    public function __construct(
        string $savePath,
        private string $prefix = 'sess_',
        private ClockInterface $clock = new Clock(),
        private int $maxPayloadBytes = 1048576,
        private int $lockWaitMilliseconds = 2000,
        private MonotonicClockInterface $monotonicClock = new MonotonicClock(),
        private SleeperInterface $sleeper = new NativeSleeper(),
    ) {
        if ($lockWaitMilliseconds < 0 || $lockWaitMilliseconds > 60000) {
            throw new \InvalidArgumentException('Session lock wait must be between 0 and 60000 milliseconds.');
        }
        if ($maxPayloadBytes < 1 || $maxPayloadBytes > PHP_INT_MAX - self::MAX_OVERHEAD) {
            throw new \InvalidArgumentException('Session payload limit is outside the supported range.');
        }
        if (preg_match('/\A[a-z0-9_-]{1,64}\z/D', $prefix) !== 1) {
            throw new \InvalidArgumentException('Session file prefix must contain 1 to 64 lowercase ASCII letters, digits, underscores or hyphens.');
        }
        if ($savePath === '' || str_contains($savePath, "\0") || str_contains($savePath, '://')) {
            throw new \InvalidArgumentException('Expected a local session directory.');
        }
        if (!is_dir($savePath) && !@mkdir($savePath, 0700, true) && !is_dir($savePath)) {
            throw new StorageException('Failed to create session directory.');
        }
        $resolved = realpath($savePath);
        if ($resolved === false || !is_dir($resolved)) {
            throw new StorageException('Failed to resolve session directory.');
        }
        if (!is_readable($resolved) || !is_writable($resolved)
            || (DIRECTORY_SEPARATOR === '/' && !is_executable($resolved))) {
            throw new StorageException('Session directory is inaccessible.');
        }
        if (DIRECTORY_SEPARATOR === '/') {
            clearstatcache(true, $resolved);
            $permissions = @fileperms($resolved);
            if ($permissions === false || ($permissions & 0077) !== 0) {
                throw new StorageException('Session directory must not permit group or other access.');
            }
        }
        $this->savePath = $resolved;
    }

    public function read(SessionId $id): ?string
    {
        return $this->readVersioned($id)?->data;
    }

    public function readVersioned(SessionId $id): ?SessionRecord
    {
        $path = $this->getPath($id);
        return $this->locked([$path], LOCK_SH, fn (): ?SessionRecord => $this->readRecord($path));
    }

    public function write(SessionId $id, #[\SensitiveParameter] string $data, int $ttl): void
    {
        $path = $this->getPath($id);
        $this->locked([$path], LOCK_EX, fn (): string => $this->publish($path, $data, $this->expiry($ttl)));
    }

    public function compareAndWrite(
        SessionId $id,
        ?string $expectedRevision,
        #[\SensitiveParameter] string $data,
        int $expiresAt,
    ): ?string {
        $path = $this->getPath($id);
        return $this->locked([$path], LOCK_EX, function () use ($path, $expectedRevision, $data, $expiresAt): ?string {
            if ($this->readRecord($path)?->revision !== $expectedRevision
                || $expiresAt <= $this->clock->now()->getTimestamp()) {
                return null;
            }
            return $this->publish($path, $data, $expiresAt, fn (): bool =>
                $this->canCommit($expiresAt, $expectedRevision === null ? null : $path)
            );
        });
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
        $old = $this->getPath($oldId);
        $new = $this->getPath($newId);
        if ($old === $new) {
            throw new StorageException('Session storage key collision.');
        }

        return $this->locked([$old, $new], LOCK_EX, function () use ($old, $new, $expectedRevision, $data, $expiresAt): ?string {
            if ($this->readRecord($old)?->revision !== $expectedRevision || $this->readRecord($new) !== null
                || $expiresAt <= $this->clock->now()->getTimestamp()) {
                return null;
            }
            // The new ID is not exposed until the entire operation succeeds.
            $revision = $this->publish($new, $data, $expiresAt, fn (): bool =>
                $this->canCommit($expiresAt, $expectedRevision === null ? null : $old)
            );
            if ($revision === null) {
                return null;
            }
            try {
                $this->delete($old);
            } catch (\Throwable $failure) {
                try {
                    $this->delete($new);
                } catch (\Throwable $cleanup) {
                    throw new StorageException('Session rotation failed and the unpublished record could not be removed.', previous: $failure);
                }
                throw $failure;
            }
            return $revision;
        });
    }

    public function destroy(SessionId $id): void
    {
        $path = $this->getPath($id);
        $this->locked([$path], LOCK_EX, fn () => $this->delete($path));
    }

    public function exists(SessionId $id): bool
    {
        $path = $this->getPath($id);
        return $this->locked([$path], LOCK_SH, fn (): bool => $this->liveStat($path) !== null);
    }

    public function gc(int $maxLifetime): int
    {
        if ($maxLifetime < 1) {
            throw new \InvalidArgumentException('GC lifetime must be positive.');
        }
        // This backend stores absolute expiry in mtime; maxLifetime is a
        // native-handler fallback, not a second TTL for already dated records.
        try {
            $entries = new \FilesystemIterator($this->savePath, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_FILEINFO);
        } catch (\UnexpectedValueException $failure) {
            throw StorageException::gcFailed($failure);
        }
        $count = 0;
        foreach ($entries as $_) {
            $name = $entries->getFilename();
            if (preg_match('/\A!componenta-session-tmp-([a-f0-9]{2})\z/D', $name, $matches) === 1) {
                // A live publisher owns this stripe exclusively. Once the
                // lock is acquired, any remaining staging file is abandoned.
                $path = $this->savePath . DIRECTORY_SEPARATOR . $name;
                $this->lockedStripes([$matches[1]], LOCK_EX, fn () => $this->delete($path), skipBusy: true);
                continue;
            }
            if (!str_starts_with($name, $this->prefix)) {
                continue;
            }
            $key = substr($name, strlen($this->prefix));
            if (preg_match('/\A~[a-f0-9]{64}\z/D', $key) !== 1) {
                continue;
            }
            $path = $this->savePath . DIRECTORY_SEPARATOR . $name;
            // Fast rejection is advisory only: an expired candidate must
            // be checked again under the same lock as writers.
            $stat = $this->stat($path);
            if ($stat === null || $stat['mtime'] > $this->clock->now()->getTimestamp()) {
                continue;
            }
            $count += $this->lockedStripes([$this->stripe($path)], LOCK_EX, function () use ($path): int {
                $stat = $this->stat($path);
                if ($stat === null || $stat['mtime'] > $this->clock->now()->getTimestamp()) {
                    return 0;
                }
                $this->delete($path);
                return 1;
            }, skipBusy: true) ?? 0;
        }
        return $count;
    }

    /** @return array<array-key, int>|null */
    private function stat(string $path): ?array
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false) {
            return null;
        }
        if (($stat['mode'] & 0170000) !== 0100000 || $stat['nlink'] !== 1) {
            return null;
        }
        return $stat;
    }

    /** @return array<array-key, int>|null */
    private function liveStat(string $path): ?array
    {
        $this->assertWritableDestination($path);
        $stat = $this->stat($path);
        return $stat !== null && $stat['mtime'] > $this->clock->now()->getTimestamp() ? $stat : null;
    }

    private function readRecord(string $path): ?SessionRecord
    {
        $stat = $this->liveStat($path);
        if ($stat === null) {
            return null;
        }

        try {
            $raw = FileReader::read($path, maxBytes: $this->maxPayloadBytes + self::MAX_OVERHEAD);
        } catch (\Throwable $failure) {
            throw new StorageException('Failed to read session data.', previous: $failure);
        }

        if (!str_starts_with($raw, self::MAGIC)) {
            // Legacy files store the raw payload and an absolute expiry in mtime.
            // The first versioned write migrates the file in place.
            $revision = 'legacy:' . hash('sha256', $stat['dev'] . ':' . $stat['ino'] . ':' . $stat['mtime'] . ':' . $raw);
            $this->assertPayloadSize($raw);
            return new SessionRecord($raw, $revision);
        }

        $offset = strlen(self::MAGIC);
        $revision = substr($raw, $offset, self::REVISION_BYTES);
        if (!RandomToken::matchesHex($revision, 16) || ($raw[$offset + self::REVISION_BYTES] ?? null) !== "\0") {
            throw new StorageException('Invalid versioned session record.');
        }
        $data = substr($raw, $offset + self::REVISION_BYTES + 1);
        $this->assertPayloadSize($data);
        return new SessionRecord($data, $revision);
    }

    /** @param (\Closure(): bool)|null $canPublish
     * @return ($canPublish is null ? string : string|null)
     */
    private function publish(
        string $path,
        #[\SensitiveParameter] string $data,
        int $expires,
        ?\Closure $canPublish = null,
    ): ?string {
        $this->assertPayloadSize($data);
        $this->assertWritableDestination($path);
        $revision = RandomToken::generateHex(16);
        // One reserved temporary name per lock stripe, never per client ID.
        // A later write or GC can clean a file left by a crashed process.
        $temporary = $this->savePath . DIRECTORY_SEPARATOR . '!componenta-session-tmp-' . $this->stripe($path);
        $this->delete($temporary);
        $created = false;
        try {
            FileWriter::create($temporary, [self::MAGIC . $revision . "\0", $data]);
            $created = true;
            if (!@touch($temporary, $expires) || ($this->stat($temporary)['mtime'] ?? null) !== $expires) {
                throw new StorageException('Failed to set session expiration.');
            }
            $this->assertWritableDestination($path);
            // A potentially slow staging write must not renew a record
            // that has expired while the stripe was exclusively held.
            if ($canPublish !== null && !$canPublish()) {
                $this->delete($temporary);
                return null;
            }
            // Payload, revision and expiry become visible together via rename.
            if (!@rename($temporary, $path)) {
                throw new StorageException('Failed to publish session file.');
            }
            clearstatcache(true, $path);
            return $revision;
        } catch (\Throwable $failure) {
            if ($created) {
                try {
                    $this->delete($temporary);
                } catch (\Throwable $cleanup) {
                    throw new StorageException('Session publication failed and temporary cleanup failed.', previous: $failure);
                }
            }
            throw $failure instanceof StorageException ? $failure : new StorageException('Failed to write session.', previous: $failure);
        }
    }

    private function canCommit(int $expiresAt, ?string $liveSource): bool
    {
        $source = $liveSource === null ? null : $this->stat($liveSource);
        $now = $this->clock->now()->getTimestamp();
        return $expiresAt > $now && ($liveSource === null || ($source !== null && $source['mtime'] > $now));
    }

    private function assertWritableDestination(string $path): void
    {
        clearstatcache(true, $path);
        if (@lstat($path) !== false && $this->stat($path) === null) {
            throw new StorageException('Session destination is not an unlinked regular file.');
        }
    }

    private function delete(string $path): void
    {
        clearstatcache(true, $path);
        if (@lstat($path) === false) {
            return;
        }
        if ($this->stat($path) === null || !@unlink($path)) {
            throw new StorageException('Failed to delete session file.');
        }
        clearstatcache(true, $path);
    }

    /**
     * @template T
     * @param list<string> $paths
     * @param 1|2 $mode
     * @param \Closure(): T $operation
     * @return T
     */
    private function locked(array $paths, int $mode, \Closure $operation): mixed
    {
        return $this->lockedStripes(array_map($this->stripe(...), $paths), $mode, $operation);
    }

    /**
     * @template T
     * @param list<string> $stripes
     * @param 1|2 $mode
     * @param \Closure(): T $operation
     * @return ($skipBusy is true ? T|null : T)
     */
    private function lockedStripes(array $stripes, int $mode, \Closure $operation, bool $skipBusy = false): mixed
    {
        $stripes = array_unique($stripes);
        sort($stripes, SORT_STRING);
        $handles = [];
        try {
            $deadline = Deadline::after($this->lockWaitMilliseconds * 1_000_000, $this->monotonicClock);
        } catch (\RuntimeException $failure) {
            throw new StorageException('Monotonic clock is unavailable for session locking.', 0, $failure);
        }
        try {
            foreach ($stripes as $stripe) {
                // Stable separate lock inodes survive atomic data-file replacement.
                $lock = $this->savePath . DIRECTORY_SEPARATOR . '!componenta-session-lock-' . $stripe;
                $this->assertWritableDestination($lock);
                $handle = @fopen($lock, DIRECTORY_SEPARATOR === '/' ? 'c+bn' : 'c+b');
                if ($handle === false) {
                    throw new StorageException('Failed to open session lock.');
                }
                $handles[] = $handle;
                $opened = fstat($handle);
                $named = $this->stat($lock);
                if ($opened === false || $named === null || $opened['dev'] !== $named['dev']
                    || $opened['ino'] !== $named['ino']) {
                    throw new StorageException('Failed to verify session lock.');
                }
                if (!$this->acquire($handle, $mode, $deadline, $skipBusy)) {
                    return null;
                }
                $named = $this->stat($lock);
                if ($named === null || $opened['dev'] !== $named['dev'] || $opened['ino'] !== $named['ino']) {
                    throw new StorageException('Session lock changed during acquisition.');
                }
            }
            return $operation();
        } finally {
            foreach (array_reverse($handles) as $handle) {
                fclose($handle);
            }
        }
    }

    /** @param resource $handle
     * @param 1|2 $mode
     */
    private function acquire($handle, int $mode, Deadline $deadline, bool $skipBusy): bool
    {
        while (true) {
            $wouldBlock = 0;
            if (@flock($handle, $mode | LOCK_NB, $wouldBlock)) {
                return true;
            }
            if ($wouldBlock !== 1) {
                throw new StorageException('Failed to acquire session lock.');
            }
            if ($skipBusy) {
                return false;
            }
            $remaining = $this->remainingLockTime($deadline);
            if ($remaining <= 0) {
                throw new StorageLockTimeoutException('Timed out waiting for session storage lock.');
            }
            // Small bounded delay; no wall-clock adjustment can extend the wait.
            try {
                $this->sleeper->sleepMicroseconds((int) max(1, min(1000, ceil($remaining / 1000))));
            } catch (\RuntimeException $failure) {
                throw new StorageException('Failed to wait for session storage lock.', 0, $failure);
            }
            if ($this->remainingLockTime($deadline) <= 0) {
                throw new StorageLockTimeoutException('Timed out waiting for session storage lock.');
            }
        }
    }

    private function remainingLockTime(Deadline $deadline): int|float
    {
        try {
            return $deadline->remainingNanoseconds();
        } catch (\RuntimeException $failure) {
            throw new StorageException('Monotonic clock is unavailable for session locking.', 0, $failure);
        }
    }

    private function stripe(string $path): string
    {
        return substr(hash('sha256', basename($path)), 0, 2);
    }

    private function assertPayloadSize(#[\SensitiveParameter] string $data): void
    {
        if (strlen($data) > $this->maxPayloadBytes) {
            throw new StorageException('Session payload exceeds the configured size limit.');
        }
    }

    private function expiry(int $ttl): int
    {
        $now = $this->clock->now()->getTimestamp();
        if ($ttl < 1 || $now > PHP_INT_MAX - $ttl) {
            throw new \InvalidArgumentException('Session TTL is outside the supported range.');
        }
        return $now + $ttl;
    }

    private function getPath(SessionId $id): string
    {
        // A directory listing must not disclose a bearer session identifier.
        $key = '~' . hash('sha256', $id->value);
        return $this->savePath . DIRECTORY_SEPARATOR . $this->prefix . $key;
    }
}
