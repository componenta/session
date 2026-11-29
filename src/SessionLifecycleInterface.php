<?php

declare(strict_types=1);

namespace Componenta\Session;

/** Optional lifecycle information used by middleware to avoid reissuing a destroyed session. */
interface SessionLifecycleInterface extends SessionManagerInterface
{
    public function isDestroyed(SessionInterface $session): bool;
}
