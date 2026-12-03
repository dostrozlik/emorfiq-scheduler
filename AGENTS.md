# Agent instructions

Task scheduler with a distributed mutex (Laravel 13, PHP 8.5, MySQL, Redis), built as a job-application assignment.
Design: `docs/superpowers/specs/2026-12-03-scheduler-mutex-design.md`.

README (Czech, for the hiring team) is the record of decisions; keep it in sync when behaviour changes:
- interfaces with full signatures: `README.md#4-rozhraní`;
- decisions and rejected alternatives: `README.md#5-rozhodnutí-a-alternativy`;
- assumptions: `README.md#9-předpoklady`; known limitations: `README.md#10-známá-omezení`.

## Commands

Never run PHP or Composer on the host. Everything runs in Docker; `dc` below means `docker compose run --rm -T app`.

- `make setup` builds the image, installs dependencies and enables the git hooks.
- `make check` runs the full gate: composer validate, ECS, PHPStan, Deptrac (uncovered dependencies fail too), PHPUnit.
- Never run two `make check` / `composer check` (or PHPUnit) at once: they share the `scheduler_test` database and truncate each other's tables.
- `make test ARGS="--filter X"` runs PHPUnit with arguments.
- `make up` / `make down` start/stop MySQL, Redis and two scheduler containers.
- `make shell` opens a shell in the app container.
- `dc composer require <pkg>` or any other command runs the same way.
- `dc vendor/bin/ecs check --fix` fixes code style.

## Layers

Deptrac (`deptrac.yaml`) is the source of truth for what may import what; read it before adding an import.

- Domain code imports no framework or infrastructure code.
- Infrastructure code never imports Laravel; only the `Laravel/` sub-namespaces do.
- Scheduling uses the mutex only through its Domain interfaces.
- `src/Shared/Infrastructure` (`Emorfiq\Shared\Infrastructure`) holds infrastructure both modules use (`MySqlConnectionFactory` and its `ConnectionFailed`, `ConnectionLost` for telling a lost connection from other query failures); it depends on nothing but PHP and PDO.
- Run `dc vendor/bin/deptrac analyse` after moving or adding classes.

Module details: `src/Mutex/AGENTS.md`, `src/Scheduling/AGENTS.md`.

## Code rules

- `declare(strict_types=1);` in every PHP file; classes `final` and `readonly` unless designed for extension.
- PHPStan level 10 and ECS must pass without baselines or ignores.
- Write code, comments and commit messages in English; comment only what the code cannot say.

## TDD

- Write the failing test first, watch it fail for the right reason, then write the minimum code.
- Every class has tests. Unit tests use fakes; integration tests use the real MySQL and Redis from Docker.

## Commits

- Conventional Commits: `type(scope): description`.
- Types: feat, fix, refactor, perf, style, test, docs, build, ops, chore.
- Description is lowercase imperative, no trailing period; subject at most 72 characters.
- Add a blank line, then a body explaining why; the commit-msg hook rejects a missing body for every type except chore (`fixup!`, `squash!` and `amend!` commits are exempt, but the message an `amend!` carries is checked).
- Fix earlier commits with `git commit --fixup <sha>` and `git rebase -i --autosquash` before pushing.
- The pre-commit hook runs `make check`; never skip it.
