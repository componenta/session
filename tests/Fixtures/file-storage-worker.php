<?php

declare(strict_types=1);

use Componenta\Session\SessionId;
use Componenta\Session\Storage\FileSessionStorage;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

try {
    $storage = new FileSessionStorage($argv[1]);
    $id = new SessionId($argv[2]);
    $record = $storage->readVersioned($id);
    if ($record === null) {
        throw new RuntimeException('Missing initial record.');
    }
    fwrite(STDOUT, "ready\n");
    fflush(STDOUT);
    if (fgets(STDIN) !== "go\n") {
        throw new RuntimeException('Invalid synchronization signal.');
    }
    $revision = isset($argv[4])
        ? $storage->rotate($id, $record->revision, new SessionId($argv[4]), $argv[3], time() + 300)
        : $storage->compareAndWrite($id, $record->revision, $argv[3], time() + 300);
    fwrite(STDOUT, $revision === null ? "conflict\n" : "saved\n");
    fflush(STDOUT);
} catch (Throwable $error) {
    fwrite(STDERR, get_class($error) . "\n");
    exit(1);
}
