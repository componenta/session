<?php

declare(strict_types=1);

namespace Componenta\Session\Exception;

/** The session no longer has the expected revision, or a new ID is occupied. */
final class SessionConflictException extends SessionException {}
