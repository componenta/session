<?php

declare(strict_types=1);

namespace Componenta\Session\Tests;

use Componenta\Session\SessionId;
use Componenta\Session\Storage\FileSessionStorage;
use PHPUnit\Framework\TestCase;

final class FileSessionStorageProcessTest extends TestCase
{
    private string $directory;

    /** @var list<array{resource, array<int, resource>}> */
    private array $children = [];

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || !function_exists('proc_open')) {
            self::markTestSkipped('Requires POSIX process pipes with timeouts.');
        }
        $this->directory = sys_get_temp_dir() . '/componenta-session-process-' . bin2hex(random_bytes(16));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        foreach ($this->children as [$process, $pipes]) {
            $status = proc_get_status($process);
            if ($status['running']) {
                proc_terminate($process, 9);
            }
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($process);
        }
        if (isset($this->directory)) {
            foreach (glob($this->directory . '/*') ?: [] as $path) {
                unlink($path);
            }
            rmdir($this->directory);
        }
    }

    /** @return array<int, resource> */
    private function worker(string $value, string $id = 'shared-id', ?string $destination = null): array
    {
        $command = [PHP_BINARY, __DIR__ . '/Fixtures/file-storage-worker.php', $this->directory, $id, $value];
        if ($destination !== null) {
            $command[] = $destination;
        }
        $process = proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $this->children[] = [$process, $pipes];
        stream_set_timeout($pipes[1], 10);
        stream_set_timeout($pipes[2], 10);
        self::assertSame("ready\n", fgets($pipes[1]), 'Worker failed to read the initial record.');
        return $pipes;
    }

    private function release(array $pipes): void
    {
        self::assertSame(3, fwrite($pipes[0], "go\n"));
        fflush($pipes[0]);
    }

    private function finish(array $pipes): string
    {
        $result = fgets($pipes[1]);
        self::assertIsString($result, 'Worker did not report its result.');
        self::assertContains($result, ["saved\n", "conflict\n"]);
        self::assertSame('', stream_get_contents($pipes[1]));
        self::assertFalse(stream_get_meta_data($pipes[1])['timed_out']);
        self::assertSame('', stream_get_contents($pipes[2]));
        self::assertFalse(stream_get_meta_data($pipes[2])['timed_out']);

        foreach ($this->children as $index => [$process, $childPipes]) {
            if ($childPipes === $pipes) {
                foreach ($pipes as $pipe) {
                    fclose($pipe);
                }
                unset($this->children[$index]);
                self::assertSame(0, proc_close($process));
                return $result;
            }
        }
        self::fail('Worker ownership lost.');
    }

    public function testTwoIndependentProcessesCannotBothCommitOneRevision(): void
    {
        $storage = new FileSessionStorage($this->directory);
        $id = new SessionId('shared-id');
        $storage->write($id, 'initial', 300);
        $first = $this->worker('first');
        $second = $this->worker('second');
        $this->release($first);
        $this->release($second);

        $results = [$this->finish($first), $this->finish($second)];
        self::assertContains("saved\n", $results);
        self::assertContains("conflict\n", $results);
        self::assertSame($results[0] === "saved\n" ? 'first' : 'second', $storage->read($id));
    }

    public function testIndependentStaleProcessCannotResurrectDestroyedSession(): void
    {
        $storage = new FileSessionStorage($this->directory);
        $id = new SessionId('shared-id');
        $storage->write($id, 'initial', 300);
        $child = $this->worker('stale');
        $storage->destroy($id);
        $this->release($child);
        self::assertSame("conflict\n", $this->finish($child));
        self::assertFalse($storage->exists($id));
    }

    public function testCompetingRotationsCannotClaimTheSameDestination(): void
    {
        $storage = new FileSessionStorage($this->directory);
        $a = new SessionId('old-a');
        $b = new SessionId('old-b');
        $destination = new SessionId('shared-destination');
        $storage->write($a, 'original-a', 300);
        $storage->write($b, 'original-b', 300);
        $first = $this->worker('winner-a', $a->value, $destination->value);
        $second = $this->worker('winner-b', $b->value, $destination->value);
        $this->release($first);
        $this->release($second);
        $results = [$this->finish($first), $this->finish($second)];
        self::assertContains("saved\n", $results);
        self::assertContains("conflict\n", $results);

        if ($results[0] === "saved\n") {
            self::assertSame('winner-a', $storage->read($destination));
            self::assertFalse($storage->exists($a));
            self::assertSame('original-b', $storage->read($b));
        } else {
            self::assertSame('winner-b', $storage->read($destination));
            self::assertFalse($storage->exists($b));
            self::assertSame('original-a', $storage->read($a));
        }
    }
}
