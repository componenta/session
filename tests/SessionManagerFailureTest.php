<?php

declare(strict_types=1);

namespace Componenta\Session\Tests;

use Componenta\Clock\FrozenClock;
use Componenta\Session\Exception\SessionConflictException;
use Componenta\Session\Exception\SessionException;
use Componenta\Session\Serializer\JsonSerializer;
use Componenta\Session\Serializer\SessionSerializerInterface;
use Componenta\Session\Session;
use Componenta\Session\SessionConfig;
use Componenta\Session\SessionManager;
use Componenta\Session\Storage\ArraySessionStorage;
use PHPUnit\Framework\TestCase;

final class SessionManagerFailureTest extends TestCase
{
    public function testManagerExposesTheDefaultLifetimesAndCollectionPolicy(): void
    {
        $config = (new SessionManager(new ArraySessionStorage()))->getConfig();

        self::assertSame(3600, $config->ttl);
        self::assertSame(86400, $config->absoluteLifetime);
        self::assertSame(3600, $config->gcMaxLifetime);
        self::assertSame(1, $config->gcProbability);
    }

    public function testOneSecondLifetimesExpireExactlyAtTheDeadline(): void
    {
        $clock = new FrozenClock('2030-01-01', 'UTC');
        $config = new SessionConfig(ttl: 1, gcMaxLifetime: 1, absoluteLifetime: 1);
        $manager = new SessionManager(new ArraySessionStorage($clock), config: $config, clock: $clock);
        $session = $manager->start();
        $manager->save($session);

        $clock->advance('+1 second');

        self::assertSame(1, $manager->gc());
        self::assertFalse($session->id->equals($manager->start($session->id)->id));
    }

    public function testFailedSerializationDoesNotPublishAndAllowsCorrectedSave(): void
    {
        $clock = new FrozenClock('2030-01-01', 'UTC');
        $storage = new ArraySessionStorage($clock);
        $manager = new SessionManager($storage, clock: $clock);
        $session = $manager->start();
        $session->data->set('value', 'original');
        $manager->save($session);
        $record = $storage->readVersioned($session->id);

        $session->data->set('value', new \stdClass());
        $clock->advance('+1 second');
        try {
            $manager->save($session);
            self::fail('Unserializable data was committed.');
        } catch (SessionException $error) {
            self::assertInstanceOf(\Componenta\Session\Exception\SerializationException::class, $error->getPrevious());
            self::assertSame($record?->data, $storage->read($session->id));
            self::assertSame($record?->revision, $storage->readVersioned($session->id)?->revision);
        }

        $session->data->set('value', 'corrected');
        $manager->save($session);
        self::assertSame('corrected', $manager->start($session->id)->data->get('value'));
        self::assertNotSame($record?->revision, $storage->readVersioned($session->id)?->revision);
    }

    public function testFailedRotationLeavesOldIdentifierAndRevisionUnchanged(): void
    {
        $storage = new ArraySessionStorage();
        $manager = new SessionManager($storage);
        $session = $manager->start();
        $manager->save($session);
        $id = $session->id;
        $record = $storage->readVersioned($id);
        $session->data->set('unsupported', new \stdClass());
        try {
            $manager->regenerate($session);
            self::fail('Rotation with invalid data was accepted.');
        } catch (SessionException) {
            self::assertSame($id, $session->id);
            self::assertSame($record?->revision, $storage->readVersioned($id)?->revision);
            self::assertCount(1, $storage->all());
        }

        $session->data->remove('unsupported');
        $manager->regenerate($session);
        self::assertFalse($id->equals($session->id));
        self::assertFalse($storage->exists($id));
        self::assertTrue($storage->exists($session->id));
    }

    public function testReentrantRevocationIsRejectedWithoutChangingStoredRecord(): void
    {
        $storage = new ArraySessionStorage();
        $serializer = $this->createMock(SessionSerializerInterface::class);
        $json = new JsonSerializer();
        $manager = new SessionManager($storage, serializer: $serializer);
        $session = $manager->start();

        $serializer->expects(self::exactly(3))->method('serialize')->willReturnCallback(
            function (array $data) use ($manager, $session, $json): string {
                static $calls = 0;
                if (++$calls === 2) {
                    $manager->destroyMany($session->id);
                }
                return $json->serialize($data);
            },
        );

        $manager->save($session);
        $before = $storage->readVersioned($session->id);
        $session->data->set('key', 'changed');
        try {
            $manager->save($session);
            self::fail('Reentrant revocation was accepted.');
        } catch (SessionException $error) {
            self::assertInstanceOf(SessionConflictException::class, $error->getPrevious());
            self::assertSame($before?->revision, $storage->readVersioned($session->id)?->revision);
            self::assertFalse($manager->isDestroyed($session));
        }
        $manager->save($session);
        self::assertNotSame($before?->revision, $storage->readVersioned($session->id)?->revision);
    }

    public function testDestroyManyClearsAllLocalHandlesWithoutAffectingOtherSessions(): void
    {
        $clock = new FrozenClock('2030-01-01', 'UTC');
        $storage = new ArraySessionStorage($clock);
        $manager = new SessionManager($storage, clock: $clock);
        $first = $manager->start();
        $first->data->set('user', 1);
        $manager->save($first);
        $alias = $manager->start($first->id);
        $second = $manager->start();
        $second->data->set('user', 2);
        $manager->save($second);
        $unrelated = $manager->start();
        $manager->save($unrelated);

        $manager->destroyMany($first->id, $second->id);
        foreach ([$first, $alias, $second] as $session) {
            self::assertTrue($manager->isDestroyed($session));
            self::assertTrue($session->data->isEmpty());
            $manager->save($session);
            self::assertFalse($storage->exists($session->id));
        }
        self::assertFalse($manager->isDestroyed($unrelated));
        self::assertTrue($storage->exists($unrelated->id));

        $this->expectException(SessionConflictException::class);
        $manager->regenerate($first);
    }

    public function testRepeatingDestroyDoesNotRevokeALaterRecordWithTheSameId(): void
    {
        $storage = new ArraySessionStorage();
        $manager = new SessionManager($storage);
        $session = $manager->start();
        $manager->save($session);
        $manager->destroy($session);
        $storage->write($session->id, 'later record', 60);

        $manager->destroy($session);

        self::assertTrue($manager->isDestroyed($session));
        self::assertSame('later record', $storage->read($session->id));
    }

    public function testForeignObjectCannotBeSavedOrRotated(): void
    {
        $storage = new ArraySessionStorage();
        $manager = new SessionManager($storage);
        $session = new Session(new \Componenta\Session\SessionId('foreign'));
        foreach ([
            fn () => $manager->save($session),
            fn () => $manager->regenerate($session),
        ] as $operation) {
            try {
                $operation();
                self::fail('Unmanaged object was accepted.');
            } catch (SessionConflictException) {
                self::assertSame([], $storage->all());
            }
        }
    }

    public function testGarbageCollectionReturnsOnlyExpiredRecordCount(): void
    {
        $clock = new FrozenClock('2030-01-01', 'UTC');
        $storage = new ArraySessionStorage($clock);
        $manager = new SessionManager($storage, config: new SessionConfig(ttl: 10), clock: $clock);
        $first = $manager->start();
        $manager->save($first);
        $clock->advance('+5 seconds');
        $second = $manager->start();
        $manager->save($second);
        $clock->advance('+5 seconds');
        self::assertSame(1, $manager->gc());
        self::assertSame(0, $manager->gc());
        self::assertTrue($storage->exists($second->id));
        self::assertFalse($storage->exists($first->id));
    }
}
