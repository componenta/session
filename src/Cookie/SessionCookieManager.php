<?php

declare(strict_types=1);

namespace Componenta\Session\Cookie;

use Componenta\Clock\Clock;
use Componenta\Http\Cookie\CookieHeaderLimits;
use Componenta\Http\Cookie\SetCookieHeaders;
use Componenta\Http\Cookie\Psr7\RequestCookies;
use Componenta\Http\Cookie\Psr7\ResponseCookies;
use Componenta\Http\Cookie\Psr7\ServerRequestCookies;
use Componenta\Session\SessionCookieOptions;
use Componenta\Session\SessionId;
use Componenta\Session\SessionIdGenerator;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class SessionCookieManager implements SessionCookieManagerInterface
{
    public function __construct(
        private readonly CookieHeaderLimits $limits = new CookieHeaderLimits(),
        private readonly int $maxIdBytes = SessionIdGenerator::MAX_BYTES * 2,
        private readonly bool $legacyFormEncodedValues = false,
        private readonly ClockInterface $clock = new Clock(),
    ) {
        if ($maxIdBytes < 1 || $maxIdBytes > SessionId::MAX_BYTES) {
            throw new \InvalidArgumentException('Session cookie ID limit is outside the supported range.');
        }
    }

    public function read(ServerRequestInterface $request, string $cookieName): ?SessionId
    {
        try {
            if ($this->legacyFormEncodedValues && $request->getHeader('Cookie') !== []) {
                $pair = RequestCookies::get($request, $cookieName, $this->limits);
                $value = $pair === null ? null : urldecode($pair->value);
            } else {
                $value = ServerRequestCookies::get($request, $cookieName, $this->limits);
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
            0 => $definition->create($id->value, expiresAt: $this->clock->now()->getTimestamp(), maxAge: 0),
            default => $definition->createForLifetime($id->value, $options->lifetime, $this->clock->now()->getTimestamp()),
        };

        return ResponseCookies::setExclusive($response, $cookie);
    }

    public function assertUnstaged(ResponseInterface $response, SessionCookieOptions $options): void
    {
        $fields = ResponseCookies::all($response);
        // Use the shared exclusive-scope classifier on a temporary list,
        // without modifying the actual response or parsing names independently.
        $probe = SetCookieHeaders::replaceExclusive($fields, $options->toCookieDefinition()->expire());
        if (count($probe) !== count($fields) + 1) {
            throw new \InvalidArgumentException('Session cookie is already staged by another response producer.');
        }
    }

    public function clear(
        ResponseInterface $response,
        SessionCookieOptions $options,
    ): ResponseInterface {
        return ResponseCookies::setExclusive($response, $options->toCookieDefinition()->expire());
    }

    private function validId(#[\SensitiveParameter] string $value): bool
    {
        return $value !== '' && strlen($value) <= $this->maxIdBytes
            && preg_match('/[\x00-\x1F\x7F]/', $value) === 0;
    }
}
