<?php

declare(strict_types=1);

namespace Componenta\Session\Tests;

use Componenta\Clock\FrozenClock;
use Componenta\Http\Cookie\CookieHeaderLimits;
use Componenta\Session\Cookie\SessionCookieManager;
use Componenta\Http\Cookie\SameSite;
use Componenta\Session\SessionCookieOptions;
use Componenta\Session\SessionId;
use InvalidArgumentException;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SessionCookieManagerTest extends TestCase
{
    public function testDefinitionIsValidatedOnceAndReused(): void
    {
        $options = new SessionCookieOptions(name: 'sid', domain: '.EXAMPLE.COM');
        self::assertSame($options->toCookieDefinition(), $options->toCookieDefinition());
        self::assertSame('example.com', $options->toCookieDefinition()->domain);
    }

    public function testUsesTheSharedCookieSameSiteContract(): void
    {
        $options = new SessionCookieOptions(sameSite: SameSite::Strict);
        self::assertSame(SameSite::Strict, $options->sameSite);
        self::assertSame(SameSite::Strict, $options->toCookieDefinition()->sameSite);
        $header = (new SessionCookieManager())->write(new Response(), new SessionId('abc'), $options)->getHeaderLine('Set-Cookie');
        self::assertContains('SameSite=Strict', explode('; ', $header));
    }

    public function testWritesDomainAndPreservesUnrelatedCookie(): void
    {
        $manager = new SessionCookieManager();
        $options = new SessionCookieOptions(name: 'sid', domain: '.Example.COM', lifetime: 60);
        $response = new Response(headers: [
            'Set-Cookie' => [
                'sid=old; Domain=example.com; Path=/',
                'other=x; Path=/',
            ],
        ]);

        $headers = $manager->write($response, new SessionId('a+b c'), $options)->getHeader('Set-Cookie');
        self::assertCount(2, $headers);
        self::assertSame('other=x; Path=/', $headers[0]);
        self::assertStringStartsWith('sid=a%2Bb%20c;', $headers[1]);
        self::assertStringContainsString('Domain=example.com', $headers[1]);
        self::assertStringNotContainsString('Entity=', $headers[1]);
        self::assertStringContainsString('Max-Age=60', $headers[1]);
    }

    public function testClearsWithOriginalScopeAndExplicitExpiry(): void
    {
        $manager = new SessionCookieManager();
        $options = new SessionCookieOptions(name: '__Host-sid');
        $response = $manager->write(new Response(), new SessionId('abc'), $options);
        $headers = $manager->clear($response, $options)->getHeader('Set-Cookie');
        self::assertSame([
            '__Host-sid=; Path=/; SameSite=Lax; Secure; HttpOnly; Expires=Thu, 01 Jan 1970 00:00:00 GMT; Max-Age=0',
        ], $headers);
    }

    public function testBothInclusiveIdLengthLimitsAllowReadingAnExactFit(): void
    {
        foreach ([1, SessionId::MAX_BYTES] as $limit) {
            $value = str_repeat('a', $limit);
            $manager = new SessionCookieManager(maxIdBytes: $limit);
            $request = (new ServerRequest('GET', '/'))->withCookieParams(['sid' => $value]);
            self::assertSame($value, $manager->read($request, 'sid')?->value);
        }
    }

    public function testReadsPsrCookieParamsWithoutDecodingTwice(): void
    {
        $request = (new ServerRequest('GET', '/'))->withCookieParams(['sid' => 'a+b c']);
        self::assertSame('a+b c', (new SessionCookieManager())->read($request, 'sid')?->value);
    }

    public function testOmittedScopeAndZeroLifetime(): void
    {
        $manager = new SessionCookieManager();
        $response = $manager->write(new Response(), new SessionId('abc'), new SessionCookieOptions(
            name: 'sid',
            path: '',
            domain: '',
            lifetime: 0,
        ));
        $header = $response->getHeaderLine('Set-Cookie');
        self::assertStringNotContainsString('Path=', $header);
        self::assertStringNotContainsString('Domain=', $header);
        self::assertStringContainsString('Max-Age=0', $header);
    }

    #[DataProvider('invalidOptions')]
    public function testRejectsInvalidOptions(string $name, string $path, string $domain, bool $secure, SameSite $sameSite, ?int $lifetime): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SessionCookieOptions(name: $name, path: $path, domain: $domain, secure: $secure, sameSite: $sameSite, lifetime: $lifetime);
    }

    public static function invalidOptions(): iterable
    {
        yield ['bad;name', '/', '', true, SameSite::Lax, null];
        yield ['sid', "/\r\nX: x", '', true, SameSite::Lax, null];
        yield ['__Host-sid', '/', 'example.com', true, SameSite::Lax, null];
        yield ['sid', '/', '', false, SameSite::None, null];
        yield ['sid', '/', '', true, SameSite::Lax, -1];
    }

    public static function invalidIdLimits(): iterable
    {
        yield 'empty identifier' => [0];
        yield 'larger than the session ID contract' => [SessionId::MAX_BYTES + 1];
    }

    #[DataProvider('invalidIdLimits')]
    public function testRejectsUnsupportedCookieIdLimits(int $limit): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SessionCookieManager(maxIdBytes: $limit);
    }

    public function testCookieLimitAppliesToDecodedBytesAndPreservesLiteralPlus(): void
    {
        $manager = new SessionCookieManager(maxIdBytes: 4);
        $request = (new ServerRequest('GET', '/'))->withHeader('Cookie', 'sid=a+b');
        self::assertSame('a+b', $manager->read($request, 'sid')?->value);
        self::assertSame('a+b ', $manager->read($request->withHeader('Cookie', 'sid=a%2Bb%20'), 'sid')?->value);
        self::assertNull($manager->read($request->withHeader('Cookie', 'sid=12345'), 'sid'));
        $this->expectException(InvalidArgumentException::class);
        $manager->write(new Response(), new SessionId('12345'), new SessionCookieOptions(name: 'sid'));
    }

    public function testDefaultCookieLimitFitsOneMaximumLengthGeneratedId(): void
    {
        $manager = new SessionCookieManager();
        $request = new ServerRequest('GET', '/');
        $maximum = str_repeat('a', 512);
        self::assertSame($maximum, $manager->read($request->withCookieParams(['sid' => $maximum]), 'sid')?->value);
        self::assertNull($manager->read($request->withCookieParams(['sid' => $maximum . 'b']), 'sid'));
    }

    public function testCookieManagerUsesClockWithCustomLimits(): void
    {
        $clock = new FrozenClock('2030-01-01T00:00:00Z', 'UTC');
        $manager = new SessionCookieManager(new CookieHeaderLimits(maxBytes: 16), 4, $clock);
        $response = $manager->write(new Response(), new SessionId('a+b '), new SessionCookieOptions(name: 'sid', lifetime: 60));

        self::assertStringStartsWith('sid=a%2Bb%20;', $response->getHeaderLine('Set-Cookie'));
        self::assertStringContainsString('Expires=Tue, 01 Jan 2030 00:01:00 GMT', $response->getHeaderLine('Set-Cookie'));
    }

    public function testReadsRawCookieOnceAndRejectsDuplicateFields(): void
    {
        $manager = new SessionCookieManager();
        $request = (new ServerRequest('GET', '/'))
            ->withCookieParams(['sid' => 'stale'])
            ->withHeader('Cookie', ['other=x', 'sid=a%252Bb%2B']);
        self::assertSame('a%2Bb+', $manager->read($request, 'sid')?->value);
        self::assertNull($manager->read($request->withAddedHeader('Cookie', 'sid=duplicate'), 'sid'));
        self::assertNull($manager->read($request->withHeader('Cookie', 'sid=%00'), 'sid'));
        self::assertNull($manager->read($request->withHeader('Cookie', 'sid='), 'sid'));
        self::assertNull($manager->read($request->withHeader('Cookie', 'sid=a%7Fb'), 'sid'));
        self::assertNull($manager->read($request->withHeader('Cookie', 'other=x'), 'sid'));
    }

    public function testWireLimitsAreEnforcedWithoutFallingBackToParsedCredentials(): void
    {
        $manager = new SessionCookieManager(new CookieHeaderLimits(maxBytes: 5, maxPairs: 1, maxFields: 1));
        $request = (new ServerRequest('GET', '/'))->withCookieParams(['sid' => 'stale']);

        self::assertSame('x', $manager->read($request->withHeader('Cookie', 'sid=x'), 'sid')?->value);
        self::assertNull($manager->read($request->withHeader('Cookie', 'sid=xy'), 'sid'));
        self::assertNull($manager->read($request->withHeader('Cookie', ['sid=x', '']), 'sid'));
        self::assertNull($manager->read($request->withHeader('Cookie', ''), 'sid'));
        self::assertSame('stale', $manager->read($request, 'sid')?->value);
    }

    public function testDefaultCookieIsHostOnlyAndHttpOnly(): void
    {
        $options = new SessionCookieOptions();
        self::assertSame('__Host-id', $options->name);
        $header = (new SessionCookieManager())->write(new Response(), new SessionId('abc'), $options)
            ->getHeaderLine('Set-Cookie');
        self::assertStringContainsString('__Host-id=abc', $header);
        self::assertStringContainsString('Path=/', $header);
        self::assertStringContainsString('Secure', $header);
        self::assertStringContainsString('HttpOnly', $header);
        self::assertStringNotContainsString('Domain=', $header);
    }

    public function testConflictingSessionCookieScopeIsRejected(): void
    {
        $manager = new SessionCookieManager();
        $options = new SessionCookieOptions(name: 'sid');
        $response = (new Response())->withHeader('Set-Cookie', 'sid=old; Path=/other; Secure');
        $this->expectException(InvalidArgumentException::class);
        $manager->write($response, new SessionId('abc'), $options);
    }

    public function testConflictingScopeIsAlsoRejectedWhenClearing(): void
    {
        $manager = new SessionCookieManager();
        $response = (new Response())->withHeader('Set-Cookie', 'sid=old; Path=/other; Secure');
        $this->expectException(InvalidArgumentException::class);
        $manager->clear($response, new SessionCookieOptions(name: 'sid'));
    }
}
