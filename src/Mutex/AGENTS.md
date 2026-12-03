# Mutex module (`Emorfiq\Mutex`)

A framework-independent distributed mutex. The scheduler depends only on the Domain interfaces; backends live in Infrastructure.

## Contract

- `Mutex::tryAcquire(LockName): ?Lock` never blocks; it returns `null` when another owner (or this owner already) holds the name.
- `Mutex::acquire(LockName, int $timeoutMs): ?Lock` waits up to the timeout and returns `null` when it expires; a backend may round the wait up to its granularity (MySQL: whole seconds). `0` behaves like `tryAcquire`; a negative timeout throws `\InvalidArgumentException`.
- `LockName` is 1-200 characters of `[A-Za-z0-9._:-]` and is case-sensitive. Backend limits (for example MySQL's 64 characters) are the adapter's problem.
- `Lock::isHeld()` asks the backend whether this owner still holds the lock. It throws `MutexUnavailable` when the backend cannot be reached or cannot answer; a backend whose lock dies with its connection returns `false` once that connection is lost (MySQL: only error 2006, 2013 or 4031 mean loss; any other failed ownership query throws and leaves the handle usable, so a later `isHeld()`, `refresh()` or `release()` can still succeed). Callers must handle both.
- `Lock::refresh()` extends the lease (Redis) or verifies the connection (MySQL). It throws `LockLost` when this owner no longer holds the lock, including after `release()`, and `MutexUnavailable` on a transient backend failure (the lock may still be held; callers may retry).
- `Lock::release()` is owner-checked and idempotent: it never releases someone else's lock and never throws when called twice.
- A `Lock` handle represents exactly one acquisition. After `release()` or loss it never affects a later holder of the same name, even one acquired through the same `Mutex` instance: `isHeld()` is false, `refresh()` throws `LockLost`, `release()` does nothing.
- `MutexUnavailable` means the backend cannot be reached; `tryAcquire`, `acquire`, `refresh`, `release` and `isHeld` may throw it (on MySQL `tryAcquire`/`acquire` also when the ownership check of a lock already held on the same connection fails). All exceptions extend `MutexException`.

## Adding a backend

A new backend must have a test class that extends `tests/Contract/Mutex/MutexContractTestCase` and implements `createMutex()`. Every call must return an owner that competes for the same locks (a separate connection for database backends). `tests/Support/Mutex/InMemoryMutex` is the reference implementation for unit tests.

## Backends

- MySQL: a dedicated PDO connection, never Laravel's, so app reconnects or transactions cannot drop locks. `GET_LOCK` with the timeout rounded up to whole seconds, ownership via `IS_USED_LOCK(name) = CONNECTION_ID()`. Every name is hashed as sha1 of the database name, a NUL byte and the exact name bytes (case-sensitive, 40 characters, scoped to the schema). One connection may hold a name only once, even across several `MySqlMutex` instances.
- Redis: `SET mutex:<name> token NX PX ttl` (default 30 000 ms, refreshed by the supervisor every 10 000 ms) with a fresh random token per acquisition; release, refresh and `isHeld` compare that token, so an expired or released handle never affects a later holder. Release and refresh are compare-and-delete / compare-and-pexpire Lua scripts. phpredis reconnects silently after `close()` or a killed connection, so only a connection that cannot be established (or a reported error) surfaces as `MutexUnavailable`. It needs a dedicated plain `\Redis` client (no serializer).

## Layers

Deptrac enforces: Domain imports nothing, Infrastructure imports only Domain, and Laravel is allowed only in `Infrastructure/Laravel`.
