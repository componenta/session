<?php

declare(strict_types=1);

namespace Componenta\Session\Exception;

/** A storage lock could not be acquired within its configured wait budget. */
final class StorageLockTimeoutException extends StorageException {}
