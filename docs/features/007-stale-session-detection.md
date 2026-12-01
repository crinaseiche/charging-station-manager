# Task 007 – Stale Session Detection, Console Command and Scheduler

- **Status:** Done (PR #6 merged, `63a7de9` on `main`)
- **Branch / commit:** `feature/task-005-payments-security-scheduling`
- **Decisions:** [ADR-0012](../decisions/0012-stale-session-detection-and-scheduler.md)

## Requirements
A console command that detects charging sessions that have been active for an unusually long time; Symfony Scheduler for periodic execution; flag sessions for operator review instead of completing them; document scheduler and worker operation.

## Implementation summary
- `ChargingSession::staleFlaggedAt` + migration `Version20261129235800` (nullable column, index `(status, started_at)`).
- `StaleSessionDetector`, command `app:sessions:flag-stale` (`--hours`, `--dry-run`), `FlagStaleSessions` / `PurgeExpiredApiTokens` messages and handlers, `App\Schedule` (every 10 minutes and every hour), command `app:tokens:purge-expired`.
- API: `stale` and `staleFlaggedAt` in the session response (additive), `stale` list filter. Web: badge, banner, filter link.
- `compose.yaml`: the worker consumes `async` and `scheduler_default`.
- **Update (2026-12-01):** the scheduler is now a separate service and the index is `(status, stale_flagged_at, started_at)`; see the update in [ADR-0012](../decisions/0012-stale-session-detection-and-scheduler.md).

## Verification
Agent-verified locally in Docker (2026-11-30):
- `composer ci`: PHPStan level 8, **239 tests at the time of the commit** (223 before; the branch now has 299). New tests: only old active sessions are flagged, repeated runs flag once, dry run changes nothing, custom and invalid thresholds, command output and option validation, schedule triggers, handlers, API filter and fields, web badge and banner.
- Dev database: migration applied (`Executed 5, New 0`); `app:sessions:flag-stale --dry-run --hours=1` reported no stale sessions; `--hours=abc` was rejected; `debug:scheduler` lists both jobs with their next run; the worker log shows `Consuming messages from transports "async, scheduler_default"`.
- A real scheduled tick was observed in the `scheduler` container log (2026-11-30 00:19:33 UTC): `Received message App\Message\FlagStaleSessions`, handled by `FlagStaleSessionsHandler`, acknowledged. The same log showed a Doctrine deprecation (string sort direction in `orderBy`), fixed afterwards with the ORM's `SortDirection` enum.
- Not verified: behaviour of a failing scheduled job (whether the failed message reaches the failure transport), and two scheduler instances at once.

## Known limitations / follow-ups
- No notification to operators; no UI button to "acknowledge" a flag.
- Several worker replicas would each run each job (idempotent, see ADR-0012).
- Guide: [docs/learning/console-and-scheduler.md](../learning/console-and-scheduler.md).
