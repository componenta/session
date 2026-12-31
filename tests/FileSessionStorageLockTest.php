<?php

declare(strict_types=1);

namespace Componenta\Session\Tests;

use Componenta\Clock\FrozenClock;
use Componenta\Clock\ManualMonotonicClock;
use Componenta\Clock\ManualSleeper;
use Componenta\Clock\SleeperInterface;
use Componenta\Clock\MonotonicClockInterface;
use Componenta\Session\Exception\StorageException;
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

    public function testBusyRecordCannotBeOverwrittenOrDeletedUntilReleased(): void
    {
        $clock = new FrozenClock('2030-01-01T00:00:00Z', 'UTC');
        $storage = new FileSessionStorage($this->directory, clock: $clock, lockWaitMilliseconds: 0);
        $id = new SessionId('busy');
        $deadline = $clock->now()->getTimestamp() + 60;
        $revision = $storage->compareAndWrite($id, null, 'original', $deadline);
        self::assertNotNull($revision);

        $handle = $this->hold($id);
        try {
            foreach ([
                fn () => $storage->compareAndWrite($id, $revision, 'replacement', $deadline),
                fn () => $storage->destroy($id),
            ] as $write) {
                try {
                    $write();
                    self::fail('A writer ignored the lock on the record.');
                } catch (StorageLockTimeoutException) {
                    continue;
                }
            }
        } finally {
            fclose($handle);
        }

        self::assertSame($revision, $storage->readVersioned($id)?->revision);
        self::assertSame('original', $storage->read($id));
        $storage->destroy($id);
        self::assertFalse($storage->exists($id));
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

    public function testLockTimeoutUsesMonotonicTimeNotTheWallClock(): void
    {
        $id = new SessionId('timed');
        $writer = new FileSessionStorage($this->directory);
        $writer->write($id, 'committed', 60);
        $source = new class implements MonotonicClockInterface {
            public int $reads = 0;
            public function nowNanoseconds(): int
            {
                // The second read reaches the entire one-millisecond budget.
                return $this->reads++ === 0 ? 0 : 1_000_000;
            }
        };
        $storage = new FileSessionStorage($this->directory, lockWaitMilliseconds: 1, monotonicClock: $source);
        $handle = $this->hold($id);
        try {
            try {
                $storage->read($id);
                self::fail('Busy lock did not time out.');
            } catch (StorageLockTimeoutException) {
                self::assertSame(2, $source->reads);
            }
        } finally {
            fclose($handle);
        }
        self::assertSame('committed', $writer->read($id));
    }

    public function testBusyLockConsumesTheSameDeterministicBudgetAcrossWaits(): void
    {
        $id = new SessionId('deterministic-budget');
        $writer = new FileSessionStorage($this->directory);
        $writer->write($id, 'committed', 60);

        $clock = new ManualMonotonicClock(123);
        $sleeper = new ManualSleeper($clock);
        $storage = new FileSessionStorage(
            $this->directory,
            lockWaitMilliseconds: 3,
            monotonicClock: $clock,
            sleeper: $sleeper,
        );

        $handle = $this->hold($id);
        try {
            try {
                $storage->read($id);
                self::fail('Busy lock did not time out.');
            } catch (StorageLockTimeoutException) {
                self::assertSame(3_000_123, $clock->nowNanoseconds());
            }
        } finally {
            fclose($handle);
        }
        self::assertSame('committed', $storage->read($id));
        self::assertSame(3_000_123, $clock->nowNanoseconds());
    }

    public function testWaitFailureReleasesLockHandlesAndPreservesCause(): void
    {
        $id = new SessionId('failed-wait');
        $writer = new FileSessionStorage($this->directory);
        $writer->write($id, 'committed', 60);

        $error = new \RuntimeException('Wait failed.');
        $sleeper = new class($error) implements SleeperInterface {
            public function __construct(private \RuntimeException $error) {}
            public function sleepMicroseconds(int $microseconds): void
            {
                throw $this->error;
            }
        };
        $storage = new FileSessionStorage(
            $this->directory,
            lockWaitMilliseconds: 1,
            monotonicClock: new ManualMonotonicClock(),
            sleeper: $sleeper,
        );

        $handle = $this->hold($id);
        try {
            try {
                $storage->read($id);
                self::fail('Expected wait failure.');
            } catch (StorageException $failure) {
                self::assertSame($error, $failure->getPrevious());
            }
        } finally {
            fclose($handle);
        }
        self::assertSame('committed', $storage->read($id));
    }

    public function testMonotonicFailurePreservesStorageExceptionAndCause(): void
    {
        $error = new \RuntimeException('Clock failed.');
        $source = new class($error) implements MonotonicClockInterface {
            public function __construct(private \RuntimeException $error) {}
            public function nowNanoseconds(): int
            {
                throw $this->error;
            }
        };
        $storage = new FileSessionStorage($this->directory, monotonicClock: $source);
        $id = new SessionId('clock-failure');
        try {
            $storage->write($id, 'must-not-publish', 60);
            self::fail('Storage accepted a failed monotonic clock.');
        } catch (StorageException $failure) {
            self::assertSame($error, $failure->getPrevious());
        }
        self::assertFalse((new FileSessionStorage($this->directory))->exists($id));
    }
}
