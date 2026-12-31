<?php

declare(strict_types=1);

namespace Componenta\Session\Tests;

use Componenta\Clock\FrozenClock;
use Componenta\Session\Exception\SessionConflictException;
use Componenta\Session\Exception\SessionException;
use Componenta\Session\Middleware\SessionMiddleware;
use Componenta\Session\Serializer\JsonSerializer;
use Componenta\Session\Session;
use Componenta\Session\SessionConfig;
use Componenta\Session\SessionData;
use Componenta\Session\SessionId;
use Componenta\Session\SessionIdGeneratorInterface;
use Componenta\Session\SessionManager;
use Componenta\Session\SessionMetadata;
use Componenta\Session\Storage\ArraySessionStorage;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class SessionAuditRegressionTest extends TestCase
{
    public function testAbsoluteLifetimeCannotBeExtendedBySaveOrRotation(): void
    {
        $clock = new FrozenClock('2030-01-01T00:00:00Z', 'UTC');
        $storage = new ArraySessionStorage($clock);
        $manager = new SessionManager($storage, config: new SessionConfig(ttl: 20, absoluteLifetime: 30), clock: $clock);
        $session = $manager->start();
        $manager->save($session);
        $clock->advance('+15 seconds');
        $session = $manager->start($session->id);
        $manager->regenerate($session);
        $id = $session->id;
        $clock->advance('+14 seconds');
        $manager->save($session);
        self::assertTrue($storage->exists($id));
        $clock->advance('+1 second');
        self::assertFalse($storage->exists($id));
        self::assertFalse($id->equals($manager->start($id)->id));
        $this->expectException(SessionConflictException::class);
        $manager->save($session);
    }

    public function testStoredActivityCannotPrecedeSessionCreation(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        SessionMetadata::fromArray(['created_at' => 101, 'last_used_at' => 100]);
    }

    public function testCorruptMetadataDoesNotStartANewLifetime(): void
    {
        $storage = new ArraySessionStorage();
        $id = new SessionId('existing');
        $storage->write($id, (new JsonSerializer())->serialize([
            '_meta' => [], '_data' => ['_attributes' => [], '_flash' => []],
        ]), 60);
        $this->expectException(SessionException::class);
        (new SessionManager($storage))->start($id);
    }

    public function testIncompleteStoredRecordIsReportedWithoutOverwritingIt(): void
    {
        $storage = new ArraySessionStorage();
        $id = new SessionId('existing');
        $raw = '{"_meta":{"created_at":100,"last_used_at":100}}';
        $storage->write($id, $raw, 60);

        try {
            (new SessionManager($storage))->start($id);
            self::fail('An incomplete session record was accepted.');
        } catch (SessionException $failure) {
            self::assertInstanceOf(\UnexpectedValueException::class, $failure->getPrevious());
            self::assertSame($raw, $storage->read($id));
        }
    }

    public function testForeignSessionCannotDeleteExistingRecord(): void
    {
        $storage = new ArraySessionStorage();
        $first = new SessionManager($storage);
        $session = $first->start();
        $first->save($session);
        try {
            (new SessionManager($storage))->destroy(new Session($session->id));
            self::fail('Foreign session was accepted.');
        } catch (SessionConflictException) {
            self::assertTrue($storage->exists($session->id));
        }
    }

    public function testDestroyingAnUnpublishedSessionClearsItAndPreventsPublication(): void
    {
        $storage = new ArraySessionStorage();
        $manager = new SessionManager($storage);
        $session = $manager->start();
        $session->data->set('name', 'example');
        $manager->destroy($session);
        self::assertFalse($session->data->has('name'));
        $manager->destroy($session);
        $manager->save($session);
        self::assertTrue($manager->isDestroyed($session));
        self::assertFalse($storage->exists($session->id));
    }

    public function testDestroyUnpublishedSessionDoesNotDeleteOtherRecord(): void
    {
        $storage = new ArraySessionStorage();
        $manager = new SessionManager($storage);
        $session = $manager->start();
        $storage->write($session->id, 'other', 60);
        $manager->destroy($session);
        $manager->save($session);
        self::assertSame('other', $storage->read($session->id));
    }

    public function testGeneratorCannotAdoptAnUnknownClientIdentifier(): void
    {
        $id = new SessionId('client');
        $generator = new class ($id) implements SessionIdGeneratorInterface {
            public function __construct(private SessionId $id) {}
            public function generate(): SessionId { return $this->id; }
        };
        $manager = new SessionManager(new ArraySessionStorage(), idGenerator: $generator);
        $this->expectException(SessionConflictException::class);
        $manager->start($id);
    }

    public function testMiddlewareOverridesPublicCachePolicy(): void
    {
        $manager = new SessionManager(new ArraySessionStorage(), config: new SessionConfig(gcProbability: 0));
        $middleware = new SessionMiddleware($manager);
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(headers: ['Cache-Control' => 'public, max-age=3600']);
            }
        };
        $response = $middleware->process(new ServerRequest('GET', '/'), $handler);
        self::assertSame('no-store, private', $response->getHeaderLine('Cache-Control'));
        self::assertNotSame('', $response->getHeaderLine('Set-Cookie'));
    }

    public function testIntegerOverflowLeavesOriginalValueUntouched(): void
    {
        $data = new SessionData(['max' => PHP_INT_MAX, 'min' => PHP_INT_MIN]);
        foreach (['max', 'min'] as $key) {
            try {
                $key === 'max' ? $data->increment($key) : $data->decrement($key);
                self::fail('Overflow was accepted.');
            } catch (\OverflowException) {
                self::assertSame($key === 'max' ? PHP_INT_MAX : PHP_INT_MIN, $data->getInt($key));
            }
        }
        self::assertSame(0, $data->decrement('min', PHP_INT_MIN));
    }

    public function testInvalidFlashPayloadIsRejectedOnHydration(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        SessionData::fromArray(['_attributes' => [], '_flash' => ['notice' => [123]]]);
    }

    public function testStoredTimestampsRoundTripWithoutAnInjectedTime(): void
    {
        $timestamps = ['created_at' => 100, 'last_used_at' => 120];
        $metadata = SessionMetadata::fromArray($timestamps);
        $metadata->touch(new \DateTimeImmutable('@110'));
        self::assertSame($timestamps, $metadata->toArray());

        $this->expectException(\InvalidArgumentException::class);
        SessionMetadata::fromArray(['created_at' => 100]);
    }

    public function testShorterAbsoluteLifetimeAppliesEvenAfterRecentActivity(): void
    {
        $clock = new FrozenClock('2030-01-01T00:00:00Z', 'UTC');
        $storage = new ArraySessionStorage($clock);
        $original = new SessionManager($storage, clock: $clock);
        $session = $original->start();
        $clock->advance('+19 seconds');
        $original->save($session);
        $clock->advance('+1 second');

        $config = new SessionConfig(absoluteLifetime: 20);
        $stricter = new SessionManager($storage, config: $config, clock: $clock);
        self::assertTrue($storage->exists($session->id));
        self::assertFalse($session->id->equals($stricter->start($session->id)->id));
        self::assertTrue($storage->exists($session->id));
    }

    public function testReducedIdleLifetimeRejectsPreviouslyLongerLivedRecord(): void
    {
        $clock = new FrozenClock('2030-01-01T00:00:00Z', 'UTC');
        $storage = new ArraySessionStorage($clock);
        $original = new SessionManager($storage, config: new SessionConfig(ttl: 100), clock: $clock);
        $session = $original->start();
        $original->save($session);
        $clock->advance('+20 seconds');
        $stricter = new SessionManager($storage, config: new SessionConfig(ttl: 20), clock: $clock);
        self::assertTrue($storage->exists($session->id));
        self::assertFalse($session->id->equals($stricter->start($session->id)->id));
    }

    public function testSaveAndRotationRefreshTheLiveSessionActivity(): void
    {
        $clock = new FrozenClock('2030-01-01T00:00:00Z', 'UTC');
        $manager = new SessionManager(new ArraySessionStorage($clock), clock: $clock);
        $session = $manager->start();
        $created = $session->metadata->createdAt;

        $clock->advance('+1 minute');
        $manager->save($session);
        self::assertEquals($clock->now(), $session->metadata->lastUsedAt);

        $clock->advance('+1 minute');
        $manager->regenerate($session);
        self::assertEquals($clock->now(), $session->metadata->lastUsedAt);
        self::assertEquals($created, $session->metadata->createdAt);
    }

    public function testSuccessfulSavePersistsLatestActivityTimestamp(): void
    {
        $clock = new FrozenClock('2030-01-01T00:00:00Z', 'UTC');
        $storage = new ArraySessionStorage($clock);
        $manager = new SessionManager($storage, config: new SessionConfig(ttl: 20), clock: $clock);
        $session = $manager->start();
        $clock->advance('+15 seconds');
        $manager->save($session);
        $clock->advance('+15 seconds');
        self::assertTrue($session->id->equals($manager->start($session->id)->id));
    }

    public function testStoredFutureTimestampsAreNotAcceptedAsAValidSession(): void
    {
        $clock = new FrozenClock('2030-01-01T00:00:00Z', 'UTC');
        $storage = new ArraySessionStorage($clock);
        $manager = new SessionManager($storage, clock: $clock);
        $serializer = new JsonSerializer();
        $now = $clock->now()->getTimestamp();

        foreach ([[$now + 10, $now + 10], [$now - 10, $now + 10]] as [$created, $lastUsed]) {
            $id = new SessionId('future');
            $payload = $serializer->serialize([
                '_meta' => ['created_at' => $created, 'last_used_at' => $lastUsed],
                '_data' => ['_attributes' => ['user' => 'existing'], '_flash' => []],
            ]);
            $storage->write($id, $payload, 60);
            $revision = $storage->readVersioned($id)?->revision;
            try {
                $manager->start($id);
                self::fail('Future session timestamps were accepted.');
            } catch (SessionException $error) {
                self::assertStringContainsString('current time', $error->getMessage());
                self::assertSame($revision, $storage->readVersioned($id)?->revision);
                self::assertSame($payload, $storage->read($id));
            }
        }
    }

    public function testFutureActivityCannotBeCommittedOrRotated(): void
    {
        $clock = new FrozenClock('2030-01-01T00:00:00Z', 'UTC');
        $storage = new ArraySessionStorage($clock);
        $manager = new SessionManager($storage, clock: $clock);
        $session = $manager->start();
        $manager->save($session);
        $id = $session->id;
        $before = $storage->readVersioned($id);
        $session->metadata->touch($clock->now()->modify('+10 seconds'));
        foreach ([
            fn () => $manager->save($session),
            fn () => $manager->regenerate($session),
        ] as $operation) {
            try {
                $operation();
                self::fail('Future session activity was committed.');
            } catch (SessionException $error) {
                self::assertInstanceOf(\UnexpectedValueException::class, $error->getPrevious());
                self::assertSame($before?->revision, $storage->readVersioned($id)?->revision);
                self::assertSame($before?->data, $storage->read($id));
                self::assertSame($id, $session->id);
                self::assertCount(1, $storage->all());
            }
        }
    }
}
