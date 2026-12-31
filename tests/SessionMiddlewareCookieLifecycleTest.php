<?php

declare(strict_types=1);

namespace Componenta\Session\Tests;

use Componenta\Clock\FrozenClock;
use Componenta\Session\Middleware\SessionMiddleware;
use Componenta\Session\SessionConfig;
use Componenta\Session\SessionCookieOptions;
use Componenta\Session\SessionId;
use Componenta\Session\SessionManager;
use Componenta\Session\Storage\ArraySessionStorage;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class SessionMiddlewareCookieLifecycleTest extends TestCase
{
    private function handler(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $request->getAttribute(SessionMiddleware::REQUEST_ATTRIBUTE)->data->set('value', 'changed');
                return new Response();
            }
        };
    }

    public function testGuaranteedCollectionRemovesOnlyExpiredRecordsDuringARequest(): void
    {
        $clock = new FrozenClock('2030-01-01', 'UTC');
        $storage = new ArraySessionStorage($clock);
        $storage->write(new SessionId('expired'), 'old', 1);
        $storage->write(new SessionId('active'), 'live', 60);
        $clock->advance('+1 second');
        $manager = new SessionManager($storage, config: new SessionConfig(gcProbability: 100), clock: $clock);

        (new SessionMiddleware($manager))->process(new ServerRequest('GET', '/'), $this->handler());

        self::assertArrayNotHasKey('expired', $storage->all());
        self::assertSame('live', $storage->read(new SessionId('active')));
    }

    public function testExistingSessionIsSavedWithoutReissuingItsCookie(): void
    {
        $storage = new ArraySessionStorage();
        $manager = new SessionManager($storage, config: new SessionConfig(gcProbability: 0));
        $session = $manager->start();
        $manager->save($session);
        $middleware = new SessionMiddleware($manager, new SessionCookieOptions(lifetime: 60));
        $request = (new ServerRequest('GET', '/'))->withCookieParams(['__Host-id' => $session->id->value]);
        $response = $middleware->process($request, $this->handler());
        self::assertFalse($response->hasHeader('Set-Cookie'));
        self::assertSame('changed', $manager->start($session->id)->data->get('value'));
    }

    public function testRotationPublishesTheNewCredential(): void
    {
        $storage = new ArraySessionStorage();
        $manager = new SessionManager($storage, config: new SessionConfig(gcProbability: 0));
        $session = $manager->start();
        $manager->save($session);
        $old = $session->id;
        $middleware = new SessionMiddleware($manager);
        $request = (new ServerRequest('GET', '/'))->withCookieParams(['__Host-id' => $old->value]);
        $handler = new class ($manager) implements RequestHandlerInterface {
            public function __construct(private SessionManager $manager) {}
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->manager->regenerate($request->getAttribute(SessionMiddleware::REQUEST_ATTRIBUTE));
                return new Response();
            }
        };
        $header = $middleware->process($request, $handler)->getHeaderLine('Set-Cookie');
        self::assertMatchesRegularExpression('/\A__Host-id=[a-f0-9]{64};/', $header);
        self::assertStringNotContainsString($old->value, $header);
        self::assertFalse($storage->exists($old));
    }

    public function testCookieConflictDoesNotPersistAnUnpublishedSession(): void
    {
        $storage = new ArraySessionStorage();
        $manager = new SessionManager($storage, config: new SessionConfig(gcProbability: 0));
        $middleware = new SessionMiddleware($manager);
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return (new Response())->withHeader('Set-Cookie', '__Host-id=other; Path=/bad; Secure');
            }
        };
        try {
            $middleware->process(new ServerRequest('GET', '/'), $handler);
            self::fail('Conflicting scope accepted.');
        } catch (\InvalidArgumentException) {
            self::assertSame([], $storage->all());
        }
    }

    public function testDownstreamCannotReissueAnUnchangedCredential(): void
    {
        $storage = new ArraySessionStorage();
        $manager = new SessionManager($storage, config: new SessionConfig(gcProbability: 0));
        $session = $manager->start();
        $session->data->set('value', 'original');
        $manager->save($session);
        $request = (new ServerRequest('GET', '/'))->withCookieParams(['__Host-id' => $session->id->value]);
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $request->getAttribute(SessionMiddleware::REQUEST_ATTRIBUTE)->data->set('value', 'changed');
                return (new Response())->withHeader('Set-Cookie', '__Host-id=other; Path=/; Secure; HttpOnly');
            }
        };

        try {
            (new SessionMiddleware($manager))->process($request, $handler);
            self::fail('Downstream credential was accepted.');
        } catch (\InvalidArgumentException) {
            self::assertSame('original', $manager->start($session->id)->data->get('value'));
        }
    }

    public function testUnrelatedCookiesArePreservedWithoutReissuingCredential(): void
    {
        $storage = new ArraySessionStorage();
        $manager = new SessionManager($storage, config: new SessionConfig(gcProbability: 0));
        $session = $manager->start();
        $manager->save($session);
        $request = (new ServerRequest('GET', '/'))->withCookieParams(['__Host-id' => $session->id->value]);
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return (new Response())->withHeader('Set-Cookie', ['one=1; Path=/', 'two=2; Path=/']);
            }
        };
        $response = (new SessionMiddleware($manager))->process($request, $handler);
        self::assertSame(['one=1; Path=/', 'two=2; Path=/'], $response->getHeader('Set-Cookie'));
    }

    public function testNewSessionCannotBePublishedWhenHandlerStagesItsCookie(): void
    {
        $storage = new ArraySessionStorage();
        $manager = new SessionManager($storage, config: new SessionConfig(gcProbability: 0));
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return (new Response())->withHeader('Set-Cookie', '__Host-id=other; Path=/; Secure');
            }
        };

        try {
            (new SessionMiddleware($manager))->process(new ServerRequest('GET', '/'), $handler);
            self::fail('Downstream credential was accepted.');
        } catch (\InvalidArgumentException) {
            self::assertSame([], $storage->all());
        }
    }
}
