#!/usr/bin/env python3
"""Targeted contract mutations; this is not a whole-project mutation score."""
import json
import os
from pathlib import Path
import subprocess
import tempfile
import xml.etree.ElementTree as ET

ROOT = Path(__file__).resolve().parents[1]
MUTANTS = json.loads("[[\"json-depth-decoder\",\"src/Serializer/JsonSerializer.php\",\"$this->maxDepth + 1, JSON_THROW_ON_ERROR\",\"$this->maxDepth, JSON_THROW_ON_ERROR\"],[\"json-output-limit\",\"src/Serializer/JsonSerializer.php\",\"            $this->assertSize($encoded);\",\"            // mutation: no encoded-size check\"],[\"json-input-limit\",\"src/Serializer/JsonSerializer.php\",\"            $this->assertSize($data);\",\"            // mutation: no incoming-size check\"],[\"array-cas-revision\",\"src/Storage/ArraySessionStorage.php\",\"$this->readAt($id, $now)?->revision !== $expectedRevision\",\"false\"],[\"array-cas-deadline\",\"src/Storage/ArraySessionStorage.php\",\"if ($this->readAt($id, $now)?->revision !== $expectedRevision\\n            || $expiresAt <= $now)\",\"if ($this->readAt($id, $now)?->revision !== $expectedRevision)\"],[\"array-rotation-invalidation\",\"src/Storage/ArraySessionStorage.php\",\"        $this->destroy($oldId);\",\"        // mutation: old credential remains valid\"],[\"file-cas-revision\",\"src/Storage/FileSessionStorage.php\",\"$this->readRecord($path)?->revision !== $expectedRevision\",\"false\"],[\"file-cas-deadline\",\"src/Storage/FileSessionStorage.php\",\"if ($this->readRecord($path)?->revision !== $expectedRevision\\n                || $expiresAt <= $this->clock->now()->getTimestamp())\",\"if ($this->readRecord($path)?->revision !== $expectedRevision)\"],[\"file-rotation-invalidation\",\"src/Storage/FileSessionStorage.php\",\"                $this->delete($old);\",\"                // mutation: old credential remains valid\"],[\"file-payload-bound\",\"src/Storage/FileSessionStorage.php\",\"if (strlen($data) > $this->maxPayloadBytes)\",\"if (false)\"],[\"manager-id-adoption\",\"src/SessionManager.php\",\"($excluded === null || !$excluded->equals($id)) && !$this->storage->exists($id)\",\"!$this->storage->exists($id)\"],[\"manager-reentrant-revoke\",\"src/SessionManager.php\",\"$session !== $owner && $state['id']->equals($id) && isset($this->busy[$session])\",\"false\"],[\"manager-absolute-cap\",\"src/SessionManager.php\",\"$expiresAt = min($absolute, $idle);\",\"$expiresAt = $idle;\"],[\"response-reserved-name\",\"src/Middleware/SessionMiddleware.php\",\"        $this->cookieManager->assertUnstaged($response, $this->cookieOptions);\",\"        // mutation: allow downstream cookie\"],[\"response-cache-policy\",\"src/Middleware/SessionMiddleware.php\",\"->withHeader('Cache-Control', 'no-store, private')\",\"\"],[\"flash-consumption\",\"src/SessionData.php\",\"unset($this->flashCurrent[$type], $this->flashNew[$type]);\",\"unset($this->flashCurrent[$type]);\"],[\"flash-order\",\"src/SessionData.php\",\"array_merge($messages, $this->flashNew[$type] ?? [])\",\"array_merge($this->flashNew[$type] ?? [], $messages)\"],[\"null-attribute-presence\",\"src/SessionData.php\",\"return array_key_exists($key, $this->attributes);\",\"return isset($this->attributes[$key]);\"],[\"file-source-expiration-at-publication\",\"src/Storage/FileSessionStorage.php\",\"return $expiresAt > $now && ($liveSource === null || ($source !== null && $source['mtime'] > $now));\",\"return $expiresAt > $now;\"],[\"file-output-expiration-at-publication\",\"src/Storage/FileSessionStorage.php\",\"return $expiresAt > $now && ($liveSource === null || ($source !== null && $source['mtime'] > $now));\",\"return $liveSource === null || ($source !== null && $source['mtime'] > $now);\"],[\"file-gc-recheck-after-lock\",\"src/Storage/FileSessionStorage.php\",\"if ($stat === null || $stat['mtime'] > $this->clock->now()->getTimestamp()) {\\n                    return 0;\",\"if ($stat === null) {\\n                    return 0;\"],[\"file-gc-skip-busy-record\",\"src/Storage/FileSessionStorage.php\",\"}, skipBusy: true) ?? 0;\",\"}, skipBusy: false) ?? 0;\"],[\"file-gc-skip-busy-staging\",\"src/Storage/FileSessionStorage.php\",\"fn () => $this->delete($path), skipBusy: true);\",\"fn () => $this->delete($path), skipBusy: false);\"],[\"file-lock-timeout-category\",\"src/Storage/FileSessionStorage.php\",\"if ($remaining <= 0) {\\n                throw new StorageLockTimeoutException\",\"if ($remaining <= 0) {\\n                throw new StorageException\"],[\"file-reject-unsafe-record\",\"src/Storage/FileSessionStorage.php\",\"        $this->assertWritableDestination($path);\\n        $stat = $this->stat($path);\",\"        $stat = $this->stat($path);\"],[\"array-rotation-deadline\",\"src/Storage/ArraySessionStorage.php\",\"|| $this->readAt($newId, $now) !== null\\n            || $expiresAt <= $now\",\"|| $this->readAt($newId, $now) !== null\"],[\"native-close-poisons-adapter\",\"src/Storage/NativeSessionHandler.php\",\"                    $this->unusable = true;\",\"                    // mutation: adapter remains usable\"],[\"manager-destroyed-save-noop\",\"src/SessionManager.php\",\"            if ($state['destroyed']) {\\n                return;\\n            }\\n\\n            $now = $this->clock->now();\",\"            $now = $this->clock->now();\"],[\"array-stale-payload-snapshot\",\"src/Storage/ArraySessionStorage.php\",\"        return $this->readAt($id, $this->clock->now()->getTimestamp());\",\"        $before = $this->sessions[$id->value] ?? null;\\n        $record = $this->readAt($id, $this->clock->now()->getTimestamp());\\n        return $before !== null && $record !== null ? new SessionRecord($before['data'], $record->revision) : $record;\"],[\"manager-reject-future-stored-activity\",\"src/SessionManager.php\",\"if ($session->metadata->lastUsedAt->getTimestamp() > $now->getTimestamp()) {\",\"if (false) {\"],[\"manager-reject-future-activity-before-save\",\"src/SessionManager.php\",\"if ($metadata['last_used_at'] > $now->getTimestamp()) {\",\"if (false) {\"]]")


def run_suite():
    with tempfile.TemporaryDirectory() as tmp:
        report = Path(tmp) / "junit.xml"
        process = subprocess.run(
            ["php", "-d", "opcache.enable_cli=0", "vendor/bin/phpunit",
             "--cache-directory", str(Path(tmp) / "cache"), "--log-junit", str(report)],
            cwd=ROOT, env={**os.environ, "XDEBUG_MODE": "off"},
            stdout=subprocess.PIPE, stderr=subprocess.STDOUT,
            text=True, timeout=120,
        )
        if not report.is_file():
            raise RuntimeError("No JUnit report:\n" + process.stdout[-4000:])
        cases = list(ET.parse(report).iter("testcase"))
        executed = {(c.get("classname"), c.get("name")) for c in cases
                    if c.find("skipped") is None}
        failures = [c for c in cases if c.find("failure") is not None or c.find("error") is not None]
        if not executed or len(executed) != sum(c.find("skipped") is None for c in cases):
            raise RuntimeError("Empty or nonunique test report")
        return process, executed, failures


def main():
    baseline, expected, failures = run_suite()
    if baseline.returncode != 0 or failures:
        raise RuntimeError("Baseline failed:\n" + baseline.stdout[-4000:])

    killed = []
    survived = []
    for name, relative, before, after in MUTANTS:
        path = ROOT / relative
        original = path.read_bytes()
        newline = b"\r\n" if b"\r\n" in original else b"\n"
        old = before.encode().replace(b"\n", newline)
        new = after.encode().replace(b"\n", newline)
        if original.count(old) != 1:
            raise RuntimeError("Mutation anchor changed: " + name)
        try:
            path.write_bytes(original.replace(old, new, 1))
            syntax = subprocess.run(["php", "-l", str(path)], capture_output=True, text=True)
            if syntax.returncode != 0:
                raise RuntimeError("Invalid mutant: " + name)
            result, executed, failed = run_suite()
            if executed != expected:
                raise RuntimeError("Mutant changed executed test set: " + name)
            if result.returncode == 0 and not failed:
                survived.append(name)
                print("SURVIVED " + name, flush=True)
            elif result.returncode in (1, 2) and failed:
                killed.append(name)
                print("KILLED " + name + " by " + str(failed[0].get("name")), flush=True)
            else:
                raise RuntimeError("Inconclusive mutant " + name + ":\n" + result.stdout[-4000:])
        finally:
            path.write_bytes(original)

    print(f"Contract mutants: {len(killed)}/{len(MUTANTS)} killed; {len(survived)} survived")
    return int(bool(survived))


if __name__ == "__main__":
    raise SystemExit(main())
