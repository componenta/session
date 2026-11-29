<?php

declare(strict_types=1);

namespace Componenta\Session\Cookie;

use Componenta\Http\Cookie\Cookie;
use Componenta\Http\Cookie\CookieHeader;
use Componenta\Http\Cookie\CookieHeaderLimits;
use Componenta\Http\Cookie\SetCookieHeaders;
use Componenta\Session\SessionCookieOptions;
use Componenta\Session\SessionId;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class SessionCookieManager implements SessionCookieManagerInterface
{
    public function __construct(
        private readonly CookieHeaderLimits $limits = new CookieHeaderLimits(),
        private readonly int $maxIdBytes = 512,
        private readonly bool $legacyFormEncodedValues = false,
    ) {
        if ($maxIdBytes < 1) {
            throw new \InvalidArgumentException('Session cookie ID limit must be positive.');
        }
    }

    public function read(ServerRequestInterface $request, string $cookieName): ?SessionId
    {
        try {
            $headers = $request->getHeader('Cookie');
            if ($this->legacyFormEncodedValues && $headers !== []) {
                $pair = CookieHeader::uniqueFromHeaders($headers, $cookieName, $this->limits);
                $value = $pair === null ? null : urldecode($pair->value);
            } else {
                $value = CookieHeader::readValue($headers, $request->getCookieParams(), $cookieName, $this->limits);
            }
        } catch (\InvalidArgumentException) {
            return null;
        }

        // Reject decoded control bytes before constructing an opaque ID.
        if ($value === null || !$this->validId($value)) {
            return null;
        }

        return new SessionId($value);
    }

    public function write(
        ResponseInterface $response,
        SessionId $id,
        SessionCookieOptions $options,
    ): ResponseInterface {
        if (!$this->validId($id->value)) {
            throw new \InvalidArgumentException('Invalid session cookie identifier.');
        }
        $definition = $options->toCookieDefinition();
        $cookie = match ($options->lifetime) {
            null => $definition->create($id->value),
            0 => $definition->create($id->value, expiresAt: time(), maxAge: 0),
            default => $definition->createForLifetime($id->value, $options->lifetime, time()),
        };

        return $this->replaceCookie($response, $cookie);
    }

    public function clear(
        ResponseInterface $response,
        SessionCookieOptions $options,
    ): ResponseInterface {
        return $this->replaceCookie($response, $options->toCookieDefinition()->expire());
    }

    private function validId(#[\SensitiveParameter] string $value): bool
    {
        return $value !== '' && strlen($value) <= $this->maxIdBytes
            && preg_match('/[\x00-\x1F\x7F]/', $value) === 0;
    }

    private function replaceCookie(ResponseInterface $response, Cookie $cookie): ResponseInterface
    {
        return $response->withHeader(
            'Set-Cookie',
            SetCookieHeaders::replace($response->getHeader('Set-Cookie'), $cookie),
        );
    }
}
