# Scheduling module (`Emorfiq\Scheduling`)

Framework-independent scheduling model; Laravel only wires it in `Infrastructure/Laravel`. Design: `docs/superpowers/specs/2026-12-03-scheduler-mutex-design.md` section 6.2.

## Flow

- `schedule:run` (Laravel, every minute) finds due tasks and starts one supervisor per task and slot, as a foreground event whose shell command `(… &)` detaches it; never use `runInBackground()` (it adds a `schedule:finish` boot per task) or after-callbacks (they would run right after the start). Every backend follows the contract in Application: `ScheduleRun` (one slot per pass; skip a task once `isStillCurrent()` is false) and `SupervisorCommand` (`scheduler:run-task <id> <slot>`).
- `scheduler:run-task` (supervisor) claims the slot in the `RunLedger`, takes the overlap mutex, spawns the worker and keeps the lock alive. `TaskSupervisor` rejects a poll or refresh interval below 1 ms when it is built, before any claim. Before building the supervisor `RunTaskCommand` sets `mysqlnd.net_read_timeout` of its own process to `scheduler.mysql.read_timeout_s` (default 15 s, at least 5 s), so a query on a silently dead MySQL connection fails instead of hanging; the worker is a separate process and keeps the default. On SIGTERM, SIGINT, SIGQUIT or SIGHUP `RunTaskCommand` only sets the `ShutdownFlag`; the supervisor then stops the worker, records `Failed` with the fixed label `interrupted by shutdown` (`RunFailure::interrupted()`) and releases the lock. A shutdown requested before the claim leaves the slot unclaimed and returns `SkippedShutdown` (no row, exit 1). A failing `claim()` is logged (`Task run claim failed`) and rethrown; without a `RunId` nothing can be recorded (an INSERT that committed before its reply was lost leaves an open row).
- `scheduler:execute-job` (worker) builds the `Job` and calls `run(JobContext)` in its own process. On failure it logs the exception with its trace (PSR-3, `error`) and ends stderr with `WorkerProtocol::FAILURE_MARKER` and the exception class, which `ProcessWorker::failureClass()` reads back and accepts only for an existing `Throwable` class outside `Facades\` (`RunFailure` checks only the format).
- The supervisor records the final `RunOutcome` in the ledger. It logs the worker's scrubbed stderr tail (valid UTF-8 without C0/C1 controls other than tab, U+2028/U+2029, bidi controls or ANSI sequences) as a list of lines (context `stderr`), never as one string, so a job cannot forge or visually reorder log records.

## Adding a task

1. Create a class implementing `Job` (`run(JobContext $context): void`); it learns its `TaskId` and `ScheduledSlot` from the context.
2. Add an entry to `config/scheduler-tasks.php` with keys `id`, `cron`, `job` and optionally `timezone` (default UTC) and `prevent_overlap` (a boolean; true when the key is absent, `null` is rejected); unknown keys are rejected.

`ScheduledTask` rejects a job that is not an existing `Job` class. `TaskRegistry` rejects duplicate ids. Config tasks are deferred (`TaskRegistry::defer()`): every process checks shape, types, ids and timezones of all definitions, but the cron expression and job class only of the tasks it builds; `get()` builds one task, `all()` (schedule:run, schedule:list) builds every task before anything is started.

## Slots

- A `ScheduledSlot` is a UTC minute (`2026-12-03T08:00Z`); seconds and microseconds are dropped.
- A task runs at most once per slot across all hosts: the `RunLedger::claim()` returns `null` for the host that lost.
- Tasks may use another timezone; the slot is still UTC, so a clock change can produce two slots or none (spec section 7a).

## Outcomes (`RunOutcome`)

- `Succeeded`: the job finished without error.
- `Failed`: the job threw, its worker died or its supervisor was asked to stop after the claim (`interrupted by shutdown`); `RunLedger::finish()` takes only a `RunFailure` (an exception class and/or exit code, or the fixed label of an interrupted run; nothing else fits the type), never stderr or messages (they go to the log).
- `SkippedAlreadyClaimed`: another host claimed the same task and slot.
- `SkippedOverlap`: the previous run of the task still holds its mutex (`preventOverlap`).
- `SkippedShutdown`: the supervisor was asked to stop before it claimed the slot, which stays free for other hosts.

Only `Succeeded`, `Failed` and `SkippedOverlap` are recorded in the ledger (`RunOutcome::isPersisted()`); `SkippedAlreadyClaimed` and `SkippedShutdown` are only returned. `RunLedger::finish()` throws `\InvalidArgumentException` for an outcome that is not persisted, a `Failed` without a `RunFailure` or a `Succeeded`/`SkippedOverlap` with one; every ledger checks this with `RunOutcome::assertRecordable()` before writing.

## Retention

`scheduler:prune-runs {--days=} {--batch=}` and the job `App\Jobs\Scheduled\PruneRunHistory` (task `scheduler.prune-runs`, daily 03:15 UTC) call `RunHistoryRetention`, which deletes every run whose slot is older than `scheduler.retention.days` (default 90, 1 to 36 500) through the `RunHistoryPruner` port, in batches of `scheduler.retention.batch_size` (100 to 50 000); `MySqlRunHistoryPruner` deletes by primary-key ranges in autocommit batches with an optional `scheduler.retention.pause_ms` between them. A batch is an id range of that width, so at most that many rows (losing claims leave id gaps); after a batch that deletes nothing the pruner jumps to the next old id. It never deletes runs of the last day by the database's clock (`UTC_TIMESTAMP()`), whatever the host clock says. `PruneRunsCommand` builds the retention inside its `try`, so invalid options and an invalid `scheduler.retention.*` setting both exit with 2 and a one-line error.

## Tests

- `tests/Unit/Scheduling` covers the Domain, the Application layer (with fakes from `tests/Support`) and the service-free Infrastructure classes; it needs no services.
- Ledger and Laravel adapters are tested in `tests/Integration` (MySQL, Redis); real processes in `tests/EndToEnd`.
- Test jobs live in `tests/Support/Scheduling/Jobs` (unit tests) and `tests/EndToEnd/Fixtures/Jobs` (the tasks of `tests/EndToEnd/Fixtures/tasks.php`, run by real workers).

## Layers

Deptrac: Scheduling Domain imports only `Cron\` (dragonmantank/cron-expression) and never `Emorfiq\Mutex`; the mutex is used through its Domain interfaces from Application. `Infrastructure/Laravel` also sees only the mutex's Domain: choosing and configuring the backend, including checking the supervisor's refresh interval against it, belongs to `MutexServiceProvider`.
