# Scheduler & Mutex Implementation Plan

**Goal:** Framework-independent Scheduler and Mutex interfaces with a working Laravel 13 implementation, MySQL and Redis mutexes, a once-per-slot run ledger and supervisor/worker execution, all in Docker.

**Architecture:** Two modules in `src/` (`Emorfiq\Mutex`, `Emorfiq\Scheduling`), each split into Domain / Application / Infrastructure, with Deptrac keeping Laravel out of everything except `Infrastructure\Laravel`. Laravel's scheduler only decides which tasks are due and starts `scheduler:run-task` (supervisor) in the background; the supervisor claims the slot in MySQL, takes our mutex, runs the job in a `scheduler:execute-job` worker process and renews the lock while waiting.

**Tech Stack:** PHP 8.5, Laravel 13, MySQL 9.7 LTS, Redis 8.10 (phpredis), PHPUnit 13, PHPStan 2 (level 10) + Larastan 3, ECS 13, Deptrac 4, symfony/process, dragonmantank/cron-expression 3, Docker Compose, GitHub Actions.

**Spec:** `docs/superpowers/specs/2026-12-03-scheduler-mutex-design.md`

## Global Constraints

- Images: `php:8.5-cli`, `mysql:9.7`, `redis:8.10`. Composer: `php ^8.5`, `laravel/framework ^13.45`, `phpunit/phpunit ^13.4`, `phpstan/phpstan ^2.3`, `larastan/larastan ^3.15`, `symplify/easy-coding-standard ^13.3`, `deptrac/deptrac ^4.7`.
- Every command runs in Docker: `docker compose run --rm -T app <cmd>` (below abbreviated **`dc <cmd>`**). Never run PHP on the host (host has PHP 7.4).
- `declare(strict_types=1);` in every PHP file; classes `final` unless designed for extension; value objects `final readonly`.
- No `Illuminate\*` import outside `src/*/Infrastructure/Laravel`, `app/`, `config/`, `database/`, `bootstrap/` and `tests/` (Deptrac enforces).
- Code, identifiers, comments and commit messages in English; `README.md` in Czech.
- Comments only where code cannot express the reason. No docblocks that repeat a signature; PHPDoc only for generics/array shapes PHPStan needs.
- TDD: write the failing test, see it fail, implement, see it pass. Test and implementation go into the **same** commit (the pre-commit gate requires green tests).
- Before every commit `composer check` (ECS, PHPStan level 10, Deptrac, PHPUnit) must pass; the `pre-commit` hook enforces it from Task 1 on.
- Commit messages: Conventional Commits, types `feat|fix|refactor|perf|style|test|docs|build|ops|chore`, optional scope, lowercase imperative description without trailing period, subject ≤ 72 chars, blank line before body, body explains why. Every message ends with the trailer `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- After every commit: a **freshly spawned** reviewer agent (never a fork) does a code review and another does a security review, given only the commit, the spec and the repo. Real findings are fixed in `git commit --fixup=<sha>` commits; autosquash (`GIT_SEQUENCE_EDITOR=: git rebase -i --autosquash <base>`) before any push.
- Git identity is repo-local; do not change git config.
- Unclear requirement during implementation → stop and ask the user; do not guess.
- Test method names: `testCamelCaseDescription`. Suites: `unit` (no services), `integration` (MySQL/Redis/Laravel), `end-to-end` (real artisan processes).

## Review Focus

1. Lock names differing only in letter case (`Report` vs `report`) must be two distinct locks on every backend — MySQL `GET_LOCK` compares names case-insensitively. Pinned in Task 3 contract suite.
2. A Redis lease that expired and was taken by another owner must never be deleted or extended by the old owner (`release()`/`refresh()`). Pinned in Task 5.
3. Lock lost while the worker runs: the supervisor logs an error, does **not** kill the worker, and still records the real outcome. Pinned in Task 8.
4. Worker stderr containing secrets (DSN, token) or huge/multibyte output: nothing from stderr except a validated exception class name reaches the ledger; the log record carries at most the last 2 000 characters, valid UTF-8. Pinned in Task 8.
5. Unknown task id or malformed slot on the `scheduler:run-task` command line: non-zero exit, readable message, no ledger row. Pinned in Task 9.

---

### Task 1: Docker environment, Laravel skeleton, quality toolchain, pre-commit gate, CI

**Files:**
- Create: `Dockerfile`, `compose.yaml`, `docker/mysql/init.sql`, `Makefile`, `.dockerignore`, `ecs.php`, `phpstan.neon`, `deptrac.yaml`, `phpunit.xml`, `tests/bootstrap.php`, `tests/LaravelTestCase.php`, `tests/EndToEnd/ArtisanTest.php`, `.githooks/pre-commit`, `.github/workflows/ci.yml`, `AGENTS.md`, `CLAUDE.md`
- Create via skeleton: `artisan`, `bootstrap/`, `config/`, `storage/`, `composer.json`, `.gitignore`, `.env.example`
- Modify: `bootstrap/app.php`, `bootstrap/providers.php`, `composer.json`

**Interfaces:**
- Produces: `dc composer check` (runs `ecs check`, `phpstan analyse`, `deptrac analyse`, `phpunit`); `make setup|check|test|up|down|shell`; abstract `Emorfiq\Tests\LaravelTestCase` (extends `Illuminate\Foundation\Testing\TestCase`, boots `bootstrap/app.php`); PSR-4 `Emorfiq\` → `src/`, `Emorfiq\Tests\` → `tests/`, `Emorfiq\Tooling\` → `tools/src/` (autoload-dev).

- [ ] **Step 1: Write `Dockerfile` and `compose.yaml`**

`Dockerfile`: from `php:8.5-cli`; install `pdo_mysql`, `pcntl` (docker-php-ext-install) and `redis` (pecl), `git`, `unzip`; copy composer from `composer:2`; `WORKDIR /app`; `ENV COMPOSER_HOME=/tmp/composer`.
`compose.yaml` services:
- `app`: build `.`, `volumes: [.:/app]`, `user: "${UID:-1000}:${GID:-1000}"`, env `DB_CONNECTION=mysql DB_HOST=mysql DB_PORT=3306 DB_DATABASE=scheduler DB_USERNAME=scheduler DB_PASSWORD=scheduler REDIS_HOST=redis REDIS_PORT=6379 CACHE_STORE=file LOG_CHANNEL=single APP_ENV=local`, `depends_on` mysql and redis with `condition: service_healthy`.
- `mysql`: `mysql:9.7`, root password `root`, `docker/mysql/init.sql` mounted to `/docker-entrypoint-initdb.d/`, healthcheck `mysqladmin ping -h localhost -proot`.
- `redis`: `redis:8.10`, healthcheck `redis-cli ping`.
- `scheduler-1`, `scheduler-2`: same build/volume/env as `app`, `hostname: scheduler-1|scheduler-2`, `command: php artisan schedule:work`, extra env `SCHEDULER_MUTEX=${SCHEDULER_MUTEX:-redis}` (demo shows Redis lock + MySQL claim), `profiles: [scheduler]` (so `run app` does not start them).
`init.sql`: create databases `scheduler` and `scheduler_test`, user `scheduler`@`%` with password `scheduler`, grant all on both.

- [ ] **Step 2: Install the Laravel skeleton into the repo**

Run: `docker compose build app && dc sh -c 'composer create-project laravel/laravel:^13 /tmp/skeleton --no-interaction && cp -rn /tmp/skeleton/. /app/'` (one call: `/tmp` does not survive between `run` containers).
Then delete: `app/Http`, `app/Models`, `app/Providers`, `resources/`, `public/`, `routes/web.php`, `database/factories`, `database/seeders`, `database/migrations/*`, `database/database.sqlite`, `tests/*`, `package.json`, `vite.config.js`, skeleton `README.md`, `phpunit.xml`.
`bootstrap/app.php`: `withRouting(commands: __DIR__.'/../routes/console.php')` only, no middleware/HTTP config. `bootstrap/providers.php`: empty array for now. `routes/console.php`: no commands.
`composer.json`: name `emorfiq/scheduler`, `require`: `php ^8.5`, `ext-pdo`, `ext-redis`, `laravel/framework ^13.45`, `dragonmantank/cron-expression ^3.6`, `psr/clock ^1.0`, `psr/log ^3.0`, `symfony/process ^8.0`; `require-dev`: phpunit, phpstan, `phpstan/extension-installer`, `phpstan/phpstan-strict-rules`, `phpstan/phpstan-deprecation-rules`, `phpstan/phpstan-phpunit`, larastan, ECS, Deptrac (remove faker, mockery, pail, pao, pint, collision, tinker); autoload per Interfaces block; script `check` = `["@composer validate --strict", "ecs check", "phpstan analyse --no-progress", "deptrac analyse --no-progress", "phpunit"]`.

- [ ] **Step 3: Configure the tools**

Tool paths that do not exist yet are added by the task that creates them. `ecs.php`: paths `src`, `tests`, `tools`, `app`, `bootstrap/app.php`, `config/scheduler.php`, `config/scheduler-tasks.php`, `database/migrations`, `ecs.php`; `withPreparedSets(psr12: true, common: true, strict: true, cleanCode: true, symplify: true)` and `withPhpCsFixerSets(perCS30: true, perCS30Risky: true)` (if the installed ECS lacks `perCS30`, stop and ask).
`phpstan.neon`: `level: 10`, same paths, include `vendor/phpstan/phpstan/conf/bleedingEdge.neon`; extensions via extension-installer.
`deptrac.yaml` layers (collector = directory unless noted): `MutexDomain` `src/Mutex/Domain`, `MutexInfrastructure` `src/Mutex/Infrastructure` excluding `Laravel/`, `MutexLaravel` `src/Mutex/Infrastructure/Laravel`, `SchedulingDomain`, `SchedulingApplication`, `SchedulingInfrastructure` (excluding `Laravel/`), `SchedulingLaravel`; vendor layers by classNameRegex: `Illuminate` `^Illuminate\\`, `Symfony` `^Symfony\\`, `Psr` `^Psr\\`, `CronLib` `^Cron\\`.
Ruleset: `MutexDomain: []`; `MutexInfrastructure: [MutexDomain]`; `MutexLaravel: [MutexDomain, MutexInfrastructure, Illuminate]`; `SchedulingDomain: [CronLib]`; `SchedulingApplication: [SchedulingDomain, MutexDomain, Psr]`; `SchedulingInfrastructure: [SchedulingDomain, SchedulingApplication, Symfony, Psr]`; `SchedulingLaravel: [all above, Illuminate, Symfony, Psr, MutexInfrastructure]`.
`phpunit.xml`: bootstrap `tests/bootstrap.php`, suites `unit` (`tests/Unit`), `integration` (`tests/Integration`), `end-to-end` (`tests/EndToEnd`); `<env force="true">` `APP_ENV=testing`, `DB_CONNECTION=mysql`, `DB_DATABASE=scheduler_test`, `CACHE_STORE=file`, `SCHEDULER_TASKS_PATH=tests/EndToEnd/Fixtures/tasks.php`; `failOnWarning`, `failOnRisky`, `failOnDeprecation`, `beStrictAboutOutputDuringTests`.
`tests/bootstrap.php`: require autoload, then run `php artisan migrate:fresh --force` (passthru; fail the run on non-zero exit).

- [ ] **Step 4: Write the failing smoke test**

`tests/EndToEnd/ArtisanTest.php`:
```php
public function testArtisanBootsLaravel13(): void
{
    $process = new Process([PHP_BINARY, 'artisan', '--version']);
    $process->mustRun();
    self::assertStringContainsString('Laravel Framework 13.', $process->getOutput());
}
```

- [ ] **Step 5: Run the gate**

Run: `dc composer install && dc composer check`
Expected: all four tools pass, 1 test green. Fix tool findings in skeleton files kept under analysis paths (not by lowering levels).

- [ ] **Step 6: Add the pre-commit hook, Makefile, CI and agent docs**

`.githooks/pre-commit` (bash, executable): `exec docker compose run --rm -T app composer check`.
`Makefile`: `setup` (build, `composer install`, `git config core.hooksPath .githooks`), `check`, `test` (`phpunit $(ARGS)`), `up` (`docker compose --profile scheduler up -d`), `down`, `shell`.
`.github/workflows/ci.yml`: on push and pull_request; `docker compose build app`, `docker compose run --rm -T app composer install --no-interaction`, `docker compose run --rm -T app composer check`.
`AGENTS.md` (< 150 lines, imperative): what the project is (2 lines + link to spec); exact commands (`make setup`, `make check`, `make test ARGS="--filter X"`, `dc …`); layer rules (what may import what, Deptrac is the source of truth); commit rules (from Global Constraints, incl. fixup/autosquash); TDD rule; "never run PHP on the host"; pointers to `src/Mutex/AGENTS.md` and `src/Scheduling/AGENTS.md`. No directory listings.
`CLAUDE.md`: single line `@AGENTS.md`.

- [ ] **Step 7: Commit (two commits) and enable the hook**

```bash
make setup
git add -A && git reset .github && git commit -m "build: set up docker environment and quality toolchain" ...
git add .github && git commit -m "ops: run quality checks in github actions" ...
```
Expected: the hook runs `composer check` and passes for both commits.

---

### Task 2: Conventional commit message gate

**Files:**
- Create: `tools/src/CommitMessage/ConventionalCommitValidator.php`, `tools/bin/commit-msg`, `.githooks/commit-msg`
- Test: `tests/Unit/Tooling/CommitMessage/ConventionalCommitValidatorTest.php`

**Interfaces:**
- Produces: `Emorfiq\Tooling\CommitMessage\ConventionalCommitValidator::validate(string $message): list<string>` — empty list = valid, otherwise human-readable violations.

- [ ] **Step 1: Write the failing tests** (data providers)

Valid: `"chore: init"`, `"feat(mutex): add redis implementation"`, `"feat(api)!: remove status endpoint"`, `"fix: handle lost lock\n\nExplain why.\n\nCo-Authored-By: X <x@y.z>"`, `"fixup! feat(mutex): add redis implementation"`, `"squash! docs: add readme"`, `"Merge branch 'main'"`, `"Revert \"feat: add x\""`, a message whose extra lines start with `#` (git comments are ignored).
Invalid, each asserting the violation text contains the given fragment: `"Add feature"` → `type`; `"feature: add x"` → `type`; `"feat: Add x"` → `lowercase`; `"feat: add x."` → `period`; `"feat: "` + 70×`a` → `72`; `"feat(this-scope-is-way-too-long): x"` → `scope` (scope 1–20 chars `[a-z0-9 -]`); `"feat: add x\nbody right after subject"` → `blank line`; `""` → `empty`.

- [ ] **Step 2: Run to verify failure**

Run: `dc vendor/bin/phpunit tests/Unit/Tooling` — Expected: FAIL, class not found.

- [ ] **Step 3: Implement `validate()`**; `tools/bin/commit-msg` reads the file given as argv[1], prints violations to stderr, exits 1 if any. `.githooks/commit-msg`: `exec docker compose run --rm -T app php tools/bin/commit-msg "$1"`.

- [ ] **Step 4: Run to verify pass** — `dc composer check`, Expected: PASS.

- [ ] **Step 5: Verify the hook rejects a bad message**

Run: `git commit --allow-empty -m "Bad message"` — Expected: rejected with the `type` violation. Then commit the task:
`build: enforce conventional commit messages`.

---

### Task 3: Mutex domain, in-memory test double, contract suite

**Files:**
- Create: `src/Mutex/Domain/{LockName,Mutex,Lock,MutexException,InvalidLockName,LockLost,MutexUnavailable}.php`, `src/Mutex/AGENTS.md`
- Test: `tests/Unit/Mutex/Domain/LockNameTest.php`, `tests/Contract/Mutex/MutexContractTestCase.php`, `tests/Support/Mutex/InMemoryMutex.php`, `tests/Unit/Mutex/InMemoryMutexTest.php`

**Interfaces:**
- Produces:
  - `final readonly class LockName { static fromString(string $name): self; toString(): string; equals(self $other): bool }` — 1–200 chars, `^[A-Za-z0-9._:-]+$`, else `InvalidLockName`.
  - `interface Mutex { tryAcquire(LockName $name): ?Lock; acquire(LockName $name, int $timeoutMs): ?Lock }` — negative `$timeoutMs` → `\InvalidArgumentException`.
  - `interface Lock { name(): LockName; isHeld(): bool; refresh(): void; release(): void }`
  - `abstract class MutexException extends \RuntimeException`; `InvalidLockName`, `LockLost`, `MutexUnavailable` extend it.
  - `abstract class MutexContractTestCase extends TestCase { abstract protected function createMutex(): Mutex; }` — every second `createMutex()` call must return an instance that competes for the same locks (separate connection for DB backends).
  - `InMemoryMutex` (tests only): shared static-free store passed to constructor so two instances compete; test helpers `expire(LockName $name): void` (simulates a lost lease) and `refreshCount(LockName $name): int`.

- [ ] **Step 1: Write failing `LockNameTest`**: accepts `task.reports-daily:v1`; rejects `''`, 201 chars, `with space`, `ü`; `equals` true for same string, false for `Report` vs `report`.

- [ ] **Step 2: Write the contract suite** (all `final` test methods in the abstract case):
  - `testTryAcquireReturnsLockForFreeName` — lock not null, `name()->equals($name)`, `isHeld()` true.
  - `testTryAcquireReturnsNullWhenHeldByAnotherOwner` — second instance gets `null`.
  - `testReleaseLetsAnotherOwnerAcquire`.
  - `testReleaseIsIdempotent` — two `release()` calls, no exception; `isHeld()` false.
  - `testRefreshKeepsLockHeld`.
  - `testRefreshAfterReleaseThrowsLockLost`.
  - `testAcquireWaitsUntilTimeoutAndReturnsNull` — held by A; B `acquire($name, 100)` returns `null` and elapsed ≥ 100 ms.
  - `testAcquireWithZeroTimeoutBehavesLikeTryAcquire`.
  - `testAcquireRejectsNegativeTimeout` — `\InvalidArgumentException`.
  - `testDifferentNamesDoNotBlockEachOther`.
  - `testNamesDifferingOnlyInCaseAreDistinctLocks` — `Report` and `report` both acquirable by different owners. *(Review Focus 1)*
  - `testOwnerCannotAcquireItsOwnHeldLockTwice` — same instance `tryAcquire` twice → second is `null`.

- [ ] **Step 3: Run to verify failure** — `dc vendor/bin/phpunit tests/Unit/Mutex` → FAIL (classes missing).

- [ ] **Step 4: Implement the domain types and `InMemoryMutex`**; `InMemoryMutex::acquire` polls every 10 ms until the deadline.

- [ ] **Step 5: Write `src/Mutex/AGENTS.md`** (< 80 lines): purpose of the module; the interface contract in prose (owner-checked release, idempotency, `LockLost` semantics); "a new backend must extend `MutexContractTestCase`"; backend notes (MySQL: dedicated PDO, names hashed; Redis: token + TTL, refreshed by the supervisor); Deptrac rule "no Laravel here except `Infrastructure/Laravel`".

- [ ] **Step 6: Run** `dc composer check` → PASS. **Commit:** `feat(mutex): add framework-independent mutex contract`.

---

### Task 4: MySQL mutex

**Files:**
- Create: `src/Mutex/Infrastructure/MySql/{MySqlMutex,MySqlLock}.php`
- Test: `tests/Integration/Mutex/MySqlMutexTest.php`, `tests/Support/MySqlConnections.php`

**Interfaces:**
- Consumes: Task 3 domain types, `MutexContractTestCase`.
- Produces: `final class MySqlMutex implements Mutex { __construct(\PDO $connection) }`. `tests/Support/MySqlConnections::create(): \PDO` (new connection to the test DB from env, `ERRMODE_EXCEPTION`, `EMULATE_PREPARES=false`).

- [ ] **Step 1: Write the failing test** — `MySqlMutexTest extends MutexContractTestCase`, `createMutex()` returns `new MySqlMutex(MySqlConnections::create())`. Extra tests:
  - `testLockIsFreedWhenHoldingProcessExits` — a child `php -r` process (Symfony Process) acquires `GET_LOCK` through `MySqlMutex` and exits; immediately after, `tryAcquire` here succeeds.
  - `testKilledConnectionMeansLockLost` — acquire; from a second connection `KILL <CONNECTION_ID of first>`; `isHeld()` false and `refresh()` throws `LockLost`; a third owner can acquire.
  - `testBackendFailureRaisesMutexUnavailable` — PDO pointing at a closed connection (kill it before acquire) → `tryAcquire` throws `MutexUnavailable`.

- [ ] **Step 2: Run** `dc vendor/bin/phpunit tests/Integration/Mutex/MySqlMutexTest.php` → FAIL.

- [ ] **Step 3: Implement.** Backend lock name is always `sha1($name->toString())` (fits the 64-char limit and makes case significant — Review Focus 1). `tryAcquire` = `GET_LOCK(?, 0)`; `acquire` = `GET_LOCK(?, ceil(timeoutMs/1000))`; result `1` → lock, `0` → `null`, `NULL` → `MutexUnavailable`. `isHeld` = `IS_USED_LOCK(?) = CONNECTION_ID()`; a `\PDOException` there means the connection is gone → `false`. `refresh` = `isHeld()` or throw `LockLost`. `release` = `RELEASE_LOCK(?)` only when held, swallow nothing else. Any other `\PDOException` → `MutexUnavailable` with the previous exception chained.

- [ ] **Step 4: Run** `dc composer check` → PASS. **Commit:** `feat(mutex): add mysql get_lock implementation`.

---

### Task 5: Redis mutex

**Files:**
- Create: `src/Mutex/Infrastructure/Redis/{RedisMutex,RedisLock}.php`
- Test: `tests/Integration/Mutex/RedisMutexTest.php`, `tests/Support/RedisConnections.php`

**Interfaces:**
- Produces: `final class RedisMutex implements Mutex { __construct(\Redis $redis, int $ttlMs = 30_000, string $keyPrefix = 'mutex:') }` — `$ttlMs` < 1 → `\InvalidArgumentException`. `RedisConnections::create(): \Redis` (env host/port, `select(15)` for tests, `flushDb()` in contract `setUp` via the test).

- [ ] **Step 1: Write the failing test** — extends the contract suite. Extra tests:
  - `testLeaseExpiresWhenNotRefreshed` — `ttlMs: 200`; acquire, wait 300 ms; another owner acquires.
  - `testRefreshExtendsLease` — `ttlMs: 300`; refresh every 150 ms for 600 ms; another owner still gets `null`.
  - `testExpiredOwnerCannotReleaseNewOwnersLock` — `ttlMs: 200`; A acquires, expires, B acquires; `A->release()` → B still `isHeld()`. *(Review Focus 2)*
  - `testExpiredOwnerRefreshThrowsLockLostAndDoesNotExtendNewOwner` — after B acquired, `A->refresh()` throws `LockLost`; B's key TTL unchanged (`pttl` ≤ 200). *(Review Focus 2)*
  - `testTokensAreUniquePerAcquisition` — the stored value differs between two consecutive acquisitions.
  - `testUnreachableRedisRaisesMutexUnavailable` — `\Redis` connected then `close()`d → `MutexUnavailable`.

- [ ] **Step 2: Run** → FAIL.

- [ ] **Step 3: Implement.** Token `bin2hex(random_bytes(16))`. Acquire: `set($key, $token, ['nx', 'px' => $ttlMs])`. `acquire()` retries with backoff 10 ms doubling to max 100 ms until the deadline. Release and refresh are atomic Lua (`eval`):
```lua
-- release
if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('del', KEYS[1]) end return 0
-- refresh
if redis.call('get', KEYS[1]) == ARGV[1] then return redis.call('pexpire', KEYS[1], ARGV[2]) end return 0
```
Refresh returning `0` → `LockLost`. `isHeld` = `get($key) === $token`. `\RedisException` → `MutexUnavailable`.

- [ ] **Step 4: Run** `dc composer check` → PASS. **Commit:** `feat(mutex): add redis implementation with renewable lease`.

---

### Task 6: Scheduling domain model

**Files:**
- Create in `src/Scheduling/Domain/`: `TaskId`, `CronExpression`, `ScheduledSlot`, `Job`, `JobContext`, `ScheduledTask`, `TaskRegistry`, `Scheduler`, `RunLedger`, `RunId`, `RunOutcome`, `SchedulingException` (abstract), `InvalidTaskId`, `InvalidCronExpression`, `InvalidScheduledSlot`, `InvalidScheduledTask`, `DuplicateTask`, `UnknownTask`; `src/Scheduling/AGENTS.md`
- Test: `tests/Unit/Scheduling/Domain/*Test.php` (one per class with behaviour)

**Interfaces:**
- Produces:
  - `TaskId::fromString(string): self`, `toString(): string`, `equals(self): bool` — 1–100 chars, `^[a-z0-9]+([._-][a-z0-9]+)*$`.
  - `CronExpression::fromString(string): self`, `toString(): string` — valid iff `Cron\CronExpression::isValidExpression()`; macros (`@daily`, `@hourly`…) allowed.
  - `ScheduledSlot::fromDateTime(\DateTimeImmutable): self` (converts to UTC, truncates seconds and microseconds), `fromString(string): self` (exact format `Y-m-d\TH:i\Z`), `toString(): string`, `toDateTime(): \DateTimeImmutable` (UTC), `equals(self): bool`.
  - `interface Job { public function run(JobContext $context): void; }`
  - `final readonly class JobContext { __construct(public TaskId $taskId, public ScheduledSlot $slot) }`
  - `final readonly class ScheduledTask { __construct(public TaskId $id, public CronExpression $cron, public string $job, public \DateTimeZone $timezone = new \DateTimeZone('UTC'), public bool $preventOverlap = true) }` — `$job` must be an existing class implementing `Job`, else `InvalidScheduledTask`; PHPDoc `class-string<Job>`.
  - `final class TaskRegistry { add(ScheduledTask): void; get(TaskId): ScheduledTask; all(): list<ScheduledTask> }` — `DuplicateTask`, `UnknownTask`; `all()` keeps insertion order.
  - `interface Scheduler { schedule(ScheduledTask $task): void; tasks(): list<ScheduledTask>; }`
  - `final readonly class RunId { __construct(public int $value) }` — `$value` < 1 → `\InvalidArgumentException`.
  - `enum RunOutcome: string { Succeeded = 'succeeded'; Failed = 'failed'; SkippedAlreadyClaimed = 'skipped_already_claimed'; SkippedOverlap = 'skipped_overlap'; }`
  - `interface RunLedger { claim(TaskId $id, ScheduledSlot $slot, string $host, \DateTimeImmutable $startedAt): ?RunId; finish(RunId $run, RunOutcome $outcome, \DateTimeImmutable $finishedAt, ?string $error): void; }`

- [ ] **Step 1: Write failing tests** with these exact cases:
  - `TaskId`: accepts `reports.daily-summary`, `a`, `x_1`; rejects `''`, `Reports`, `-a`, `a..b`, `a.`, 101 chars.
  - `CronExpression`: accepts `* * * * *`, `*/15 * * * *`, `0 8 * * 1`, `@daily`; rejects `''`, `* * *`, `61 * * * *`, `not a cron`.
  - `ScheduledSlot`: `fromDateTime(new DateTimeImmutable('2026-12-03 09:00:42.5', new DateTimeZone('Europe/Prague')))->toString()` === `'2026-12-03T08:00Z'`; `fromString('2026-12-03T08:00Z')` round-trips; rejects `'2026-12-03 08:00'`, `'2026-12-03T08:00:00Z'`, `'2026-13-03T08:00Z'`.
  - `ScheduledTask`: defaults are UTC and `preventOverlap === true`; rejects `\stdClass::class` and `'NoSuchClass'` with `InvalidScheduledTask`.
  - `TaskRegistry`: duplicate id → `DuplicateTask`; unknown id → `UnknownTask`; `all()` preserves order.
  - `RunId`: rejects `0`.

- [ ] **Step 2: Run** `dc vendor/bin/phpunit tests/Unit/Scheduling/Domain` → FAIL.

- [ ] **Step 3: Implement** the types above. Test job classes for `ScheduledTask` tests live in `tests/Support/Scheduling/Jobs/`.

- [ ] **Step 4: Write `src/Scheduling/AGENTS.md`** (< 100 lines): the flow `schedule:run → scheduler:run-task (supervisor) → scheduler:execute-job (worker)` in 4 lines; how to add a task (job class implementing `Job` + entry in `config/scheduler-tasks.php`); slot semantics (UTC minute, once per slot); which outcome means what; where tests live and which suite needs services.

- [ ] **Step 5: Run** `dc composer check` → PASS. **Commit:** `feat(scheduling): add scheduling domain model`.

---

### Task 7: MySQL run ledger

**Files:**
- Create: `database/migrations/2026_12_03_000000_create_scheduled_task_runs_table.php`, `src/Scheduling/Infrastructure/MySql/MySqlRunLedger.php`
- Test: `tests/Integration/Scheduling/MySqlRunLedgerTest.php`

**Interfaces:**
- Consumes: `RunLedger`, `TaskId`, `ScheduledSlot`, `RunId`, `RunOutcome` (Task 6); `MySqlConnections` (Task 4).
- Produces: `final class MySqlRunLedger implements RunLedger { __construct(\PDO $connection) }`. Table `scheduled_task_runs`: `id` BIGINT UNSIGNED AI PK, `task_id` VARCHAR(100), `slot` DATETIME, `host` VARCHAR(255), `outcome` VARCHAR(32) NULL, `error` TEXT NULL, `started_at` DATETIME(6), `finished_at` DATETIME(6) NULL, UNIQUE `scheduled_task_runs_task_slot_unique` (`task_id`, `slot`).

- [ ] **Step 1: Write failing tests** (truncate table in `setUp`):
  - `testClaimReturnsRunIdAndStoresRunningRow` — row has `outcome` NULL, `host`, UTC `slot` `2026-12-03 08:00:00`, `started_at` with microseconds.
  - `testSecondClaimForSameSlotReturnsNull` — also with a **different** PDO connection.
  - `testSameTaskDifferentSlotsAreIndependent`.
  - `testFinishStoresOutcomeErrorAndFinishedAt` — for `Failed` with error `"boom"` and for `Succeeded` with `null`.
  - `testTimesAreStoredInUtcRegardlessOfInputTimezone` — `startedAt` in `Europe/Prague` stored as UTC.

- [ ] **Step 2: Run** → FAIL.

- [ ] **Step 3: Implement.** On construction run `SET time_zone = '+00:00'`. Duplicate claim detected only by MySQL error 1062 (`errorInfo[1]`) → `null`; every other `\PDOException` rethrown. Timestamps formatted `Y-m-d H:i:s.u` after `setTimezone(UTC)`.

- [ ] **Step 4: Run** `dc composer check` → PASS. **Commit:** `feat(scheduling): record runs in mysql ledger`.

---

### Task 8: Supervisor and executor (application layer)

**Files:**
- Create in `src/Scheduling/Application/`: `Clock.php`, `JobFactory.php`, `WorkerLauncher.php`, `Worker.php`, `TaskSupervisor.php`, `JobExecutor.php`
- Test: `tests/Unit/Scheduling/Application/{TaskSupervisorTest,JobExecutorTest}.php`; fakes in `tests/Support/Scheduling/`: `FakeClock`, `InMemoryRunLedger`, `FakeWorkerLauncher`, `FakeWorker`, `SpyLogger`, `RecordingJobFactory`

**Interfaces:**
- Consumes: Task 3 (`Mutex`, `Lock`, `LockName`, `LockLost`, `MutexUnavailable`, `InMemoryMutex`), Task 6 types.
- Produces:
  - `interface Clock extends \Psr\Clock\ClockInterface { public function sleep(int $milliseconds): void; }`
  - `interface JobFactory { /** @param class-string<Job> $class */ public function create(string $class): Job; }`
  - `interface WorkerLauncher { public function start(TaskId $id, ScheduledSlot $slot): Worker; }`
  - `interface Worker { isRunning(): bool; exitCode(): ?int; errorOutput(): string; }`
  - `final class TaskSupervisor { __construct(TaskRegistry $tasks, RunLedger $ledger, Mutex $mutex, WorkerLauncher $launcher, Clock $clock, LoggerInterface $logger, string $host, int $pollIntervalMs = 200, int $refreshIntervalMs = 10_000); run(TaskId $id, ScheduledSlot $slot): RunOutcome }`
  - `final class JobExecutor { __construct(TaskRegistry $tasks, JobFactory $factory); execute(TaskId $id, ScheduledSlot $slot): void }`
  - Fakes: `FakeClock(\DateTimeImmutable $now)` whose `sleep()` advances `now`; `FakeWorker(int $runsForMs, int $exitCode, string $stderr, FakeClock $clock)` running until the clock passes its end; `InMemoryRunLedger` with `rows(): list<array{task: string, slot: string, outcome: ?RunOutcome, error: ?string}>`.

Lock name used by the supervisor: `LockName::fromString('task.' . $id->toString())`.

- [ ] **Step 1: Write failing `TaskSupervisorTest`:**
  - `testRunsWorkerAndRecordsSuccess` — exit 0 → returns `Succeeded`; ledger row `Succeeded`, error `null`; lock released afterwards.
  - `testRecordsOnlyExceptionClassAndExitCode` — exit 1, stderr `"RuntimeException: boom password=secret\nscheduler:failed-job-exception=RuntimeException"` → `Failed`, error exactly `"RuntimeException (exit code 1)"` (no `boom`, no `secret`). *(Review Focus 4)*
  - `testFailureWithoutMarkerRecordsExitCode` — exit 137, stderr `'Killed'` → error `"exit code 137"`.
  - `testInvalidMarkerIsIgnored` — marker `scheduler:failed-job-exception=Foo; DROP TABLE` → error `"exit code 1"`.
  - `testLogsStderrTailOnFailure` — stderr = `'x' × 500 . 'ř' × 2000` (+ marker) → `SpyLogger` has one `error` record whose context `stderr` is the last 2 000 characters, valid UTF-8 (`mb_check_encoding`); the ledger error still contains no `ř`. *(Review Focus 4)*
  - `testSecondRunForSameSlotIsSkippedWithoutStartingWorker` — returns `SkippedAlreadyClaimed`; launcher started once; ledger has one row.
  - `testOverlappingRunIsRecordedAsSkippedOverlap` — lock `task.<id>` already held by another `InMemoryMutex` owner → `SkippedOverlap` row, worker never started.
  - `testTaskWithoutOverlapPreventionDoesNotTakeLock` — `preventOverlap: false`, lock held elsewhere → still runs, `Succeeded`.
  - `testRefreshesLockEveryRefreshInterval` — worker runs 30 000 ms of fake time, poll 200, refresh 10 000 → `refreshCount` = 3.
  - `testLostLockIsLoggedAndWorkerIsNotStopped` — `InMemoryMutex::expire()` the lock during the run (from `FakeWorker` callback at 5 000 ms) → `SpyLogger` has one `error` record containing `lock lost`; outcome still `Succeeded`; no exception. *(Review Focus 3)*
  - `testMutexUnavailableAfterClaimRecordsFailureAndRethrows` — mutex fake throwing `MutexUnavailable` → ledger row `Failed` with the message; exception propagates.
  - `testUnknownTaskThrowsBeforeClaim` — `UnknownTask`, ledger empty.

- [ ] **Step 2: Write failing `JobExecutorTest`:** `testCreatesJobAndPassesContext` (recording job receives the same `TaskId` and `ScheduledSlot`); `testUnknownTaskThrows`; `testJobExceptionPropagates`.

- [ ] **Step 3: Run** `dc vendor/bin/phpunit tests/Unit/Scheduling/Application` → FAIL.

- [ ] **Step 4: Implement** following spec §6.2 (claim → optional lock → start → poll/refresh loop → finish → release in `finally`). The stored error follows spec §6.2 step 4 (marker regex `^scheduler:failed-job-exception=(\\?[A-Za-z_][A-Za-z0-9_]*(?:\\[A-Za-z_][A-Za-z0-9_]*)*)$`, last non-empty stderr line, `/D`). The logged tail uses `mb_substr(mb_scrub(trim($stderr)), -2000)`. On `LockLost` during refresh: log once at `error` level with task id and slot, stop refreshing, keep waiting.

- [ ] **Step 5: Run** `dc composer check` → PASS. **Commit:** `feat(scheduling): supervise task runs with claim and lock`.

---

### Task 9: Laravel wiring — commands, worker process, providers, config

**Files:**
- Create in `src/Scheduling/Infrastructure/`: `Process/{ProcessWorkerLauncher,ProcessWorker}.php`, `SystemClock.php`, `Laravel/{ContainerJobFactory,RunTaskCommand,ExecuteJobCommand,ConfigTaskLoader,SchedulingServiceProvider}.php`; `src/Mutex/Infrastructure/Laravel/MutexServiceProvider.php`; `config/scheduler.php`, `config/scheduler-tasks.php`
- Modify: `bootstrap/providers.php` (add both providers)
- Test: `tests/Unit/Scheduling/Infrastructure/Laravel/ConfigTaskLoaderTest.php`, `tests/Integration/Scheduling/Laravel/{RunTaskCommandTest,ExecuteJobCommandTest,ProcessWorkerLauncherTest,ContainerJobFactoryTest}.php`, `tests/Integration/Mutex/MutexServiceProviderTest.php`, fixtures `tests/EndToEnd/Fixtures/{tasks.php,Jobs/RecordingJob.php,Jobs/FailingJob.php,Jobs/SlowJob.php}`

**Interfaces:**
- Consumes: everything from Tasks 3–8.
- Produces:
  - `config/scheduler.php`: `mutex` (`env('SCHEDULER_MUTEX', 'mysql')`, `mysql|redis`), `mysql` (`host`, `port`, `database`, `username`, `password` from `DB_*`), `redis` (`host`, `port`, `ttl_ms` 30 000), `supervisor` (`poll_interval_ms` 200, `refresh_interval_ms` 10 000), `tasks_path` (`env('SCHEDULER_TASKS_PATH', 'config/scheduler-tasks.php')`, relative to base path).
  - Task definition array shape: `array{id: string, cron: string, job: class-string<Job>, timezone?: string, prevent_overlap?: bool}`.
  - `ConfigTaskLoader::load(mixed $definitions): list<ScheduledTask>` — throws `\InvalidArgumentException` naming the index and key on bad shape.
  - `MutexServiceProvider` binds `Mutex` singleton per `scheduler.mutex` (own `\PDO` / `\Redis`); unknown value → `\InvalidArgumentException`.
  - `SchedulingServiceProvider` binds `TaskRegistry` (singleton, filled from the loader), `RunLedger` → `MySqlRunLedger` (own `\PDO`), `JobFactory`, `WorkerLauncher` → `ProcessWorkerLauncher(PHP_BINARY, base_path('artisan'))`, `Clock` → `SystemClock`, `TaskSupervisor` (host `gethostname()`), registers both commands.
  - `scheduler:run-task {taskId} {slot}` — exit 0 for `Succeeded`/`Skipped*`, 1 for `Failed`, 2 for invalid input (prints the validation message, no ledger row).
  - `scheduler:execute-job {taskId} {slot}` — hidden; on `\Throwable` writes `ClassName: message` to stderr, then the marker line `scheduler:failed-job-exception=<FQCN>` as the last stderr line, exit 1.
  - Fixture jobs: `RecordingJob` appends `"<taskId> <slot>\n"` to the file in env `SCHEDULER_TEST_RECORD_FILE`; `FailingJob` throws `\RuntimeException('boom')`; `SlowJob` sleeps 2 s then records like `RecordingJob`. Fixture tasks: `fixture.recording` (`* * * * *`), `fixture.failing` (`* * * * *`), `fixture.slow` (`* * * * *`).

- [ ] **Step 1: Write failing tests:**
  - `ConfigTaskLoaderTest`: maps a full definition; defaults (`UTC`, `true`); errors mention `tasks[1].cron` for an invalid cron, `tasks[0].job` for a non-`Job` class, `tasks[0].timezone` for `Mars/Base`; non-list input rejected.
  - `MutexServiceProviderTest`: `SCHEDULER_MUTEX=redis` resolves `RedisMutex`, `mysql` resolves `MySqlMutex`, `memcached` throws.
  - `ContainerJobFactoryTest`: creates fixture job; class not implementing `Job` → `\InvalidArgumentException`.
  - `ProcessWorkerLauncherTest`: starts a real worker for `fixture.recording`; waits; exit 0 and the record file has `fixture.recording 2026-12-03T08:00Z`; for `fixture.failing` exit 1, stderr contains `RuntimeException: boom` and ends with `scheduler:failed-job-exception=RuntimeException`.
  - `ExecuteJobCommandTest`: success exit 0; failure exit 1, stderr text plus the marker line as the last line.
  - `RunTaskCommandTest`: `scheduler:run-task fixture.recording 2026-12-03T08:00Z` → exit 0, ledger `succeeded`; same call again → exit 0, still one row; `fixture.failing` → exit 1, row `failed` with error exactly `RuntimeException (exit code 1)`; `no.such-task` → exit 2, message contains `no.such-task`, ledger empty; slot `2026-12-03 08:00` → exit 2, ledger empty. *(Review Focus 5)*

- [ ] **Step 2: Run** `dc vendor/bin/phpunit tests/Unit/Scheduling/Infrastructure tests/Integration/Scheduling/Laravel tests/Integration/Mutex/MutexServiceProviderTest.php` → FAIL.

- [ ] **Step 3: Implement** the classes above. `ProcessWorker` wraps a started `Symfony\Component\Process\Process` (timeout `null`); `exitCode()` returns `null` while running.

- [ ] **Step 4: Run** `dc composer check` → PASS. **Commit:** `feat(scheduling): run tasks through artisan supervisor and worker`.

---

### Task 10: Laravel scheduler adapter, demo jobs, end-to-end

**Files:**
- Create: `src/Scheduling/Infrastructure/Laravel/LaravelScheduler.php`, `app/Jobs/Scheduled/{WriteHeartbeat,GenerateSlowReport}.php`
- Modify: `SchedulingServiceProvider` (bind `Scheduler` → `LaravelScheduler`, register with Laravel's `Schedule`), `config/scheduler-tasks.php` (demo tasks)
- Test: `tests/Integration/Scheduling/Laravel/LaravelSchedulerTest.php`, `tests/EndToEnd/ScheduleRunTest.php`, `tests/Unit/Jobs/Scheduled/{WriteHeartbeatTest,GenerateSlowReportTest}.php`

**Interfaces:**
- Consumes: Task 6 `Scheduler`, `TaskRegistry`, `ScheduledSlot`; Task 8 `Clock`.
- Produces: `final class LaravelScheduler implements Scheduler { __construct(TaskRegistry $tasks); schedule(ScheduledTask): void; tasks(): list<ScheduledTask>; registerWith(Schedule $schedule, ScheduledSlot $slot): void }`. Provider: `$this->callAfterResolving(Schedule::class, fn (Schedule $s) => $scheduler->registerWith($s, ScheduledSlot::fromDateTime($clock->now())))` — the slot is computed **once** per `schedule:run` process.
- Each task becomes `$schedule->command('scheduler:run-task', [$id, $slot])->cron($expr)->timezone($tz)->runInBackground()->name($id)->appendOutputTo(storage_path('logs/scheduler.log'))`.
- Demo tasks: `demo.heartbeat` `* * * * *` → `WriteHeartbeat` (logs `heartbeat <slot>` at info); `demo.slow-report` `*/2 * * * *` → `GenerateSlowReport` (sleeps 150 s, then logs) — shows overlap skipping and lease renewal in the two-container demo.

- [ ] **Step 1: Write failing tests:**
  - `LaravelSchedulerTest::testRegistersEveryTaskAsBackgroundCommandWithSameSlot` — two tasks; inspect `$schedule->events()`: each `command` string contains `scheduler:run-task`, the task id and `2026-12-03T08:00Z`; `expression` equals the cron; `timezone` equals the task's; `runInBackground` true.
  - `LaravelSchedulerTest::testScheduleAddsToRegistryAndTasksListsThem`.
  - Demo job tests: `WriteHeartbeat` logs one info line containing the slot (spy logger); `GenerateSlowReport` with an injected `Clock` fake sleeps 150 000 ms of fake time then logs.
  - `ScheduleRunTest` (helper: if current second ≥ 50, sleep until the next minute so both runs share a slot):
    - `testScheduleRunExecutesDueTasksInBackground` — run `php artisan schedule:run`; poll the ledger up to 15 s; `fixture.recording` `succeeded`, `fixture.failing` `failed` with error `RuntimeException (exit code 1)`; the record file contains `fixture.recording <current slot>`.
    - `testConcurrentScheduleRunsExecuteEachTaskOncePerSlot` — start two `schedule:run` processes at once; after ≤ 15 s exactly one ledger row per task for the slot and exactly one `fixture.recording` line in the record file.

- [ ] **Step 2: Run** → FAIL. **Step 3: Implement.** **Step 4: Run** `dc composer check` → PASS.

- [ ] **Step 5: Manual demo check**

Run: `make up`, wait 3 minutes, then `docker compose exec mysql mysql -uscheduler -pscheduler scheduler -e "SELECT task_id, slot, host, outcome FROM scheduled_task_runs ORDER BY id"`.
Expected: one row per task per slot, hosts mixed between `scheduler-1` and `scheduler-2`, `demo.slow-report` never two `succeeded` rows overlapping in time. Then `make down`.

- [ ] **Step 6: Commit:** `feat(scheduling): plug tasks into laravel scheduler`.

---

### Task 11: Czech README

**Files:**
- Create: `README.md`
- Modify: `AGENTS.md` (link README sections), `src/*/AGENTS.md` if anything changed during implementation

- [ ] **Step 1: Write `README.md` in Czech** with these sections, content taken from the spec (no names, formal tone):
  1. *O čem to je* — the problem in 3 sentences.
  2. *Rychlý start* — `make setup`, `make check`, `make up`, the SQL query from Task 10 Step 5.
  3. *Architektura* — the module/layer picture and the run flow (`schedule:run` → supervisor → worker), plus a text diagram.
  4. *Rozhraní* — every interface from spec §6 with full signatures and one line on each parameter.
  5. *Rozhodnutí a alternativy* — spec §5.1–5.7, each with the rejected options and the reason; Laravel 13 vs the 12.x link.
  6. *Proč je Laravel mutex nespolehlivý a co dělá ten náš jinak* — spec §4 mapped point by point.
  7. *Přechod na crunz* — what a crunz backend would be: a tasks file that reads `Scheduler::tasks()` and emits one crunz event per task running `php artisan scheduler:run-task <id> <slot>`; nothing else changes.
  8. *Shell příkazy (crony) v produkci* — why tasks are PHP jobs only now, why shell commands would be better once real crontab lines migrate, and the change: a second task type (`ShellCommandTask` with `list<string> $command`), a branch in the worker that runs it via `Process`, no change to `Scheduler`/`Mutex`.
  9. *Předpoklady* — multi-server, MySQL and Redis available, NTP-synced clocks, UTC default, no deadline.
  10. *Známá omezení* — spec §7 and §7a (killed supervisor leaves `outcome = NULL`, lock lost mid-run, DST double/skip, worker output buffered in memory).
  11. *Otázky pro vývojáře* — e.g. real server count and Redis persistence settings, whether jobs are idempotent, ProxySQL/Galera usage (breaks `GET_LOCK`), whether run history needs retention, whether queues (Kafka/RabbitMQ) should execute jobs instead of worker processes.
  12. *Kvalita* — the tools and levels, hooks, CI, how tests are split.

- [ ] **Step 2: Verify** every command in the README runs as written (`make setup`, `make check`, `make up`, the SQL query) and `dc composer check` passes.

- [ ] **Step 3: Commit:** `docs: add czech readme with decisions and assumptions`.
