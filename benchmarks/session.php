<?php

declare(strict_types=1);

use Componenta\Clock\FrozenClock;
use Componenta\Session\SessionId;
use Componenta\Session\SessionManager;
use Componenta\Session\Storage\ArraySessionStorage;
use Componenta\Session\Storage\FileSessionStorage;
use Componenta\Session\Storage\VersionedSessionStorageInterface;

// Both revisions use the same installed dependencies and benchmark code.
function loadSource(string $directory): void
{
    require dirname(__DIR__) . '/vendor/autoload.php';
    $source = realpath($directory);
    if ($source === false) {
        throw new RuntimeException('Session source directory is unavailable.');
    }
    spl_autoload_register(static function (string $class) use ($source): void {
        $prefix = 'Componenta\\Session\\';
        if (str_starts_with($class, $prefix)) {
            require $source . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix))) . '.php';
        }
    }, prepend: true);
    $actual = (new ReflectionClass(FileSessionStorage::class))->getFileName();
    if ($actual === false || realpath($actual) !== realpath($source . '/Storage/FileSessionStorage.php')) {
        throw new RuntimeException('Wrong Session implementation loaded.');
    }
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function tick(): int|float
{
    $time = hrtime(true);
    if ($time === false) {
        throw new RuntimeException('Monotonic timer unavailable.');
    }
    return $time;
}

/** @param list<float> $samples */
function report(string $scenario, array $samples, float $seconds, int $committed, int $conflicts = 0): void
{
    sort($samples, SORT_NUMERIC);
    $n = count($samples);
    check($n > 0 && $seconds > 0, 'Empty measurement.');
    $quantile = static fn (float $p): float => $samples[max(0, (int) ceil($n * $p) - 1)];
    echo 'BENCH ', json_encode([
        'label' => getenv('SESSION_BENCH_LABEL') ?: 'local',
        'scenario' => $scenario,
        'php' => PHP_VERSION,
        'samples' => $n,
        'p50_us' => round($quantile(0.50), 2),
        'p95_us' => round($quantile(0.95), 2),
        'p99_us' => round($quantile(0.99), 2),
        'attempts_per_s' => round($n / $seconds, 1),
        'committed_per_s' => round($committed / $seconds, 1),
        'committed' => $committed,
        'conflicts' => $conflicts,
        'elapsed_s' => round($seconds, 6),
    ], JSON_THROW_ON_ERROR), PHP_EOL;
}

function measure(string $name, int $count, int $warmup, Closure $operation): void
{
    for ($i = 0; $i < $warmup; $i++) {
        $operation();
    }
    $samples = [];
    $start = tick();
    for ($i = 0; $i < $count; $i++) {
        $before = tick();
        $operation();
        $samples[] = (tick() - $before) / 1000;
    }
    report($name, $samples, (tick() - $start) / 1000000000, $count);
}

function withDirectory(Closure $operation): void
{
    $directory = sys_get_temp_dir() . '/componenta-session-bench-' . bin2hex(random_bytes(12));
    check(mkdir($directory, 0700), 'Unable to create benchmark directory.');
    try {
        $operation($directory);
    } finally {
        foreach (glob($directory . '/*') ?: [] as $path) {
            unlink($path);
        }
        rmdir($directory);
    }
}

function singleProcess(): void
{
    withDirectory(static function (string $directory): void {
        $store = new FileSessionStorage($directory);
        $id = new SessionId('benchmark');
        $data = str_repeat('x', 1024);
        $store->write($id, $data, 600);
        measure('file.read_1k', 1500, 100, static function () use ($store, $id, $data): void {
            check($store->read($id) === $data, 'Read returned a different payload.');
        });
        $revision = $store->readVersioned($id)?->revision;
        check($revision !== null, 'Missing revision.');
        measure('file.cas_1k', 1000, 100, static function () use ($store, $id, $data, &$revision): void {
            $next = $store->compareAndWrite($id, $revision, $data, time() + 600);
            check($next !== null && $next !== $revision, 'CAS failed.');
            $revision = $next;
        });
        check($store->read($id) === $data, 'CAS corrupted the payload.');

        foreach (['array' => new ArraySessionStorage(), 'file' => $store] as $name => $backend) {
            $manager = new SessionManager($backend);
            $session = $manager->start();
            $session->data->set('value', $data);
            $session->data->set('count', 0);
            $manager->save($session);
            $id = $session->id;
            measure($name . '.manager_cycle_1k', 1000, 100, static function () use ($manager, $id, $data): void {
                $session = $manager->start($id);
                check($session->id->equals($id) && $session->data->getString('value') === $data, 'Session resume failed.');
                $session->data->increment('count');
                $manager->save($session);
            });
            check($manager->start($id)->data->getInt('count') === 1100, 'Lost manager update.');
        }
    });

    withDirectory(static function (string $directory): void {
        $clock = new FrozenClock('2030-01-01T00:00:00Z', 'UTC');
        $store = new FileSessionStorage($directory, clock: $clock);
        for ($i = 0; $i < 1000; $i++) {
            $store->write(new SessionId('live-' . $i), 'live', 60);
        }
        measure('file.gc_1000_live', 25, 2, static function () use ($store): void {
            check($store->gc(60) === 0, 'GC deleted a live record.');
        });
        $samples = [];
        for ($round = 0; $round < 5; $round++) {
            $clock->advance('+60 seconds');
            if ($round > 0) {
                for ($i = 0; $i < 1000; $i++) {
                    $store->write(new SessionId('expired-' . $i), 'expired', 1);
                }
                $clock->advance('+1 second');
            }
            $start = tick();
            check($store->gc(60) === 1000, 'GC failed to remove the full expired batch.');
            $samples[] = (tick() - $start) / 1000;
        }
        report('file.gc_1000_expired', $samples, array_sum($samples) / 1000000, count($samples));
    });
}

function worker(string $directory, string $id, int $count): void
{
    $store = new FileSessionStorage($directory);
    $key = new SessionId($id);
    echo "ready\n";
    fflush(STDOUT);
    check(fgets(STDIN) === "go\n", 'Worker synchronization failed.');
    $samples = [];
    $committed = $conflicts = 0;
    for ($i = 0; $i < $count; $i++) {
        $before = tick();
        $record = $store->readVersioned($key);
        check($record !== null, 'Counter disappeared.');
        $next = $store->compareAndWrite($key, $record->revision, (string) ((int) $record->data + 1), time() + 600);
        if ($next === null) {
            $conflicts++;
        } else {
            $committed++;
        }
        $samples[] = (tick() - $before) / 1000;
    }
    echo json_encode(['samples' => $samples, 'committed' => $committed, 'conflicts' => $conflicts], JSON_THROW_ON_ERROR), PHP_EOL;
}

function concurrent(string $source, int $workers, bool $shared, int $iterations = 1000): void
{
    withDirectory(static function (string $directory) use ($source, $workers, $shared, $iterations): void {
        $store = new FileSessionStorage($directory);
        $keys = [];
        for ($i = 0; $i < $workers; $i++) {
            $key = $shared ? 'shared' : 'worker-' . $i;
            $keys[$key] = new SessionId($key);
        }
        foreach ($keys as $id) {
            $store->write($id, '0', 600);
        }
        $children = [];
        try {
            for ($i = 0; $i < $workers; $i++) {
                $key = $shared ? 'shared' : 'worker-' . $i;
                $process = proc_open(
                    [PHP_BINARY, '-d', 'opcache.enable_cli=0', __FILE__, '--worker', $source, $directory, $key, (string) $iterations],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                );
                check(is_resource($process), 'Cannot start benchmark worker.');
                $children[$i] = [$process, $pipes];
                stream_set_timeout($pipes[1], 30);
                stream_set_timeout($pipes[2], 30);
                check(fgets($pipes[1]) === "ready\n", 'Worker failed to initialize.');
            }
            $start = tick();
            foreach ($children as [$process, $pipes]) {
                check(fwrite($pipes[0], "go\n") === 3, 'Worker failed to start.');
                fflush($pipes[0]);
            }
            $samples = [];
            $committed = $conflicts = 0;
            foreach ($children as $index => [$process, $pipes]) {
                $line = fgets($pipes[1]);
                check(is_string($line), 'Worker result missing or timed out.');
                $result = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                check(count($result['samples']) === $iterations && $result['committed'] + $result['conflicts'] === $iterations, 'Invalid worker result.');
                array_push($samples, ...$result['samples']);
                $committed += $result['committed'];
                $conflicts += $result['conflicts'];
                check(stream_get_contents($pipes[1]) === '' && !stream_get_meta_data($pipes[1])['timed_out'], 'Worker output incomplete.');
                check(stream_get_contents($pipes[2]) === '' && !stream_get_meta_data($pipes[2])['timed_out'], 'Worker diagnostic output.');
                foreach ($pipes as $pipe) {
                    fclose($pipe);
                }
                unset($children[$index]);
                check(proc_close($process) === 0, 'Worker exited unsuccessfully.');
            }
            $seconds = (tick() - $start) / 1000000000;
            $sum = 0;
            foreach ($keys as $id) {
                $data = $store->read($id);
                check($data !== null, 'Final counter missing.');
                $sum += (int) $data;
            }
            check($sum === $committed, 'Lost update or duplicated commit.');
            check($committed + $conflicts === $workers * $iterations, 'Invalid attempt count.');
            check($shared || $conflicts === 0, 'Independent keys produced conflicts.');
            report('file.concurrent_' . ($shared ? 'shared_' : 'independent_') . $workers, $samples, $seconds, $committed, $conflicts);
        } finally {
            foreach ($children as [$process, $pipes]) {
                proc_terminate($process, 9);
                foreach ($pipes as $pipe) {
                    fclose($pipe);
                }
                proc_close($process);
            }
        }
    });
}

try {
    if (($argv[1] ?? '') === '--worker') {
        loadSource($argv[2]);
        worker($argv[3], $argv[4], (int) $argv[5]);
        exit(0);
    }
    $source = realpath($argv[1] ?? dirname(__DIR__) . '/src');
    check($source !== false, 'Invalid source directory.');
    loadSource($source);
    singleProcess();
    if (DIRECTORY_SEPARATOR !== '/' || !function_exists('proc_open')) {
        throw new RuntimeException('The concurrent benchmark requires POSIX process pipes.');
    }
    foreach ([1, 4, 8] as $workers) {
        concurrent($source, $workers, false);
        if ($workers > 1) {
            concurrent($source, $workers, true);
        }
    }
} catch (Throwable $failure) {
    fwrite(STDERR, $failure::class . ': ' . $failure->getMessage() . PHP_EOL);
    exit(1);
}
