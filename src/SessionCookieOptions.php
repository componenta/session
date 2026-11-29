<?php

declare(strict_types=1);

namespace Componenta\Session;

use Componenta\Http\Cookie\CookieDefinition;
use Componenta\Http\Cookie\SameSite as CookieSameSite;
use InvalidArgumentException;

readonly class SessionCookieOptions
{
    private CookieDefinition $definition;

    /**
     * @param non-empty-string $name Cookie name
     * @param int|null $lifetime Non-negative; Null = session cookie; zero = immediate expiry.
     */
    public function __construct(
        public string $name = 'Componenta_SESSID',
        public string $path = '/',
        public string $domain = '',
        public bool $secure = true,
        public bool $httpOnly = true,
        public SameSite $sameSite = SameSite::Lax,
        public ?int $lifetime = null,
    ) {
        if ($lifetime !== null && $lifetime < 0) {
            throw new InvalidArgumentException('Session cookie lifetime must be non-negative.');
        }

        $this->definition = new CookieDefinition(
            name: $this->name,
            path: $this->path === '' ? null : $this->path,
            domain: $this->domain === '' ? null : $this->domain,
            secure: $this->secure,
            httpOnly: $this->httpOnly,
            sameSite: CookieSameSite::from($this->sameSite->value),
        );
    }

    final public function toCookieDefinition(): CookieDefinition
    {
        return $this->definition;
    }
}
