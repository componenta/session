<?php

declare(strict_types=1);

namespace Componenta\Session\Tests;

use Componenta\Clock\FrozenClock;
use Componenta\Session\Exception\SessionConflictException;
use Componenta\Session\SessionConfig;
use Componenta\Session\SessionId;
use Componenta\Session\SessionManager;
use Componenta\Session\Storage\ArraySessionStorage;
use Componenta\Session\Storage\VersionedSessionStorageInterface;
use PHPUnit\Framework\TestCase;

final class SessionDeadlineTest extends TestCase
{
    public function testUnrepresentableDeadlinesSaturateWithoutLosingTheSession(): void
    {
        $clock = new FrozenClock('2030-01-01', 'UTC');
        $storage = new ArraySessionStorage($clock);
        $config = new SessionConfig(ttl: PHP_INT_MAX, absoluteLifetime: PHP_INT_MAX);
        $manager = new SessionManager($storage, config: $config, clock: $clock);
        $session = $manager->start();
        $session->data->set('name', 'Ada');

        $manager->save($session);

        self::assertSame(PHP_INT_MAX, $storage->all()[$session->id->value]['expires']);
        $clock->advance('+1 second');
        self::assertSame('Ada', $manager->start($session->id)->data->getString('name'));
    }

    public function testFirstSaveAtTheAbsoluteDeadlineDoesNotPublishTheSession(): void
    {
        $clock = new FrozenClock('2030-01-01T00:00:00Z', 'UTC');
        $storage = new ArraySessionStorage($clock);
        $manager = new SessionManager($storage, config: new SessionConfig(absoluteLifetime: 10), clock: $clock);
        $session = $manager->start();
        $clock->advance('+10 seconds');

        try {
            $manager->save($session);
            self::fail('An expired session was published.');
        } catch (SessionConflictException $failure) {
            self::assertStringContainsString('expiration deadline', $failure->getMessage());
            self::assertFalse($storage->exists($session->id));
        }
    }

    public function testDelayedStorageCannotExtendAnUnpublishedSessionDeadline(): void
    {
        $clock = new FrozenClock('2030-01-01T00:00:00Z', 'UTC');
        $real = new ArraySessionStorage($clock);
        $storage = $this->createMock(VersionedSessionStorageInterface::class);
        $storage->expects(self::once())->method('exists')->willReturn(false);
        $deadline = $clock->now()->getTimestamp() + 10;
        $storage->expects(self::once())->method('compareAndWrite')
            ->willReturnCallback(function (SessionId $id, ?string $revision, string $data, int $expiresAt) use ($clock, $real, $deadline): ?string {
                self::assertSame($deadline, $expiresAt);
                $clock->advance('+10 seconds');
                return $real->compareAndWrite($id, $revision, $data, $expiresAt);
            });
        $manager = new SessionManager($storage, config: new SessionConfig(ttl: 60, absoluteLifetime: 10), clock: $clock);
        $session = $manager->start();
        try {
            $manager->save($session);
            self::fail('Expired pending session was published.');
        } catch (SessionConflictException) {
            self::assertFalse($real->exists($session->id));
        }
    }

    public function testDelayedStorageCannotExtendARotationDeadline(): void
    {
        $clock = new FrozenClock('2030-01-01T00:00:00Z', 'UTC');
        $real = new ArraySessionStorage($clock);
        $manager = new SessionManager($real, config: new SessionConfig(ttl: 60, absoluteLifetime: 10), clock: $clock);
        $old = $manager->start();
        $manager->save($old);

        $storage = $this->createMock(VersionedSessionStorageInterface::class);
        $storage->expects(self::once())->method('readVersioned')->with($old->id)->willReturn($real->readVersioned($old->id));
        $storage->expects(self::once())->method('exists')->willReturn(false);
        $deadline = $clock->now()->getTimestamp() + 10;
        $storage->expects(self::once())->method('rotate')
            ->willReturnCallback(function (SessionId $id, ?string $revision, SessionId $new, string $data, int $expiresAt) use ($clock, $real, $deadline): ?string {
                self::assertSame($deadline, $expiresAt);
                $clock->advance('+10 seconds');
                $result = $real->rotate($id, $revision, $new, $data, $expiresAt);
                self::assertFalse($real->exists($new));
                return $result;
            });
        $second = new SessionManager($storage, config: new SessionConfig(ttl: 60, absoluteLifetime: 10), clock: $clock);
        $resumed = $second->start($old->id);
        try {
            $second->regenerate($resumed);
            self::fail('Expired session was rotated.');
        } catch (SessionConflictException) {
            self::assertTrue($old->id->equals($resumed->id));
        }
    }
}
