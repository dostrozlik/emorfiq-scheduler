# Scheduling module (`Emorfiq\Scheduling`)

Framework-independent scheduling model; Laravel only wires it in `Infrastructure/Laravel`. Design: `docs/superpowers/specs/2026-12-03-scheduler-mutex-design.md` section 6.2. Parts marked (planned) are built in later tasks.

## Flow

- `schedule:run` (Laravel, every minute) finds due tasks and starts one supervisor per task and slot (planned).
- `scheduler:run-task` (supervisor) claims the slot in the `RunLedger`, takes the overlap mutex, spawns the worker and keeps the lock alive (planned).
- `scheduler:execute-job` (worker) builds the `Job` and calls `run(JobContext)` in its own process (planned).
- The supervisor records the final `RunOutcome` in the ledger.

## Adding a task

1. Create a class implementing `Job` (`run(JobContext $context): void`); it learns its `TaskId` and `ScheduledSlot` from the context.
2. Add an entry to `config/scheduler-tasks.php` (planned) with a `TaskId`, a `CronExpression`, the job class and optionally a timezone and `preventOverlap`.

`ScheduledTask` rejects a job that is not an existing `Job` class. `TaskRegistry` rejects duplicate ids.

## Slots

- A `ScheduledSlot` is a UTC minute (`2026-12-03T08:00Z`); seconds and microseconds are dropped.
- A task runs at most once per slot across all hosts: the `RunLedger::claim()` returns `null` for the host that lost.
- Tasks may use another timezone; the slot is still UTC, so a clock change can produce two slots or none (spec section 7a).

## Outcomes (`RunOutcome`)

- `Succeeded`: the job finished without error.
- `Failed`: the job threw or its worker died; the ledger stores the error.
- `SkippedAlreadyClaimed`: another host claimed the same task and slot.
- `SkippedOverlap`: the previous run of the task still holds its mutex (`preventOverlap`).
- `SkippedShutdown`: the supervisor was asked to stop before it claimed the slot, which stays free for other hosts.

Only `Succeeded`, `Failed` and `SkippedOverlap` are recorded in the ledger (`RunOutcome::isPersisted()`); `SkippedAlreadyClaimed` and `SkippedShutdown` are only returned. `RunLedger::finish()` throws `\InvalidArgumentException` for an outcome that is not persisted, a `Failed` without a `RunFailure` or a `Succeeded`/`SkippedOverlap` with one.

## Tests

- `tests/Unit/Scheduling` covers the Domain, the Application layer (with fakes from `tests/Support`) and the service-free Infrastructure classes; it needs no services.
- Ledger and Laravel adapters are tested in `tests/Integration` (MySQL, Redis); real processes in `tests/EndToEnd`.
- Test jobs live in `tests/Support/Scheduling/Jobs` (unit tests) and `tests/EndToEnd/Fixtures/Jobs` (the tasks of `tests/EndToEnd/Fixtures/tasks.php`, run by real workers).

## Layers

Deptrac: Scheduling Domain imports only `Cron\` (dragonmantank/cron-expression) and never `Emorfiq\Mutex`; the mutex is used through its Domain interfaces from Application. `Infrastructure/Laravel` also sees only the mutex's Domain: choosing and configuring the backend, including checking the supervisor's refresh interval against it, belongs to `MutexServiceProvider`.
