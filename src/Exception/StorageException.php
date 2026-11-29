<?php

declare(strict_types=1);

namespace Componenta\Session\Exception;

use Componenta\Session\SessionId;

class StorageException extends SessionException
{
    public static function readFailed(#[\SensitiveParameter] SessionId $id, ?\Throwable $previous = null): self
    {
        return new self('Failed to read session.', 0, $previous);
    }

    public static function writeFailed(#[\SensitiveParameter] SessionId $id, ?\Throwable $previous = null): self
    {
        return new self('Failed to write session.', 0, $previous);
    }

    public static function destroyFailed(#[\SensitiveParameter] SessionId $id, ?\Throwable $previous = null): self
    {
        return new self('Failed to destroy session.', 0, $previous);
    }

    public static function gcFailed(?\Throwable $previous = null): self
    {
        return new self('Failed to perform garbage collection', 0, $previous);
    }
}
