<?php

declare(strict_types=1);

namespace Componenta\Session\Tests;

use Componenta\Clock\FrozenClock;
use Componenta\Session\Exception\StorageLockTimeoutException;
use Componenta\Session\SessionId;
use Componenta\Session\Storage\FileSessionStorage;
use PHPUnit\Framework\TestCase;

final class FileSessionStorageLockTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        if (DIRECTORY_SEPARATOR !== '/') {
            self::markTestSkipped('Independent POSIX lock descriptors required.');
        }
        $this->directory = sys_get_temp_dir() . '/componenta-lock-' . bin2hex(random_bytes(16));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        if (isset($this->directory)) {
            foreach (glob($this->directory . '/*') ?: [] as $path) {
                unlink($path);
            }
            rmdir($this->directory);
        }
    }

    private function stripe(SessionId $id): string
    {
        return substr(hash('sha256', 'sess_~' . hash('sha256', $id->value)), 0, 2);
    }

    /** @return resource */
    private function hold(SessionId $id): mixed
    {
        $handle = fopen($this->directory . '/!componenta-session-lock-' . $this->stripe($id), 'c+b');
        self::assertIsResource($handle);
        self::assertTrue(flock($handle, LOCK_EX | LOCK_NB));
        return $handle;
    }

    public function testBusyStripeIsNotInterpretedAsMissingAndCanBeReadAfterRelease(): void
    {
        $storage = new FileSessionStorage($this->directory, lockWaitMilliseconds: 10);
        $id = new SessionId('original');
        $storage->write($id, 'committed', 60);
        $handle = $this->hold($id);
        try {
            try {
                $storage->read($id);
                self::fail('Busy stripe was read without its lock.');
            } catch (StorageLockTimeoutException) {
                self::assertFileExists($this->directory . '/sess_~' . hash('sha256', $id->value));
            }
        } finally {
            fclose($handle);
        }
        self::assertSame('committed', $storage->read($id));
    }

    public function testRotationReleasesFirstStripeIfSecondIsBusy(): void
    {
        $storage = new FileSessionStorage($this->directory, lockWaitMilliseconds: 0);
        $old = new SessionId('old');
        $new = new SessionId('new');
        for ($i = 0; $this->stripe($old) >= $this->stripe($new); $i++) {
            $new = new SessionId('new-' . $i);
            if ($i > 1000) {
                self::fail('Unable to construct ordered lock stripes.');
            }
        }
        $storage->write($old, 'committed', 60);
        $revision = $storage->readVersioned($old)?->revision;
        $handle = $this->hold($new);
        try {
            try {
                $storage->rotate($old, $revision, $new, 'changed', time() + 60);
                self::fail('Rotation acquired a busy second stripe.');
            } catch (StorageLockTimeoutException) {
                self::assertSame('committed', $storage->read($old));
                self::assertSame($revision, $storage->readVersioned($old)?->revision);
            }
        } finally {
            fclose($handle);
        }
        self::assertFalse($storage->exists($new));
        self::assertNotNull($storage->rotate($old, $revision, $new, 'changed', time() + 60));
        self::assertFalse($storage->exists($old));
        self::assertSame('changed', $storage->read($new));
    }

    public function testGcSkipsBusyExpiredRecordAndItsStagingFile(): void
    {
        $clock = new FrozenClock('2030-01-01T00:00:00Z', 'UTC');
        $storage = new FileSessionStorage($this->directory, clock: $clock, lockWaitMilliseconds: 0);
        $busy = new SessionId('busy');
        $free = new SessionId('free');
        for ($i = 0; $this->stripe($busy) === $this->stripe($free); $i++) {
            $free = new SessionId('free-' . $i);
        }
        $storage->write($busy, 'busy', 1);
        $storage->write($free, 'free', 1);
        $temporary = $this->directory . '/!componenta-session-tmp-' . $this->stripe($busy);
        file_put_contents($temporary, 'staged');
        $clock->advance('+1 second');
        $handle = $this->hold($busy);
        try {
            self::assertSame(1, $storage->gc(60));
            self::assertFileExists($temporary);
            self::assertFileExists($this->directory . '/sess_~' . hash('sha256', $busy->value));
            self::assertFileDoesNotExist($this->directory . '/sess_~' . hash('sha256', $free->value));
        } finally {
            fclose($handle);
        }
        self::assertSame(1, $storage->gc(60));
        self::assertFileDoesNotExist($temporary);
        self::assertFalse($storage->exists($busy));
    }
}
