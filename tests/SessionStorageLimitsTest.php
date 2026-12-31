<?php

declare(strict_types=1);

namespace Componenta\Session\Tests;

use Componenta\Clock\FrozenClock;
use Componenta\Session\Exception\StorageException;
use Componenta\Session\SessionId;
use Componenta\Session\Storage\ArraySessionStorage;
use Componenta\Session\Storage\FileSessionStorage;
use Componenta\Session\Storage\SessionRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SessionStorageLimitsTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/componenta-session-' . bin2hex(random_bytes(16));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($this->directory);
    }

    public function testSessionRecordRequiresARevision(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Session revision must not be empty.');
        new SessionRecord('payload', '');
    }

    public function testSessionRecordDiagnosticsExcludeTheStoredPayload(): void
    {
        $record = new SessionRecord('private payload', 'example-revision');

        self::assertSame(['data' => '[redacted]', 'revision' => 'example-revision'], $record->__debugInfo());
    }

    public static function backends(): iterable
    {
        yield 'array' => [false];
        yield 'file' => [true];
    }

    #[DataProvider('backends')]
    public function testOversizedWriteAndRotationPreservePreviousRecord(bool $file): void
    {
        $clock = new FrozenClock('2030-01-01T00:00:00Z', 'UTC');
        $storage = $file
            ? new FileSessionStorage($this->directory, clock: $clock, maxPayloadBytes: 4)
            : new ArraySessionStorage($clock, maxPayloadBytes: 4);
        $old = new SessionId('old');
        $new = new SessionId('new');
        $revision = $storage->compareAndWrite($old, null, "ab\0c", $clock->now()->getTimestamp() + 60);
        self::assertNotNull($revision);
        foreach ([
            fn () => $storage->compareAndWrite($old, $revision, '12345', $clock->now()->getTimestamp() + 60),
            fn () => $storage->rotate($old, $revision, $new, '12345', $clock->now()->getTimestamp() + 60),
        ] as $operation) {
            try {
                $operation();
                self::fail('Oversized write accepted.');
            } catch (StorageException) {
                self::assertSame("ab\0c", $storage->read($old));
                self::assertSame($revision, $storage->readVersioned($old)?->revision);
                self::assertFalse($storage->exists($new));
            }
        }
    }

    public function testReadingWithALowerLimitRejectsOversizedRecordWithoutTruncation(): void
    {
        $clock = new FrozenClock('2030-01-01T00:00:00Z', 'UTC');
        $storage = new FileSessionStorage($this->directory, clock: $clock, maxPayloadBytes: 4);
        $writer = new FileSessionStorage($this->directory, clock: $clock, maxPayloadBytes: 5);
        $id = new SessionId('old');
        $writer->write($id, '12345', 60);
        try {
            $storage->read($id);
            self::fail('Oversized payload accepted.');
        } catch (StorageException) {
            self::assertSame('12345', $writer->read($id));
        }
    }

    #[DataProvider('backends')]
    public function testNonPositiveGarbageCollectionLifetimePreservesRecords(bool $file): void
    {
        $storage = $file ? new FileSessionStorage($this->directory) : new ArraySessionStorage();
        $id = new SessionId('retained');
        $storage->write($id, 'value', 60);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('GC lifetime must be positive.');
        try {
            $storage->gc(0);
        } finally {
            self::assertSame('value', $storage->read($id));
        }
    }

    #[DataProvider('backends')]
    public function testOverflowingTtlPreservesExistingRecord(bool $file): void
    {
        $clock = new FrozenClock('2030-01-01T00:00:00Z', 'UTC');
        $storage = $file ? new FileSessionStorage($this->directory, clock: $clock) : new ArraySessionStorage($clock);
        $id = new SessionId('retained');
        $storage->write($id, 'value', 60);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Session TTL is outside the supported range.');
        try {
            $storage->write($id, 'replacement', PHP_INT_MAX);
        } finally {
            self::assertSame('value', $storage->read($id));
        }
    }

    public function testDefaultArrayPayloadLimitIsOneMiBInclusive(): void
    {
        $storage = new ArraySessionStorage();
        $id = new SessionId('payload');
        $value = str_repeat('a', 1048576);
        $storage->write($id, $value, 60);

        try {
            $storage->write($id, $value . 'b', 60);
            self::fail('An oversized payload replaced the previous record.');
        } catch (StorageException) {
            self::assertSame($value, $storage->read($id));
        }
    }

    public function testReadingAnExpiredRecordRemovesItFromTheArraySnapshot(): void
    {
        $clock = new FrozenClock('2030-01-01', 'UTC');
        $storage = new ArraySessionStorage($clock, maxPayloadBytes: 1);
        $id = new SessionId('short');
        $storage->write($id, 'x', 1);
        self::assertSame('x', $storage->read($id));
        $clock->advance('+1 second');

        self::assertNull($storage->read($id));
        self::assertSame([], $storage->all());
    }

    public function testArrayStorageRequiresPositiveCapacity(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Session payload limit must be positive.');
        new ArraySessionStorage(maxPayloadBytes: 0);
    }

    public function testArrayStorageCanRepresentTheLastIntegerTimestamp(): void
    {
        $clock = new FrozenClock('1970-01-01T00:00:01Z', 'UTC');
        $storage = new ArraySessionStorage($clock);
        $id = new SessionId('until-the-limit');

        $storage->write($id, 'x', PHP_INT_MAX - 1);

        self::assertSame(PHP_INT_MAX, $storage->all()['until-the-limit']['expires']);
    }

    public function testFileCollectionPreservesUnrelatedFilesWithTheSessionPrefix(): void
    {
        $clock = new FrozenClock('2030-01-01T00:00:00Z', 'UTC');
        $storage = new FileSessionStorage($this->directory, prefix: 'test_', clock: $clock);
        $other = $this->directory . '/test_notes';
        file_put_contents($other, 'keep');
        touch($other, $clock->now()->getTimestamp());
        $storage->write(new SessionId('expired'), 'remove', 1);
        $clock->advance('+1 second');

        self::assertSame(1, $storage->gc(60));
        self::assertSame('keep', file_get_contents($other));
    }

    public function testArrayStorageCannotRotateToTheSameId(): void
    {
        $clock = new FrozenClock('2030-01-01T00:00:00Z', 'UTC');
        $storage = new ArraySessionStorage($clock);
        $id = new SessionId('retained');
        $storage->write($id, 'value', 60);
        $record = $storage->readVersioned($id);
        self::assertNotNull($record);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Session rotation requires distinct IDs.');
        try {
            $storage->rotate($id, $record->revision, new SessionId('retained'), 'replacement', $clock->now()->getTimestamp() + 60);
        } finally {
            self::assertEquals($record, $storage->readVersioned($id));
        }
    }

    public function testSymbolicLinkIsNotInterpretedAsAnAbsentSession(): void
    {
        if (DIRECTORY_SEPARATOR !== '/' || !function_exists('symlink')) {
            self::markTestSkipped('POSIX symlink support required.');
        }
        $target = $this->directory . '/target';
        file_put_contents($target, 'unrelated');
        if (!@symlink($target, $this->directory . '/sess_~' . hash('sha256', 'old'))) {
            self::markTestSkipped('Symlink unavailable.');
        }
        $this->expectException(StorageException::class);
        (new FileSessionStorage($this->directory))->read(new SessionId('old'));
    }
}
