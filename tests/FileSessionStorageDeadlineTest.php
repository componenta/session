<?php

declare(strict_types=1);

namespace Componenta\Session\Tests;

use Componenta\Clock\FrozenClock;
use Componenta\Session\SessionId;
use Componenta\Session\Storage\FileSessionStorage;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

final class FileSessionStorageDeadlineTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/componenta-deadline-' . bin2hex(random_bytes(16));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($this->directory);
    }

    public static function expirationCases(): iterable
    {
        yield 'save output deadline' => [false, 60, 10];
        yield 'rotation output deadline' => [true, 60, 10];
        yield 'save source deadline' => [false, 10, 60];
        yield 'rotation source deadline' => [true, 10, 60];
    }

    #[DataProvider('expirationCases')]
    public function testExpiryDuringStagingCannotPublishOrInvalidateOldRecord(bool $rotate, int $oldTtl, int $newTtl): void
    {
        $clock = new FrozenClock('2030-01-01T00:00:00Z', 'UTC');
        $writer = new FileSessionStorage($this->directory, clock: $clock);
        $old = new SessionId('old');
        $new = new SessionId('new');
        $writer->write($old, 'committed', $oldTtl);
        $revision = $writer->readVersioned($old)?->revision;
        self::assertNotNull($revision);
        $deadline = $clock->now()->getTimestamp() + $newTtl;
        // The first two reads are the live-source and requested-deadline checks;
        // the third happens after staging, immediately before publication.
        $delayed = new class ($clock->now()) implements ClockInterface {
            public int $reads = 0;

            public function __construct(private DateTimeImmutable $initial) {}

            public function now(): DateTimeImmutable
            {
                return ++$this->reads >= 3 ? $this->initial->modify('+10 seconds') : $this->initial;
            }
        };
        $storage = new FileSessionStorage($this->directory, clock: $delayed);
        $result = $rotate
            ? $storage->rotate($old, $revision, $new, 'updated', $deadline)
            : $storage->compareAndWrite($old, $revision, 'updated', $deadline);
        self::assertNull($result);
        self::assertSame('committed', $writer->read($old));
        self::assertSame($revision, $writer->readVersioned($old)?->revision);
        self::assertFalse($writer->exists($new));
        self::assertSame([], glob($this->directory . '/!componenta-session-tmp-*') ?: []);
    }

    public function testGarbageCollectionRechecksExpiryAfterAConcurrentRefresh(): void
    {
        $clock = new FrozenClock('2030-01-01T00:00:00Z', 'UTC');
        $writer = new FileSessionStorage($this->directory, clock: $clock);
        $id = new SessionId('refresh');
        $writer->write($id, 'old', 1);
        $clock->advance('+1 second');

        $refresh = new class ($clock->now(), $writer, $id) implements ClockInterface {
            private bool $refreshed = false;

            public function __construct(
                private DateTimeImmutable $now,
                private FileSessionStorage $writer,
                private SessionId $id,
            ) {}

            public function now(): DateTimeImmutable
            {
                if (!$this->refreshed) {
                    $this->refreshed = true;
                    // Happens after GC reads the stale stat, before it locks.
                    $this->writer->write($this->id, 'refreshed', 60);
                }
                return $this->now;
            }
        };
        $collector = new FileSessionStorage($this->directory, clock: $refresh);
        self::assertSame(0, $collector->gc(60));
        self::assertSame('refreshed', $writer->read($id));
    }
}
