# Componenta Session

Explicit server-side session lifecycle for 64-bit PHP 8.4+. No global session state.
The manager requires a versioned store; ordinary read/write backends cannot
silently opt out of concurrency protection.

## Installation

```bash
composer require componenta/session
```

## Public API

| Type | Responsibility |
|---|---|
| SessionManagerInterface | Start, save, regenerate, revoke and inspect managed sessions. |
| SessionInterface | Read-only ID and mutable request-scoped data. |
| SessionConfig | Idle lifetime, absolute lifetime and GC policy. |
| VersionedSessionStorageInterface | Compare-and-write and rotation with revision validation. |
| FileSessionStorage | Local private files, bounded reads and cooperative locking. |
| ArraySessionStorage | In-memory storage for tests and single-process use. |
| SessionSerializerInterface | Payload representation; JSON by default. |
| SessionCookieManagerInterface | Incoming and outgoing cookie handling. |
| SessionMiddleware | PSR-15 integration and cache policy. |

## Lifecycle and storage

- start(?SessionId): SessionInterface resumes only a live record with valid
  metadata, or allocates a new cryptographically random ID without adopting
  an unknown client ID. The new ID is not persisted until save or regenerate.
- save(SessionInterface): void checks the revision; a stale, expired or
  revoked record cannot be silently overwritten. A destroyed managed session
  is not saved.
- regenerate(SessionInterface): void publishes a new ID and invalidates the
  old ID; it preserves the original absolute lifetime. Use at privilege
  transitions, before granting elevated authority.
- destroy(SessionInterface): void revokes the managed persisted ID and clears
  local data. destroyMany(SessionId ...): void explicitly revokes named IDs.
- isDestroyed(SessionInterface): bool reports local lifecycle state.
- gc(): int removes expired records; file and array backends use the
  stored absolute expiry, not a second age calculation.

Configure idle lifetime (ttl, 3600 seconds by default), absoluteLifetime
(86400 seconds by default), gcMaxLifetime and gcProbability for the application's
risk model. Both idle and absolute limits are enforced when resuming a session.
Use a shared PSR-20 clock for deterministic expiry. Stored or locally changed
activity timestamps in the future are rejected; a backwards wall-clock
adjustment can temporarily make a session unusable. Synchronize worker clocks. Conditional writes and rotation accept an absolute Unix expiration timestamp
in seconds; the deadline is not recalculated after acquiring storage locks.
The low-level unconditional write retains a relative TTL in seconds.
A conflict is reported as
SessionConflictException; do not blindly retry a handler with side effects.

File storage holds stable striped locks only during storage operations and
uses same-directory publication. Lock acquisition has a monotonic wait budget
(lockWaitMilliseconds, 2000 ms by default; 0 means one nonblocking attempt).
Rotation shares one wait budget across both stripes. Timeout raises
StorageLockTimeoutException; it is not an absent record or a revision conflict.
GC skips busy stripes and checks expired candidates again under the lock;
its returned count is the number actually deleted in this pass. Revision checks protect against lost writes
and stale restoration, not against already executed application side effects.
Rotation is synchronized, but not a power-loss-atomic two-file transaction.
All processes must use the same format and a private local filesystem. On POSIX,
the directory must have no group or other permission bits; use 0700. On Windows,
configure private ACLs externally. Do not
remove lock files while workers are active. GC cleans abandoned staging files
under their original stripe lock without counting them as expired records. Both built-in backends default to
a 1 MiB payload limit (maxPayloadBytes).

File prefixes must use 1–64 lowercase ASCII letters, digits, underscores or
hyphens. This avoids case aliases on case-insensitive filesystems that would
otherwise share a data file while using different locks. Migrate custom
uppercase prefixes offline before upgrading.
File names use SHA-256 of the ID rather than the raw bearer credential.
This limits disclosure from directory listings; it does not encrypt the
payload or protect against an attacker who can alter the private store.
Use trusted storage and appropriate filesystem access controls.

NativeSessionHandler is a standalone bridge for handlers supporting direct
open/read/write/close operations; each call closes the handler. A failed close
makes the adapter unusable; a write may already have taken effect, so do not
blindly retry it. It is not a
SessionStorageInterface implementation and provides neither per-record TTL
nor revision guarantees. Its write method takes ID and data only. Use a
versioned adapter or PHP's native session module when those facilities are
needed.

## Data and serialization

SessionData provides typed access, mutation, integer counters and flash
messages. getFlashes/getAllFlashes consume returned messages including newly
added ones; peek methods do not consume. reflash carries unconsumed current
messages forward before newly added messages.

JsonSerializer accepts arrays and JSON-compatible scalar values. It rejects
objects, resources, invalid UTF-8, nonfinite floats, recursive or overly
deep data. References are not preserved. The serializer limits encoded and
incoming JSON bytes (maxBytes, 1 MiB by default), and bounds shared-array
expansion before encoding. Configure serializer and storage limits together.
PhpSerializer is an explicit option for trusted PHP data. The empty array
is encoded as `a:0:{}`. An empty input string raises SerializationException.
Object classes are disabled by default,
but PHP unserialize() remains unsafe for untrusted input, even with an
allowlist. Do not automatically fall back from JSON to PHP serialization.

## HTTP integration

The default cookie is __Host-id, Secure, HttpOnly, Path=/, host-only,
SameSite=Lax. The incoming raw Cookie fields are authoritative; malformed
or duplicate credentials are rejected, with a 512-byte default decoded ID
limit. Configure a unique explicit name for custom scope. Same-name
conflicting outgoing scopes are rejected. SessionMiddleware reserves the
session cookie name: downstream handlers must not stage it, even with a
matching scope. Other classifiable cookies are preserved. An unchanged ID is not reissued;
persistent cookie lifetime is counted from issuance, not sliding.
The middleware marks responses no-store, private. It stages a new cookie
before an ordinary save, and runs optional GC before calling the handler.
The application owns HTTPS/HSTS, CSRF protection, privilege transitions,
rate limits and handling of out-of-order responses. No-store is not a
replacement for TLS. Do not route publicly cacheable endpoints through
stateful middleware.

## Upgrade from 1.x / earlier audit revisions

- Switch all workers together. FileSessionStorage requires a versioned record
  even at a hashed path. Reading an unversioned record raises StorageException
  and leaves the file intact. If such files are still live, migrate them offline
  before switching. Keep the payload and original expiry when adding a revision.
- New file names are always sess_~ followed by SHA-256 of the ID. Old raw-ID
  filenames are not looked up or collected. Invalidate/reissue sessions and
  securely remove old files offline, or explicitly migrate them while stopped.
- Use `Componenta\\Http\\Cookie\\SameSite` instead of the former `Componenta\\Session\\SameSite` enum.
- The default serializer changed to JSON. Existing PHP payloads must be
  migrated offline or invalidated; explicitly configure PhpSerializer only
  when the backing store is trusted and PHP data types are required.
- The default cookie name is now `__Host-id`. The constructor takes
  `SessionCookieManager($limits, $maxIdBytes, $clock)`. Remove the
  `legacyFormEncodedValues` argument. A literal `+` stays a plus, and a
  space is encoded as `%20`. Parsed PSR-7 values are already decoded.
  Persistent cookies are no longer refreshed on every request.
- Native/nonversioned backends no longer satisfy the manager. Implement the
  versioned contract; do not simulate atomicity with separate read/write calls.
- regenerate() no longer accepts deleteOld; old credentials are always
  invalidated. isDestroyed() is now part of SessionManagerInterface.
- The ID property is read-only to consumers; do not move session objects
  between managers. Generator sizes are 16–256 raw bytes (32 default).
- SessionMetadata::createdAt is immutable; corrupt metadata is rejected.
- Tune absolute and idle lifetime for the application's authentication policy.

## Verification

```bash
composer test
composer test-coverage
composer analyse
```

CI resolves published dependencies on Linux and Windows. PHP 8.4 exercises the lowest dependency graph and PHP 8.5 the latest graph.

## Standards

- OWASP Session Management Cheat Sheet: https://cheatsheetseries.owasp.org/cheatsheets/Session_Management_Cheat_Sheet.html
- PHP session security: https://www.php.net/manual/en/features.session.security.management.php
- PHP unserialize warning: https://www.php.net/manual/en/function.unserialize.php
- RFC 6265: https://www.rfc-editor.org/rfc/rfc6265.html
- RFC 9111 section 7.3: https://www.rfc-editor.org/rfc/rfc9111.html#section-7.3
- PSR-7, PSR-15 and PSR-20: https://www.php-fig.org/psr/
