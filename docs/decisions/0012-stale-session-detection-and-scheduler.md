# ADR-0012: Stale session detection with console command and Scheduler

- **Status:** Accepted
- **Date:** 2026-11-30
- **Task:** [007](../features/007-stale-session-detection.md)

## Context
A session whose stop was never sent keeps a station "busy" and the customer is never billed. The application cannot stop it by itself (the meter reading is missing), so an operator must review it. Detection has to run periodically and be safe to repeat.

## Decision
- **Flag, do not complete:** `ChargingSession::staleFlaggedAt` (nullable) marks a session that has been active longer than `app.session.stale_after_hours` (12). The session stays `active` and can still be stopped normally; the API exposes `stale` and `staleFlaggedAt`, the filter `stale=true|false`, and the web UI shows a "Review" badge, a banner and a filter.
- **One service, three entry points:** `StaleSessionDetector` is called by the console command `app:sessions:flag-stale [--hours] [--dry-run]`, by the message handler for the scheduler, and by tests. Business logic is not in the command.
- **Scheduler:** `App\Schedule` (`#[AsSchedule]`) emits `FlagStaleSessions` every 10 minutes and `PurgeExpiredApiTokens` every hour as normal Messenger messages; the existing worker consumes `async` and `scheduler_default`. The schedule is stateful (cache) and `processOnlyLastMissedRun` avoids replaying the past after downtime.
- **Idempotent and bounded:** the query excludes flagged sessions, so repeated or overlapping runs are harmless; each run flags at most 500 sessions, oldest first, using the new `(status, started_at)` index.
- **Migration is expand-only:** nullable column without a default plus an index; old code keeps working while the new code deploys.

## Consequences
- With several worker replicas every replica would run every job. The jobs are idempotent, so this is wasteful but correct; for heavier jobs add `symfony/lock` or run one scheduler worker.
- Flagging does not notify anyone yet; a next step is an event/e-mail to operators (async).
- A flagged session that is stopped stays flagged (history).

## Update (2026-12-01, implementation evolved)
- The scheduler is a separate Compose service (`messenger:consume scheduler_default`); `worker` consumes only `async`. So the alternative rejected below was adopted: a slow job cannot hold up payments. Exactly one scheduler instance.
- `ChargingSession::complete()` clears the flag; the history is only in the log.
- The index is `(status, stale_flagged_at, started_at)` (migration `Version20261130000310`).

## Alternatives considered
- Auto-stop with the last known meter value: invents data and billing.
- Cron on the host or in the container: works, but is outside the application, harder to test and to reason about with workers.
- A separate scheduler container: more moving parts; the worker already exists.
