<?php

declare(strict_types=1);

namespace Componenta\Session\Tests;

use Componenta\Clock\FrozenClock;
use Componenta\Session\SessionId;
use Componenta\Session\Storage\ArraySessionStorage;
use Componenta\Session\Storage\FileSessionStorage;
use Componenta\Session\Storage\VersionedSessionStorageInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VersionedSessionStorageTest extends TestCase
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
            unlink($file);
        }
        rmdir($this->directory);
    }

    public static function backends(): iterable
    {
        yield 'array' => [false];
        yield 'file' => [true];
    }

    private function storage(bool $file, FrozenClock $clock): VersionedSessionStorageInterface
    {
        return $file ? new FileSessionStorage($this->directory, clock: $clock) : new ArraySessionStorage($clock);
    }

    #[DataProvider('backends')]
    public function testStaleRevisionCannotOverwriteOrResurrect(bool $file): void
    {
        $storage = $this->storage($file, new FrozenClock('2030-01-01', 'UTC'));
        $id = new SessionId('abc');
        $revision = $storage->compareAndWrite($id, null, "a\0b", 60);
        self::assertNotNull($revision);
        self::assertSame("a\0b", $storage->read($id));
        self::assertSame($revision, $storage->readVersioned($id)?->revision);
        self::assertNull($storage->compareAndWrite($id, null, 'collision', 60));
        $next = $storage->compareAndWrite($id, $revision, "a\0b", 60);
        self::assertNotNull($next);
        self::assertNotSame($revision, $next);
        self::assertNull($storage->compareAndWrite($id, $revision, 'stale', 60));
        $storage->destroy($id);
        self::assertNull($storage->compareAndWrite($id, $next, 'resurrect', 60));
        self::assertFalse($storage->exists($id));
    }

    #[DataProvider('backends')]
    public function testRotationChecksBothRecordsBeforePublishing(bool $file): void
    {
        $storage = $this->storage($file, new FrozenClock('2030-01-01', 'UTC'));
        $old = new SessionId('old');
        $new = new SessionId('new');
        $revision = $storage->compareAndWrite($old, null, 'old', 60);
        $storage->write($new, 'occupied', 60);
        self::assertNull($storage->rotate($old, $revision, $new, 'updated', 60));
        self::assertSame('old', $storage->read($old));
        self::assertSame('occupied', $storage->read($new));
        $storage->destroy($new);
        self::assertNotNull($storage->rotate($old, $revision, $new, 'updated', 60));
        self::assertNull($storage->read($old));
        self::assertSame('updated', $storage->read($new));
        self::assertNull($storage->compareAndWrite($old, $revision, 'stale', 60));
    }

    #[DataProvider('backends')]
    public function testExpiryUsesInjectedClockAndInvalidatesOldRevision(bool $file): void
    {
        $clock = new FrozenClock('2030-01-01', 'UTC');
        $storage = $this->storage($file, $clock);
        $id = new SessionId('abc');
        $revision = $storage->compareAndWrite($id, null, 'data', 10);
        $clock->advance('+10 seconds');
        self::assertNull($storage->read($id));
        self::assertFalse($storage->exists($id));
        self::assertNull($storage->compareAndWrite($id, $revision, 'stale', 60));
        self::assertNotNull($storage->compareAndWrite($id, null, 'new', 60));
        self::assertSame(0, $storage->gc(1));
        self::assertSame('new', $storage->read($id));
    }

    public function testFileStorageReadsAndMigratesLegacyPayloadAtHashedPath(): void
    {
        $clock = new FrozenClock('2030-01-01', 'UTC');
        $storage = new FileSessionStorage($this->directory, clock: $clock);
        $path = $this->directory . '/sess_~' . hash('sha256', 'abc');
        file_put_contents($path, 'legacy payload');
        touch($path, $clock->now()->getTimestamp() + 60);
        $id = new SessionId('abc');
        $record = $storage->readVersioned($id);
        self::assertNotNull($record);
        self::assertSame('legacy payload', $record->data);
        self::assertNotNull($storage->compareAndWrite($id, $record->revision, "new\0payload", 60));
        self::assertSame("new\0payload", $storage->read($id));
        self::assertNull($storage->compareAndWrite($id, $record->revision, 'stale', 60));
    }

    public function testIndependentFileStorageInstancesShareRevisions(): void
    {
        $clock = new FrozenClock('2030-01-01', 'UTC');
        $first = new FileSessionStorage($this->directory, clock: $clock);
        $second = new FileSessionStorage($this->directory, clock: $clock);
        $id = new SessionId('abc');
        $revision = $first->compareAndWrite($id, null, 'first', 60);
        self::assertNotNull($revision);
        self::assertNotNull($second->compareAndWrite($id, $revision, 'second', 60));
        self::assertNull($first->compareAndWrite($id, $revision, 'stale', 60));
        self::assertSame('second', $first->read($id));
    }
}
