<?php

declare(strict_types=1);

namespace Componenta\Session\Cookie;

use Componenta\Http\Cookie\Cookie;
use Componenta\Http\Cookie\CookieHeader;
use Componenta\Http\Cookie\SetCookieHeaders;
use Componenta\Session\SessionCookieOptions;
use Componenta\Session\SessionId;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class SessionCookieManager implements SessionCookieManagerInterface
{
    public function read(ServerRequestInterface $request, string $cookieName): ?SessionId
    {
        try {
            $value = CookieHeader::readValue(
                $request->getHeader('Cookie'),
                $request->getCookieParams(),
                $cookieName,
            );
        } catch (\InvalidArgumentException) {
            return null;
        }

        // Reject decoded control bytes before constructing an opaque ID.
        if ($value === null || $value === '' || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            return null;
        }

        return new SessionId($value);
    }

    public function write(
        ResponseInterface $response,
        SessionId $id,
        SessionCookieOptions $options,
    ): ResponseInterface {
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

    private function replaceCookie(ResponseInterface $response, Cookie $cookie): ResponseInterface
    {
        return $response->withHeader(
            'Set-Cookie',
            SetCookieHeaders::replace($response->getHeader('Set-Cookie'), $cookie),
        );
    }
}
