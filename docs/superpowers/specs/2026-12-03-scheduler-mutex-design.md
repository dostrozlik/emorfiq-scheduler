# Scheduler & Mutex — Design

Date: 2026-12-03 · Status: approved

## 1. Intent

Take-home assignment for a PHP developer role at Emorfiq. Their system wraps third-party
libraries behind its own interfaces (proxy/adapter). They want a **task scheduler** and a
**mutex** designed that way: the current implementation sits on the Laravel scheduler, but
switching to crunz later must not touch business code. Laravel's own mutex is considered
unreliable, so the mutex is our own.

The deliverable is a git repository with working code, and a README (in Czech) that records
assumptions, decisions, rejected alternatives and questions for their developer. The follow-up
interview is about *why* each interface looks the way it does, so every decision below names its
alternatives and its reason. The README is written from this section.

Assumed environment (from the job ad and the call): several application servers, MySQL and Redis
available, PHP 8 + Laravel + Symfony, Docker, CI, Kafka/RabbitMQ.

## 2. Goals

1. Framework-free interfaces for Scheduler and Mutex, specified down to parameter and return types.
2. A working implementation on Laravel that schedules and runs jobs at times given in crontab syntax.
3. Our own mutex that fixes Laravel's failure modes (Section 4), with two backends: MySQL and Redis.
4. A job runs **at most once per scheduled slot across all servers**, and never overlaps itself.
5. Run history: every run is recorded (started, finished, outcome, host, error).
6. Everything runs with `docker compose`; all checks and tests run in Docker.

## 3. Non-goals and anti-goals

Non-goals:
- A crunz adapter. The README shows what it would look like; no crunz code is written.
- Shell-command tasks. Tasks are PHP job classes only. The README has a section
  "Shell commands (crons) in production" explaining that supporting them would be better once real
  crontab lines must migrate, and what the change looks like: a second task type next to the job
  class and a branch in the runner that executes it as a process, with **no change** to the
  Scheduler or Mutex interfaces.
- Closures as tasks (no stable identity for lock keys, not portable to crunz, not testable alone).
- Retries, alerting, a UI, dispatching jobs to a queue (Kafka/RabbitMQ). README mentions the queue
  variant as a production option.

Anti-goals (would be a failure even if it works):
- Any `Illuminate\*` import outside the Laravel infrastructure layer.
- Bringing back a TTL-only lock whose expiry can let two copies run or block a job for hours.
- Code nobody can explain on the call: no speculative abstractions, no generated boilerplate kept
  "just in case".

## 4. The problem with Laravel's mutex (what ours must fix)

Laravel's `withoutOverlapping()` / `onOneServer()` store a cache key or cache lock with a TTL
(24 h default):
- process crash → key stays, job silently doesn't run until the TTL expires;
- job longer than the TTL → key expires mid-run, a second copy starts;
- release is `forceRelease()` — not owner-checked;
- on the file/array cache store the lock is not shared between servers;
- background tasks release the lock from a different process (`schedule:finish`).

## 5. Approaches considered (decisions)

**5.1 Where the mutex plugs in — chosen B.**
A: implement Laravel's `EventMutex`/`SchedulingMutex` with our mutex and keep `withoutOverlapping()`.
Rejected: Laravel's contract is TTL-shaped (`expiresAt` minutes), releases from another process,
and crunz uses `symfony/lock` instead, so behaviour would change on a switch.
B: our runner wraps every task in our mutex itself; Laravel only decides "is it due". Same
locking code would serve crunz unchanged. Laravel's `withoutOverlapping`/`onOneServer` are never used.

**5.2 Mutex backend — both MySQL and Redis.**
MySQL `GET_LOCK()`: lock bound to the DB connection, freed instantly when the process dies; no TTL.
Risk: lost silently if the connection drops; incompatible with connection poolers / Galera.
Redis: `SET NX PX` with an owner token, short TTL, renewed while the job runs; freed within one TTL
after a crash. Risk: lost if Redis restarts without persistence. Both implement one interface and
pass one shared contract test suite — the proof that implementations are swappable.
Rejected: `flock()` (single server only).

**5.3 What a task is — PHP job classes only.** See Non-goals.

**5.4 Duplicate runs across servers — per-run claim + history in MySQL.**
A lock held only during the run cannot stop server B (clock a few seconds behind) from running a
2-second job again after server A released it. Before running, a process claims
(task id, scheduled slot); a unique key makes only the first insert win. The same table is the run
history. Rejected: mutex only (documented duplicates); single designated scheduler server
(contradicts multi-server); claim in Redis too (Redis is volatile, history is queryable data).
The mutex backend and the claim store are independent, so "Redis mutex + MySQL claim" is a valid mix.

**5.5 Execution model — each due task in its own process.**
Laravel's `schedule:run` runs due events sequentially in one process: a 10-minute job delays all
later ones, a fatal error kills the rest. Instead, for each due task Laravel starts
`php artisan scheduler:run-task <taskId> <slot>` in the background (`runInBackground()`). That
process claims the slot, takes the mutex, runs the job, records the result. Isolation per task;
the lock is held by the process doing the work (required for `GET_LOCK`); maps 1:1 to crunz, which
also runs each task as a process. Cost: one framework boot per task, a real process in tests.

**5.6 Keeping the lock alive during a long job — supervisor + worker.**
A Redis lock must be renewed while the job runs. Renewing from a `SIGALRM` handler inside the job's
process fails when the job blocks in one long C call (SQL query, HTTP request): PHP runs signal
handlers only between opcodes, the lease expires, another server overlaps. Signals also cut
`sleep()` short and clash with libraries using `pcntl_alarm`. Rejected: accept and document.
Chosen: `scheduler:run-task` is a **supervisor** (claims, locks, records) that starts the job in a
**worker** child process (`scheduler:execute-job`) and renews the lock in a plain polling loop while
waiting. Nothing the job does can block renewal. Supervisor death frees the lock (MySQL at once,
Redis after one TTL). Cost: a second process and framework boot per task.

**5.7 Versions — newest with active support.**
PHP 8.5, Laravel 13 (the task links 12.x docs, but 12 left bug-fix support in Aug 2026 — README
says so), MySQL 9.7 LTS, Redis 8.10 (confirm exact image tag), PHPUnit 13, PHPStan 2.x, ECS latest.

## 6. Design

Namespace root `Emorfiq\` in `src/`, separate from Laravel's `app/`. Two modules, each
with Domain / Application / Infrastructure layers. Deptrac enforces: Domain depends on nothing but
PHP, PSR interfaces and `dragonmantank/cron-expression`; Application depends on Domain;
Infrastructure may depend on anything. `Emorfiq\Mutex` does not depend on `Emorfiq\Scheduling`.

### 6.1 Mutex module (`Emorfiq\Mutex`)

Domain:
- `final readonly class LockName` — `fromString(string $name): self`; 1–200 chars matching
  `^[A-Za-z0-9._:-]+$`; invalid → `InvalidLockName`. Backend limits are the adapters' problem
  (MySQL's 64-char limit → adapter hashes longer names).
- `interface Mutex`
  - `tryAcquire(LockName $name): ?Lock` — non-blocking; `null` when held by someone else.
  - `acquire(LockName $name, int $timeoutMs): ?Lock` — waits up to `$timeoutMs` (≥ 0); `null` on timeout.
    (a general-purpose mutex needs waiting; the scheduler uses only `tryAcquire`)
- `interface Lock`
  - `name(): LockName`
  - `isHeld(): bool` — asks the backend whether this owner still holds it.
  - `refresh(): void` — extends the lease (Redis) / verifies the connection (MySQL);
    throws `LockLost` if no longer held.
  - `release(): void` — owner-checked; idempotent; never releases someone else's lock.
- Exceptions: `LockLost`, `MutexUnavailable` (backend unreachable), `InvalidLockName`; all extend
  `MutexException`.

Infrastructure (no Laravel):
- `MySqlMutex` over a **dedicated** `PDO` connection (not Laravel's — app reconnects or transactions
  must not drop locks). `GET_LOCK(name, timeoutSeconds)`; ownership via
  `IS_USED_LOCK(name) = CONNECTION_ID()`; `RELEASE_LOCK`. Sub-second timeouts round up. Names > 64
  chars → `sha1`-based name.
- `RedisMutex` over phpredis `\Redis`. Token = 128-bit random hex. Acquire `SET name token NX PX ttl`;
  release and refresh via Lua compare-and-delete / compare-and-pexpire. TTL configurable, default
  30 000 ms. `acquire()` polls with backoff until the deadline.
- `InMemoryMutex` (tests only, in `tests/`) — runs the same contract suite.

### 6.2 Scheduling module (`Emorfiq\Scheduling`)

Domain:
- `final readonly class TaskId` — `fromString`; 1–100 chars, `^[a-z0-9]+([._-][a-z0-9]+)*$`.
- `final readonly class CronExpression` — `fromString`; 5-field crontab (and `@daily`-style
  macros) validated with `dragonmantank/cron-expression`; `toString(): string`.
- `final readonly class ScheduledSlot` — UTC `DateTimeImmutable` truncated to the minute;
  `fromDateTime(DateTimeImmutable)`, `fromString(string $iso8601)`, `toString(): string`
  (`Y-m-d\TH:i\Z`).
- `interface Job` — `run(JobContext $context): void`. `JobContext` carries `TaskId` and
  `ScheduledSlot` so a job knows which slot it serves (e.g. "report for 08:00").
- `final readonly class ScheduledTask` — `TaskId $id`, `CronExpression $cron`,
  `class-string<Job> $job`, `DateTimeZone $timezone` (default UTC), `bool $preventOverlap`
  (default true).
- `final class TaskRegistry` — `add(ScheduledTask)`, `get(TaskId): ScheduledTask`,
  `all(): list<ScheduledTask>`; duplicate id → `DuplicateTask`; unknown → `UnknownTask`.
- `enum RunOutcome` — `Succeeded`, `Failed`, `SkippedAlreadyClaimed`, `SkippedOverlap`.

Ports (Domain/Application interfaces):
- `interface Scheduler` — the interface business code uses:
  `schedule(ScheduledTask $task): void`, `tasks(): list<ScheduledTask>`.
  The Laravel and (future) crunz backends read `tasks()` and translate them.
- `interface RunLedger` —
  `claim(TaskId, ScheduledSlot, string $host, DateTimeImmutable $startedAt): ?RunId` (`null` = already claimed),
  `finish(RunId, RunOutcome, DateTimeImmutable $finishedAt, ?string $error): void`.
- `interface JobFactory` — `create(class-string<Job> $class): Job`.
- `interface WorkerLauncher` — `start(TaskId $id, ScheduledSlot $slot): Worker`.
- `interface Worker` — `isRunning(): bool`, `exitCode(): ?int` (null while running),
  `errorOutput(): string`.
- Clock: PSR-20 `Psr\Clock\ClockInterface`. Logging: PSR-3.

Application:
- `TaskSupervisor::run(TaskId $id, ScheduledSlot $slot): RunOutcome` — the algorithm:
  1. `ledger->claim()`; `null` → return `SkippedAlreadyClaimed` (no row written).
  2. if `preventOverlap`: `mutex->tryAcquire(LockName "task.<id>")`; `null` → `finish(SkippedOverlap)`.
  3. `launcher->start()`; loop while `isRunning()`: sleep `pollIntervalMs` (default 200), and every
     `refreshIntervalMs` (default 10 000 = Redis TTL/3) call `lock->refresh()`. `LockLost` → log an
     error and keep waiting; the worker is **not** killed, because stopping a job midway is less
     safe than a possible overlap. Refresh on MySQL pings the dedicated connection,
     which also keeps it clear of `wait_timeout`.
  4. exit code 0 → `finish(Succeeded)`; otherwise `finish(Failed, error = last 2 000 chars of
     errorOutput, or "exit code N")`.
  5. `finally`: `release()` the lock if held. Any exception before the worker starts (mutex or
     ledger backend down) → `finish(Failed, error)` if a claim exists, then rethrow.
- `JobExecutor::execute(TaskId $id, ScheduledSlot $slot): void` — used by the worker: looks up the
  task, creates the job via `JobFactory`, calls `run(JobContext)`. Knows nothing about locks or the
  ledger.

Infrastructure (Laravel, `Emorfiq\Scheduling\Infrastructure\Laravel`):
- `LaravelScheduler` implements `Scheduler` and is the only place that touches
  `Illuminate\Console\Scheduling\Schedule`: for each task registers
  `command('scheduler:run-task', [id, slot])->cron(...)->timezone(...)->runInBackground()->name(id)`.
  `slot` = minute in which `schedule:run` started (captured once per invocation, not `now()` per task).
- `RunTaskCommand` (`scheduler:run-task {taskId} {slot}`, the supervisor) calls `TaskSupervisor`;
  exit code 0 for `Succeeded`/`Skipped*`, 1 for `Failed`.
- `ExecuteJobCommand` (`scheduler:execute-job {taskId} {slot}`, the worker; hidden from
  `artisan list`) calls `JobExecutor`; uncaught exception → message to stderr, exit 1.
- `ProcessWorkerLauncher` implements `WorkerLauncher` with `symfony/process`
  (`php artisan scheduler:execute-job …`, no timeout).
- `ContainerJobFactory` implements `JobFactory` via Laravel's container.
- `MySqlRunLedger` over PDO; table `scheduled_task_runs` (Laravel migration):
  `id` BIGINT PK, `task_id` VARCHAR(100), `slot` DATETIME, `host` VARCHAR(255), `outcome`
  VARCHAR(32) NULL (NULL = running), `error` TEXT NULL, `started_at` DATETIME(6),
  `finished_at` DATETIME(6) NULL, UNIQUE(`task_id`, `slot`).
- Service provider: binds `Mutex` (config `scheduler.mutex = mysql|redis`), `RunLedger`, `JobFactory`,
  `Scheduler`, clock, logger; registers tasks from `config/scheduler.php` (list of id, cron, job,
  timezone, preventOverlap).
- Demo: two example jobs; docker compose runs **two scheduler containers** (`schedule:work`) against
  the same MySQL/Redis to show exactly-once execution in the ledger.

## 7. Error behaviour

- Job throws or the worker dies (fatal error, OOM) → worker exits non-zero → `Failed` with stderr
  tail; other tasks unaffected (separate processes).
- Mutex backend down → `MutexUnavailable` → run recorded `Failed` with that error.
- Ledger (MySQL) down → supervisor fails before running the job (no claim, no run); logged.
- Supervisor killed (SIGKILL/OOM) after claim → row stays `outcome = NULL`; lock freed by backend;
  the orphaned worker may finish on its own. README documents it; no automatic cleanup.
- Lock lost mid-run (Redis restart, MySQL connection drop) → logged as error; job keeps running
  (Section 6.2, step 3). README discusses.

## 7a. Time and timezones

`ScheduledSlot` is a UTC minute; tasks default to UTC. For a task in a local timezone, Laravel
decides due-ness: when clocks go back a 02:30 Europe/Prague task matches twice (two UTC slots, both
run); when clocks go forward it is skipped. This matches Laravel's own behaviour; README documents
it and recommends UTC for jobs that must run exactly once per day.

## 8. Quality, process, repository

- TDD for all code; every class has tests. Unit tests for domain/application with fakes;
  integration tests for MySQL/Redis adapters and the ledger against real services in Docker;
  shared contract tests for `Mutex` implementations; an end-to-end test that runs
  `schedule:run` and asserts the ledger.
- PHPStan level 10 + `phpstan-strict-rules` + `phpstan-deprecation-rules` + bleeding edge +
  Larastan. ECS: PER-CS 3.0 + strict/common/clean-code sets. Deptrac for layer rules.
  `declare(strict_types=1)` everywhere; `final` and `readonly` by default.
- Comments only where code cannot say it.
- Git hooks in `.githooks/` (`core.hooksPath`): `pre-commit` runs ECS, PHPStan, Deptrac, PHPUnit in
  Docker; `commit-msg` enforces Conventional Commits (qoomon types:
  feat|fix|refactor|perf|style|test|docs|build|ops|chore, optional scope, `!` for breaking,
  lowercase imperative description, no period, subject ≤ 72 chars). Fixups (`fixup! …`) allowed and
  autosquashed before push.
- GitHub Actions CI runs the same checks.
- Agent docs: root `AGENTS.md` + `AGENTS.md` per module (`src/Mutex`, `src/Scheduling`), each
  < 150 lines, imperative, exact commands, no directory listings or README duplication;
  `CLAUDE.md` = `@AGENTS.md`.
- README in Czech; code, comments, commits in English.

- No deadline was set by Emorfiq; work is ordered by dependency, nothing is cut.

## 9. Left to the builder

Exact Docker image tags and PHP extension install method; ECS rule-set composition beyond the above;
test naming; demo job content; exact backoff in `RedisMutex::acquire`; Makefile/composer script names.
