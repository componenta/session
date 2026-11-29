# Componenta Session

Framework-agnostic session management for PHP 8.4+: session ids, session data, metadata, storage, serialization, cookies, manager lifecycle, and PSR-15 middleware.

Use this package when the application needs explicit session control instead of relying directly on PHP's global `$_SESSION` state.

## Installation

```bash
composer require componenta/session
```

## Requirements

- PHP 8.4+
- PSR-7 / PSR-15 for middleware integration

## Related Packages

| Package | Why it matters here |
|---|---|
| `componenta/auth` | Uses session ids for session authentication. |
| `psr/http-message` / `psr/http-server-middleware` | Session middleware reads cookies from PSR-7 requests and writes cookies to PSR-7 responses. |
| `componenta/pipeline` | Runs `SessionMiddleware` in the HTTP middleware chain. |

## Session Data

`SessionData` stores attributes and flash messages.

```php
use Componenta\Session\SessionData;

$data = new SessionData(['user_id' => 42]);

$data->getInt('user_id');     // 42
$data->set('theme', 'dark');
$data->pull('theme');         // "dark" and removes it
$data->only('user_id');
$data->except('csrf_token');
```

Typed getters throw `AttributeNotFoundException` when a required key is missing and `AttributeTypeMismatchException` when a value has the wrong type.

Flash messages are meant for the next request:

```php
$data->flash('success', 'Saved');
$data->peekFlashes('success'); // keeps messages
$data->getFlashes('success');  // reads and removes messages
```

## Session Identity

```php
use Componenta\Session\SessionId;

$id = new SessionId('abc123');
(string) $id; // abc123
```

Empty ids are rejected. `SessionIdGenerator` creates new ids for fresh and regenerated sessions using `componenta/random-token`. Its length argument is the raw random byte count (32 by default); the resulting ID is lowercase hexadecimal.

## Lifecycle Manager

`SessionManager` coordinates storage and serialization.

```php
use Componenta\Session\SessionManager;

$manager = new SessionManager($storage);

$session = $manager->start($id);
$session->data->set('user_id', 42);

$manager->save($session);
$manager->regenerate($session, deleteOld: true);
$manager->destroy($session);
```

`start(null)` creates a new session. `start($id)` reads existing storage and hydrates metadata/data. Broken serialized payloads surface as `SessionException`.

## Storage And Serialization

Storage is abstracted by `SessionStorageInterface`:

- `ArraySessionStorage`: in-memory storage for simple runtime/test use.
- `FileSessionStorage`: file-backed storage.
- `NativeSessionHandler`: bridge to native PHP session handling.

Serialization is abstracted by `SessionSerializerInterface`:

- `PhpSerializer`
- `JsonSerializer`

JsonSerializer is the default. It accepts JSON-compatible arrays and scalar values, rejects objects/resources, nonfinite numbers, invalid UTF-8, cycles and excessive nesting. It does not preserve PHP reference identity. Use an explicit PhpSerializer only for trusted legacy data, including binary strings or required PHP objects. PHP unserialize() is not safe for untrusted data even with allowed_classes=false (including enum loading). Never fall back to PHP deserialization of an unrecognized JSON payload. Migrate or invalidate old sessions before switching formats.

## Cookies And Middleware

`SessionCookieManager` reads and writes session cookies using `SessionCookieOptions` and `SameSite`.

`SessionMiddleware` integrates the manager with a PSR-15 pipeline: it reads the request cookie, starts the session, attaches session state, delegates to the next handler, then persists the session and emits the cookie.

## Configuration

`SessionConfig` controls TTL and garbage-collection settings. Storage implementations may use these values differently, but the manager always passes TTL on save and `gcMaxLifetime` on cleanup.

## Cookie and storage migration

Incoming Cookie fields take precedence over parsed parameters; duplicate names and malformed fields are rejected. The session-cookie manager defaults to aggregate wire limits of 16 KiB, 256 pairs and 32 fields, and 512 decoded bytes per identifier (configurable). Values are percent-decoded once, never decoded again from a parsed map. For a transition from the old form-encoded custom IDs, explicitly use `new SessionCookieManager(legacyFormEncodedValues: true)`; new writes always use percent encoding. Standard lowercase hex IDs are unaffected.

Unknown or expired session IDs no longer create sessions with a client-supplied identifier. File storage keeps existing safe lower-case IDs (up to 128 bytes); other opaque IDs use a disjoint bounded SHA-256 key. Legacy files for nonstandard IDs must be migrated securely or sessions reissued. The storage directory must be private to the application. File and array reads reject expired entries without relying on garbage collection; the native-handler adapter delegates expiry policy to its backend.

## Concurrent requests and migration

File and array storage implement VersionedSessionStorageInterface. SessionManager uses an opaque revision captured by start(), and checks it on save() and regenerate(). A concurrent write, deletion or expiry rejects a stale operation with SessionConflictException instead of overwriting or resurrecting data. A newly generated ID is created only if absent. Do not transfer managed session objects between managers or assign their ID directly; use regenerate(). Regeneration persists the new record before invalidating the old ID; the in-memory ID changes only after storage succeeds. Explicit destruction is idempotent, and SessionMiddleware expires the cookie rather than saving a destroyed session. Custom managers may implement SessionLifecycleInterface to participate in this behavior.

File storage uses bounded, stable striped lock files, ordered locking for rotation, and same-directory atomic rename of a complete versioned payload with its expiration timestamp. Locks are not held across HTTP requests. Do not remove the lock files while workers are active. Use a private local directory, cooperating processes with the same storage format and non-overlapping prefixes; this is not a distributed lock or protection against hostile directory modifications. Rotation is synchronized but not a power-loss-atomic transaction spanning two files; a crash before the old record is removed may leave an unexposed new record until its TTL. Legacy files are readable and migrate on first write. New files have a reserved NUL-prefixed format marker followed by a revision and payload; do not mix old and new writers during rollout. Custom raw payloads beginning with that marker require explicit migration. The old implementation cannot read the new format. For file and array storage, absolute per-record expiry is authoritative; gcMaxLifetime is validated but only passed as an age limit to backends such as NativeSessionHandler that use it. Native and custom nonversioned storage do not provide revision conflict guarantees. Inject the same PSR-20 clock in the manager and storage for deterministic lifecycle and expiry.
