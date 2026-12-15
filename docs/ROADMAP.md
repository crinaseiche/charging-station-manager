# Roadmap

Status of every task. Details live in the linked feature docs; keep this file short. Last updated: 2026-12-15.

## Tasks
| Task | Title | Status | Evidence | Doc |
|---|---|---|---|---|
| 001 | Bootstrap Symfony and Docker environment | Done | `ec487d1` on `main` | [001](features/001-environment-bootstrap.md) |
| 002.1 | Charging station persistence | Done | `93b0697` on `main` | [002.1](features/002.1-charging-station-persistence.md) |
| 002.1.1 | Project documentation and agent context | Done | PR #1 merged, `762e7b4` on `main` | [002.1.1](features/002.1.1-project-documentation.md) |
| 002.1.2 | Continuous integration (GitHub Actions) | Done | PR #2 merged (squash), `f49fbc7` on `main`; CI green | [002.1.2](features/002.1.2-continuous-integration.md) |
| 002.2 | Charging station management (web CRUD) | Done | PR #3 merged (squash), `b3c6792` on `main` | [002.2](features/002.2-station-management.md) |
| 003 | Charging station REST API | Done | PR #4 merged (squash), `4e49b4a` on `main` | [003](features/003-station-rest-api.md) |
| 004 | Charging sessions (API and web) | Done | PR #5 merged (squash), `e06f1cd` on `main` | [004](features/004-charging-sessions.md) |
| 005 | Asynchronous payments and invoices (Messenger, worker, events) | Done | PR #6 merged (squash), `63a7de9` on `main`; CI green | [005](features/005-asynchronous-payments.md) |
| 006 | Authentication and authorization | Done | PR #6 merged (squash), `63a7de9` on `main`; CI green | [006](features/006-authentication-and-authorization.md) |
| 007 | Stale session detection, console command, Scheduler | Done | PR #6 merged (squash), `63a7de9` on `main`; CI green | [007](features/007-stale-session-detection.md) |
| 008 | Reporting and database performance (EXPLAIN) | Done | PR #6 merged (squash), `63a7de9` on `main`; CI green | [008](features/008-session-reporting.md) |
| 009 | Backward compatibility, safe migration, legacy refactoring | Done | PR #6 merged (squash), `63a7de9` on `main`; CI green | [009](features/009-backward-compatibility.md) |
| 010 | Learning guides for interview preparation | Done (docs only) | PR #6 merged, `63a7de9` on `main` | [docs/learning/](learning/README.md) |
| 011 | Fixes from the independent cloud review | Done | PR #6 merged, `63a7de9` on `main`; `composer ci` 311 tests | [011](features/011-ultrareview-fixes.md) |
| 012 | Station occupancy: availability, active session, filter | Done | PR #9 merged, `992caf8` on `main`; independent browser QA 13/13 | [012](features/012-station-occupancy.md) |
| 013 | Pagination and filters for the web stations list | Done | PR #10 merged, `a871fa3` on `main`; independent browser QA 15/15, no index needed (EXPLAIN) | [013](features/013-station-list-pagination.md) |
| 014 | Pagination for the web sessions list | Done | PR #11 merged, `4c1f5ae` on `main`; independent browser QA 18/18, EXPLAIN-driven "ids first" query | [014](features/014-session-list-pagination.md) |
| 015 | QA infrastructure: isolated QA stack and independent browser QA agent | Done | PR #8 merged, `37651cc` on `main`; sign-out CSRF bug found by the QA agent and fixed | [015](features/015-qa-infrastructure.md) |
| 016 | Status filter on the sessions list; web page size 5 | Done | PR #12 merged, `0c1bedb` on `main`; `composer ci` 563 tests | [016](features/016-session-status-filter.md) |
| 017 | Session report reads the stored energy (`energy_wh`) | Done | PR #15 merged (squash), `2091657` on `main`; `composer ci` 565 tests; index widened by measurement; dev migrated | [017](features/017-report-reads-energy-wh.md) |
| 018 | RabbitMQ event workflow behind a Messenger outbox relay (increment A) | Done | A1 merged (PR #17, `6564512`); A2–A4 (outbox, relay, consumers, retries, QA/CI, measurements) merged 2026-12-14 (PR #18, `d783b37`); user lab pending | [018](features/018-rabbitmq-event-workflow.md) |
| 019 | Telemetry throughput: Messenger vs native consumer, prefetch, backpressure (Task 018 increment B) | Done | Merged 2026-12-14 (PR #19, `c741daf`), `composer ci` 596 tests, code-reviewed; user lab pending | [019](features/019-telemetry-throughput.md) |
| 020 | DynamoDB (Local) as the telemetry store: key design, GSI, conditional writes, API, experiments | Done | Merged 2026-12-14 (PR #20, `cf69a61`), `composer ci` 616 tests, code-reviewed and fixed; user lab pending | [020](features/020-dynamodb-telemetry-store.md) |
| 021 | Redis: report cache-aside with event-driven invalidation, shared rate limiter (login throttling + per-user API limit), locks, experiments | Done | Merged 2026-12-14 (PR #21, `94e0fa5`), `composer ci` 628 tests, code-reviewed and fixed; integration check on `main`: Redis outage on the dev stack, worker reconnect fix (PR `fix/redis-worker-reconnect`); user lab pending | [021](features/021-redis-cache-and-rate-limiting.md) |
| 022 | Live charging session monitoring: charger ingestion endpoint, DynamoDB as the only telemetry store, per-station Redis limit, Live page and session chart, simulator | In progress | Branch `feature/task-022-session-monitoring`, `composer ci` 665 tests, live E2E on dev, independent code review fixed, browser QA on QA; PR #23 open, not merged | [022](features/022-live-session-monitoring.md) |

## Current state and next step
- On `main`: Docker environment, Symfony 7.4, stations (web and REST API), charging sessions with locking and tariff snapshots, payments with Messenger and a worker, invoices, authentication (session for the web, bearer tokens for the API, roles, voters), scheduler, reports, compatibility work (the report reads the stored `energy_wh` since Task 017), learning guides, CI; since Tasks 018–021 also RabbitMQ (outbox relay, event consumers, telemetry), DynamoDB Local (telemetry store) and Redis (report cache, shared rate limiting); `composer ci` passes with 629 tests. On the Task 022 branch: live session monitoring gives telemetry its business use (DynamoDB only, MySQL `meter_reading` dropped). The API requires a token (breaking for the formerly open API, [ADR-0011](decisions/0011-authentication-and-authorization.md)).
- Quality gate: `composer ci` (PHPStan level 8, code style, audit, lints, migrations, tests) runs locally and in GitHub Actions on every pull request and push to `main`.
- Branch protection on `main`: pull request required (squash merge only), required checks `Static checks` and `Database and tests`, linear history, no force push. All work goes through a feature branch and a pull request.
- Next: review and merge of Task 022 (owner); labs of Tasks 018–021 (the user's own runs). Integration check of `main` with all four stores done 2026-12-14 (tests, QA, end-to-end smoke, Redis outage). Candidates after that: the `energy_wh` contract step (CHECK constraint, read only the column, drop the meters from the report index), notify operators about stale sessions, a real payment provider adapter, continuous deployment.

## Open items
- The test database `<MYSQL_DATABASE>_test` needs a one-off grant on each fresh DB volume (README, "Test database").
- Docker Compose commands run outside the Claude Code sandbox (`excludedCommands` in `.claude/settings.json`); never pipe or chain them outside quotes.
- Sandbox placeholder files (`.bashrc`, `.zprofile`, `.idea`, `.vscode`, `.claude/hooks` and similar) appear untracked in `git status`; never stage them (stage files by name).
- Workers and the scheduler load the compiled container at start: after `cache:clear`, a deployment or a migration that rebuilds the dev cache, restart them (`restart worker scheduler`); Docker also restarts a crashed one.
- Known limitations: provider call under a row lock ([ADR-0010](decisions/0010-asynchronous-payments-with-messenger.md)); login timing is not constant ([ADR-0011](decisions/0011-authentication-and-authorization.md)); one scheduler instance only ([ADR-0012](decisions/0012-stale-session-detection-and-scheduler.md)).
- Deliberate leftover: `events_failed` holds message 135 (retry lab, `ST-NOTIFY-DOWN-1`); do not delete without approval ([018](features/018-rabbitmq-event-workflow.md)).
- Benchmarks (Tasks 018–021) are single runs on one WSL2 laptop, dev settings for the event pipeline; DynamoDB Local timings say nothing about AWS; the same-session MySQL sink comparison for Task 020 was not run (refused by the agent's permission check). Not capacity numbers.
- OpenAPI attributes: the code uses `OpenApi\Attributes\*`, deprecated since swagger-php 7.0 (removed in 8.0; installed 7.11.0) in favour of `OpenApi\Spec\*`. They are kept because NelmioApiDocBundle 5.14.0 is built on the older `OpenApi\Annotations` classes: `Spec\Response` rejects Nelmio's `Model` as content (tried 2026-11-30), and Nelmio's own `Model` extends the deprecated `Attributes\Attachable`, which logs the only runtime deprecation. Migrate once a Nelmio release supports `OpenApi\Spec`, and before moving to swagger-php 8 (see [ADR-0008](decisions/0008-rest-api-conventions.md)). Not silenced, no downgrade.

## Backlog (unscheduled ideas, not commitments)
Operators and customers as entities, external integrations, a real payment provider, notifications, continuous deployment, AWS infrastructure.
