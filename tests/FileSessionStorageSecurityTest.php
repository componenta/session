<?php

declare(strict_types=1);

namespace Componenta\Session\Tests;

use Componenta\Session\SessionId;
use Componenta\Session\Storage\FileSessionStorage;
use PHPUnit\Framework\TestCase;

final class FileSessionStorageSecurityTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/componenta-session-' . bin2hex(random_bytes(16));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            if (is_file($file) || is_link($file)) {
                unlink($file);
            }
        }
        rmdir($this->directory);
    }

    public function testOpaqueIdsNeverBecomeFilesystemPaths(): void
    {
        $storage = new FileSessionStorage($this->directory);
        $ids = ['abc', '../outside', 'dir/file', 'dir\\file', 'ABC', str_repeat('x', 2048), 'a+b c'];
        foreach ($ids as $i => $value) {
            $id = new SessionId($value);
            $storage->write($id, (string) $i, 60);
            self::assertSame((string) $i, $storage->read($id));
            self::assertTrue($storage->exists($id));
        }
        self::assertCount(count($ids), glob($this->directory . '/sess_*') ?: []);
        self::assertFileDoesNotExist($this->directory . '/sess_abc');
        foreach ($ids as $value) {
            self::assertFileExists($this->directory . '/sess_~' . hash('sha256', $value));
        }
        foreach ($ids as $i => $value) {
            self::assertSame((string) $i, $storage->read(new SessionId($value)));
            $storage->destroy(new SessionId($value));
        }
        self::assertSame([], glob($this->directory . '/sess_*') ?: []);
    }

    public function testExpiredFileCannotBeReadOrRestoredBeforeGarbageCollection(): void
    {
        $storage = new FileSessionStorage($this->directory);
        $id = new SessionId('abc');
        $storage->write($id, 'data', 60);
        touch($this->directory . '/sess_~' . hash('sha256', 'abc'), time() - 1);
        self::assertNull($storage->read($id));
        self::assertFalse($storage->exists($id));
        self::assertSame(1, $storage->gc(60));
    }

    public function testRejectsPathLikePrefix(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new FileSessionStorage($this->directory, '../');
    }

    public function testRejectsExistingSharedDirectoryOnPosix(): void
    {
        if (DIRECTORY_SEPARATOR !== '/' || !@chmod($this->directory, 0777)) {
            self::markTestSkipped('POSIX directory mode required.');
        }
        try {
            $this->expectException(\Componenta\Session\Exception\StorageException::class);
            new FileSessionStorage($this->directory);
        } finally {
            chmod($this->directory, 0700);
        }
    }

    public function testGcRemovesAbandonedStagingFilesWithoutDeletingLiveRecordsOrLocks(): void
    {
        $storage = new FileSessionStorage($this->directory);
        $id = new SessionId('abc');
        $storage->write($id, 'live', 300);
        $recordName = 'sess_~' . hash('sha256', $id->value);
        $stripe = substr(hash('sha256', $recordName), 0, 2);
        $lock = $this->directory . '/!componenta-session-lock-' . $stripe;
        $temporary = $this->directory . '/!componenta-session-tmp-' . $stripe;
        $unrelated = $this->directory . '/!componenta-session-tmp-other';
        file_put_contents($temporary, 'abandoned payload');
        file_put_contents($unrelated, 'unrelated');
        self::assertSame(0, $storage->gc(60));
        self::assertFileDoesNotExist($temporary);
        self::assertFileExists($lock);
        self::assertFileExists($unrelated);
        self::assertSame('live', $storage->read($id));
    }

    public function testFailedPublicationPreservesCommittedRecordAndReleasesLock(): void
    {
        $storage = new FileSessionStorage($this->directory);
        $id = new SessionId('original');
        $storage->write($id, 'committed', 300);
        $record = $storage->readVersioned($id);
        self::assertNotNull($record);
        $name = 'sess_~' . hash('sha256', $id->value);
        $blocker = $this->directory . '/!componenta-session-tmp-' . substr(hash('sha256', $name), 0, 2);
        self::assertTrue(mkdir($blocker, 0700));
        try {
            try {
                $storage->compareAndWrite($id, $record->revision, 'changed', time() + 300);
                self::fail('Publication through an invalid staging path succeeded.');
            } catch (\Componenta\Session\Exception\StorageException) {
                self::assertSame('committed', $storage->read($id));
                self::assertSame($record->revision, $storage->readVersioned($id)?->revision);
                self::assertDirectoryExists($blocker);
            }
        } finally {
            rmdir($blocker);
        }
        self::assertNotNull($storage->compareAndWrite($id, $record->revision, 'corrected', time() + 300));
        self::assertSame('corrected', $storage->read($id));
    }

    public function testFailedRotationDoesNotInvalidateOldRecord(): void
    {
        $storage = new FileSessionStorage($this->directory);
        $old = new SessionId('old');
        $new = new SessionId('new');
        $storage->write($old, 'committed', 300);
        $record = $storage->readVersioned($old);
        self::assertNotNull($record);
        $name = 'sess_~' . hash('sha256', $new->value);
        $blocker = $this->directory . '/!componenta-session-tmp-' . substr(hash('sha256', $name), 0, 2);
        self::assertTrue(mkdir($blocker, 0700));
        try {
            try {
                $storage->rotate($old, $record->revision, $new, 'rotated', time() + 300);
                self::fail('Rotation through an invalid staging path succeeded.');
            } catch (\Componenta\Session\Exception\StorageException) {
                self::assertSame('committed', $storage->read($old));
                self::assertSame($record->revision, $storage->readVersioned($old)?->revision);
                self::assertFalse($storage->exists($new));
            }
        } finally {
            rmdir($blocker);
        }
        self::assertNotNull($storage->rotate($old, $record->revision, $new, 'rotated', time() + 300));
        self::assertFalse($storage->exists($old));
        self::assertSame('rotated', $storage->read($new));
    }

    public function testRejectsUppercasePrefixOnEveryFilesystem(): void
    {
        // Case variants can denote the same record but yield different
        // lock stripes on case-insensitive filesystems.
        $this->expectException(\InvalidArgumentException::class);
        new FileSessionStorage($this->directory, 'SESS_');
    }

    public function testDistinctPrefixesIsolateRecordsAndGarbageCollection(): void
    {
        $clock = new \Componenta\Clock\FrozenClock('2030-01-01T00:00:00Z', 'UTC');
        $first = new FileSessionStorage($this->directory, 'first_', $clock);
        $second = new FileSessionStorage($this->directory, 'second_', $clock);
        $id = new SessionId('same-id');

        $first->write($id, 'first', 1);
        $second->write($id, 'second', 1);
        self::assertSame('first', $first->read($id));
        self::assertSame('second', $second->read($id));
        $clock->advance('+1 second');
        self::assertSame(1, $first->gc(60));
        self::assertFileExists($this->directory . '/second_~' . hash('sha256', $id->value));
        self::assertSame(1, $second->gc(60));
    }
}
