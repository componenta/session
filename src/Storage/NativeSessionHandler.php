<?php

declare(strict_types=1);

namespace Componenta\Session\Storage;

use Componenta\Session\Exception\StorageException;
use Componenta\Session\SessionId;

/**
 * Raw bridge to a PHP handler that supports direct open/read/write/close calls.
 * Not a versioned or TTL-enforcing SessionStorageInterface implementation.
 */
final class NativeSessionHandler
{
    private bool $busy = false;
    private bool $unusable = false;

    public function __construct(
        private readonly \SessionHandlerInterface $handler,
        private readonly string $savePath = '',
        private readonly string $sessionName = 'PHPSESSID',
    ) {}

    public function read(SessionId $id): ?string
    {
        return $this->usingHandler(function () use ($id): ?string {
            $data = $this->handler->read($id->value);
            if ($data === false) {
                throw StorageException::readFailed($id);
            }
            return $data === '' ? null : $data;
        });
    }

    public function write(SessionId $id, #[\SensitiveParameter] string $data): void
    {
        $this->usingHandler(function () use ($id, $data): void {
            if (!$this->handler->write($id->value, $data)) {
                throw StorageException::writeFailed($id);
            }
        });
    }

    public function destroy(SessionId $id): void
    {
        $this->usingHandler(function () use ($id): void {
            if (!$this->handler->destroy($id->value)) {
                throw StorageException::destroyFailed($id);
            }
        });
    }

    public function exists(SessionId $id): bool
    {
        return $this->read($id) !== null;
    }

    public function gc(int $maxLifetime): int
    {
        if ($maxLifetime < 1) {
            throw new \InvalidArgumentException('GC lifetime must be positive.');
        }
        return $this->usingHandler(function () use ($maxLifetime): int {
            $count = $this->handler->gc($maxLifetime);
            if (!is_int($count) || $count < 0) {
                throw StorageException::gcFailed();
            }
            return $count;
        });
    }

    /** @template T
     * @param \Closure(): T $operation
     * @return T
     */
    private function usingHandler(\Closure $operation): mixed
    {
        if ($this->unusable) {
            throw new StorageException('Native session handler cannot be reused after a failed close.');
        }
        if ($this->busy) {
            throw new StorageException('Native session handler is already in use.');
        }
        $this->busy = true;
        try {
            if (!$this->handler->open($this->savePath, $this->sessionName)) {
                throw new StorageException('Failed to open native session handler.');
            }
            $failure = null;
            try {
                return $operation();
            } catch (\Throwable $error) {
                $failure = $error;
                throw $error;
            } finally {
                try {
                    if (!$this->handler->close()) {
                        throw new StorageException('Failed to close native session handler.');
                    }
                } catch (\Throwable $cleanup) {
                    $this->unusable = true;
                    if ($failure !== null) {
                        throw new StorageException('Native session operation and close both failed.', previous: $failure);
                    }
                    throw new StorageException('Failed to close native session handler.', previous: $cleanup);
                }
            }
        } catch (\Throwable $failure) {
            throw $failure instanceof StorageException
                ? $failure : new StorageException('Native session operation failed.', previous: $failure);
        } finally {
            $this->busy = false;
        }
    }

    private function __clone() {}
}
