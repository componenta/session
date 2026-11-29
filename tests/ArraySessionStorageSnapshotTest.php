<?php

declare(strict_types=1);

namespace Componenta\Session\Tests;

use Componenta\Session\SessionId;
use Componenta\Session\Storage\ArraySessionStorage;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

final class ArraySessionStorageSnapshotTest extends TestCase
{
    public function testClockCallbackCannotCombineOldPayloadWithNewRevision(): void
    {
        $clock = new SnapshotClock();
        $storage = new ArraySessionStorage($clock);
        $id = new SessionId('record');
        $storage->write($id, 'old', 60);

        $clock->callback = static function () use ($storage, $id): void {
            $storage->write($id, 'new', 60);
        };

        $record = $storage->readVersioned($id);
        self::assertNotNull($record);
        self::assertSame('new', $record->data);
        self::assertSame($storage->readVersioned($id)?->revision, $record->revision);
    }

    public function testConditionalOperationsUseOneClockSnapshot(): void
    {
        $clock = new SnapshotClock();
        $storage = new ArraySessionStorage($clock);
        $old = new SessionId('old');
        $new = new SessionId('new');
        $deadline = $clock->time->getTimestamp() + 60;
        $revision = $storage->compareAndWrite($old, null, 'original', $deadline);
        self::assertNotNull($revision);
        $clock->reads = 0;
        $revision = $storage->compareAndWrite($old, $revision, 'changed', $deadline);
        self::assertNotNull($revision);
        self::assertSame(1, $clock->reads);

        $clock->reads = 0;
        self::assertNotNull($storage->rotate($old, $revision, $new, 'rotated', $deadline));
        self::assertSame(1, $clock->reads);
        self::assertFalse($storage->exists($old));
        self::assertSame('rotated', $storage->read($new));
        self::assertSame(['new' => ['data' => 'rotated', 'expires' => $deadline]], $storage->all());
    }

    public function testCallbackBeforeConditionalWriteCannotOverwriteNewerRevision(): void
    {
        $clock = new SnapshotClock();
        $storage = new ArraySessionStorage($clock);
        $id = new SessionId('record');
        $deadline = $clock->time->getTimestamp() + 60;
        $revision = $storage->compareAndWrite($id, null, 'old', $deadline);
        self::assertNotNull($revision);
        $clock->callback = static function () use ($storage, $id): void {
            $storage->write($id, 'other', 60);
        };
        self::assertNull($storage->compareAndWrite($id, $revision, 'stale', $deadline));
        self::assertSame('other', $storage->read($id));
    }

    public function testClearRemovesRevisionsWithoutAllowingStaleWrites(): void
    {
        $clock = new SnapshotClock();
        $storage = new ArraySessionStorage($clock);
        $id = new SessionId('42');
        $deadline = $clock->time->getTimestamp() + 60;
        $revision = $storage->compareAndWrite($id, null, '', $deadline);
        self::assertNotNull($revision);
        self::assertSame('', $storage->read($id));
        $storage->clear();
        self::assertSame([], $storage->all());
        self::assertNull($storage->compareAndWrite($id, $revision, 'stale', $deadline));
        $next = $storage->compareAndWrite($id, null, 'new', $deadline);
        self::assertNotNull($next);
        self::assertNotSame($revision, $next);
        self::assertSame([42 => ['data' => 'new', 'expires' => $deadline]], $storage->all());
    }
}

/** A caller-controlled clock that can invoke another storage operation. */
final class SnapshotClock implements ClockInterface
{
    public int $reads = 0;
    public ?\Closure $callback = null;
    public readonly DateTimeImmutable $time;

    public function __construct()
    {
        $this->time = new DateTimeImmutable('2030-01-01T00:00:00Z');
    }

    public function now(): DateTimeImmutable
    {
        $this->reads++;
        $callback = $this->callback;
        $this->callback = null;
        $callback?->__invoke();
        return $this->time;
    }
}
