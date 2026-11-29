<?php

declare(strict_types=1);

namespace Componenta\Session\Storage;

use Componenta\Session\Exception\StorageException;
use Componenta\Session\SessionId;

final readonly class FileSessionStorage implements SessionStorageInterface
{
    public function __construct(
        private string $savePath,
        private string $prefix = 'sess_',
    ) {
        if (preg_match('/\A[A-Za-z0-9_-]{1,64}\z/D', $prefix) !== 1) {
            throw new \InvalidArgumentException('Invalid session file prefix.');
        }
        if (!is_dir($this->savePath)) {
            if (!mkdir($this->savePath, 0700, true) && !is_dir($this->savePath)) {
                throw new StorageException("Failed to create session save path: {$this->savePath}");
            }
        }
    }

    public function read(SessionId $id): ?string
    {
        $path = $this->getPath($id);

        if (!$this->isLive($path)) {
            return null;
        }

        $data = file_get_contents($path);

        if ($data === false) {
            throw StorageException::readFailed($id);
        }

        return $data;
    }

    public function write(SessionId $id, string $data, int $ttl): void
    {
        $path = $this->getPath($id);

        $now = time();
        if ($ttl < 1 || $ttl > PHP_INT_MAX - $now) {
            throw new \InvalidArgumentException('Session TTL is outside the supported range.');
        }
        if (is_link($path) || (file_exists($path) && !is_file($path))
            || file_put_contents($path, $data, LOCK_EX) === false) {
            throw StorageException::writeFailed($id);
        }

        if (!touch($path, $now + $ttl)) {
            throw StorageException::writeFailed($id);
        }
        clearstatcache(true, $path);
    }

    public function destroy(SessionId $id): void
    {
        $path = $this->getPath($id);

        if (is_link($path) || (file_exists($path) && (!is_file($path) || !unlink($path)))) {
            throw StorageException::destroyFailed($id);
        }
    }

    public function exists(SessionId $id): bool
    {
        $path = $this->getPath($id);

        return $this->isLive($path);
    }

    public function gc(int $maxLifetime): int
    {
        $count = 0;
        $now = time();
        $pattern = $this->savePath . DIRECTORY_SEPARATOR . $this->prefix . '*';

        foreach (glob($pattern) ?: [] as $file) {
            if (is_link($file) || !is_file($file)) {
                continue;
            }

            $mtime = filemtime($file);

            if ($mtime !== false && $mtime <= $now) {
                if (unlink($file)) {
                    $count++;
                }
            }
        }

        return $count;
    }

    private function isLive(string $path): bool
    {
        clearstatcache(true, $path);
        if (is_link($path) || !is_file($path)) {
            return false;
        }

        $mtime = filemtime($path);

        return $mtime !== false && $mtime > time();
    }

    private function getPath(SessionId $id): string
    {
        // Preserve the filenames of existing standard lower-case IDs. Other
        // opaque identifiers get a bounded, disjoint filesystem-safe key.
        $key = preg_match('/\A[a-z0-9_-]{1,128}\z/D', $id->value) === 1
            ? $id->value
            : '~' . hash('sha256', $id->value);

        return $this->savePath . DIRECTORY_SEPARATOR . $this->prefix . $key;
    }
}
