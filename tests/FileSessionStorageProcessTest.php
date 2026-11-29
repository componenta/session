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
    private function worker(string $value): array
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/Fixtures/file-storage-worker.php', $this->directory, 'shared-id', $value],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $this->children[] = [$process, $pipes];
        stream_set_timeout($pipes[1], 10);
        self::assertSame("ready\n", fgets($pipes[1]), 'Worker failed to read the initial record.');
        return $pipes;
    }

    private function release(array $pipes): void
    {
        self::assertSame(3, fwrite($pipes[0], "go\n"));
        fflush($pipes[0]);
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

        $results = [fgets($first[1]), fgets($second[1])];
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
        self::assertSame("conflict\n", fgets($child[1]));
        self::assertFalse($storage->exists($id));
    }
}
