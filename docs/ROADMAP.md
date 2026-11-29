# Roadmap

Status of every task. Details live in the linked feature docs; keep this file short. Last updated: 2026-11-30.

## Tasks
| Task | Title | Status | Evidence | Doc |
|---|---|---|---|---|
| 001 | Bootstrap Symfony and Docker environment | Done | `ec487d1` on `main` | [001](features/001-environment-bootstrap.md) |
| 002.1 | Charging station persistence | Done | `93b0697` on `main` | [002.1](features/002.1-charging-station-persistence.md) |
| 002.1.1 | Project documentation and agent context | Done | PR #1 merged, `762e7b4` on `main` | [002.1.1](features/002.1.1-project-documentation.md) |
| 002.1.2 | Continuous integration (GitHub Actions) | Done | PR #2 merged (squash), `f49fbc7` on `main`; CI green | [002.1.2](features/002.1.2-continuous-integration.md) |
| 002.2 | Charging station management (web CRUD) | Done | PR #3 merged (squash), `b3c6792` on `main` | [002.2](features/002.2-station-management.md) |
| 003 | Charging station REST API | Done | PR #4 merged (squash), `4e49b4a` on `main` | [003](features/003-station-rest-api.md) |
| 004 | Charging sessions (API and web) | Implemented, verified locally and manually (web UI); pull request awaiting review | branch `feature/task-004-charging-sessions` | [004](features/004-charging-sessions.md) |

## Current state and next step
- Implemented on `main`: Docker environment, Symfony 7.4 base, `ChargingStation` persistence with migration, CI, the web UI for managing stations. the versioned REST API for stations with OpenAPI docs. On the 004 branch (not merged yet): charging sessions (start/stop, cost, locking) in the API and a minimal web UI; `composer ci` passes with 149 tests. No authentication exists.
- Quality gate: `composer ci` (PHPStan level 8, code style, audit, lints, migrations, tests) runs locally and in GitHub Actions on every pull request and push to `main`.
- Branch protection on `main` (ruleset): pull request required (squash merge only, no approvals needed), required checks `Static checks` and `Database and tests` with the branch up to date, linear history, no force push, no deletion. All work goes through a feature branch and a pull request.
- Next: review and merge task 004; then, in this order: asynchronous simulated payments with Messenger and a minimal invoice (005), authentication and authorization (also for `/api` and `/api/doc`), and a scheduled job that flags sessions left open too long.

## Open items
- The test database `<MYSQL_DATABASE>_test` needs a one-off grant on each fresh DB volume (README, "Test database").
- Docker commands cannot run inside the Claude Code sandbox; they need explicit approval to run outside it.
- Sandbox placeholder files (`.bashrc`, `.zprofile`, `.idea`, `.vscode`, `.claude/agents` and similar) appear untracked in `git status`; never stage them (stage files by name).
- Remove the `schema_filter` in `doctrine.yaml` when Messenger is introduced ([ADR-0005](decisions/0005-ignore-messenger-table-in-schema-diff.md)).
- OpenAPI attributes: the code uses `OpenApi\Attributes\*`, deprecated since swagger-php 7.0 (removed in 8.0; installed 7.11.0) in favour of `OpenApi\Spec\*`. They are kept because NelmioApiDocBundle 5.14.0 is built on the older `OpenApi\Annotations` classes: `Spec\Response` rejects Nelmio's `Model` as content (tried 2026-11-30), and Nelmio's own `Model` extends the deprecated `Attributes\Attachable`, which logs the only runtime deprecation. Migrate once a Nelmio release supports `OpenApi\Spec`, and before moving to swagger-php 8 (see [ADR-0008](decisions/0008-rest-api-conventions.md)). Not silenced, no downgrade.

## Backlog (unscheduled ideas, not commitments)
Taken from the project overview and earlier "out of scope" lists: authentication and authorization, operators, charging sessions, external integrations, Messenger workers and scheduled jobs, continuous deployment, AWS infrastructure.
