# Roadmap

Status of every task. Details live in the linked feature docs; keep this file short. Last updated: 2026-11-28.

## Tasks
| Task | Title | Status | Evidence | Doc |
|---|---|---|---|---|
| 001 | Bootstrap Symfony and Docker environment | Done | `ec487d1` on `main` | [001](features/001-environment-bootstrap.md) |
| 002.1 | Charging station persistence | Done | `93b0697` on `main` | [002.1](features/002.1-charging-station-persistence.md) |
| 002.1.1 | Project documentation and agent context | Done | PR #1 merged, `762e7b4` on `main` | [002.1.1](features/002.1.1-project-documentation.md) |
| 002.1.2 | Continuous integration (GitHub Actions) | Done | PR #2 merged (squash), `f49fbc7` on `main`; CI green | [002.1.2](features/002.1.2-continuous-integration.md) |
| 002.2 | Charging station management (web CRUD) | In progress | branch `feature/task-002-2-station-management`; plan approved | [002.2](features/002.2-station-management.md) |

## Current state and next step
- Implemented: Docker environment, Symfony 7.4 base, `ChargingStation` persistence with migration and 13 passing tests. No controllers, UI or API exist yet.
- Quality gate: `composer ci` (PHPStan level 8, code style, audit, lints, migrations, tests) runs locally and in GitHub Actions on every pull request and push to `main`.
- Branch protection on `main` (ruleset): pull request required (squash merge only, no approvals needed), required checks `Static checks` and `Database and tests` with the branch up to date, linear history, no force push, no deletion. All work goes through a feature branch and a pull request.
- Next: implement 002.2 (plan approved), then open a pull request; no commit or push without approval, and the pull request is merged by the project owner.

## Open items
- The test database `<MYSQL_DATABASE>_test` needs a one-off grant on each fresh DB volume (README, "Test database").
- Docker commands cannot run inside the Claude Code sandbox; they need explicit approval to run outside it.
- Sandbox placeholder files (`.bashrc`, `.zprofile`, `.idea`, `.vscode`, `.claude/agents` and similar) appear untracked in `git status`; never stage them (stage files by name).
- Remove the `schema_filter` in `doctrine.yaml` when Messenger is introduced ([ADR-0005](decisions/0005-ignore-messenger-table-in-schema-diff.md)).

## Backlog (unscheduled ideas, not commitments)
Taken from the project overview and earlier "out of scope" lists: REST API for external consumers, authentication and authorization, operators, charging sessions, external integrations, Messenger workers and scheduled jobs, continuous deployment, AWS infrastructure.
