# Symfony Console commands and the Scheduler

Decision record: [ADR-0012](../decisions/0012-stale-session-detection-and-scheduler.md).

## 1. Console commands
A command is a class with `#[AsCommand(name: 'app:...')]` and an `execute()` method; Symfony registers it automatically (autoconfiguration). It is run with `php bin/console <name>` (in Docker: `docker compose --env-file .env.docker exec php php bin/console ...`). Laravel comparison: Artisan commands (`$signature`, `handle()`); Symfony has the same input/output helpers (`SymfonyStyle` ≈ `$this->info()`, `$this->table()`).

Our commands (`src/Command/`):
| Command | What it does |
|---|---|
| `app:sessions:flag-stale [--hours=N] [--dry-run]` | flags sessions active longer than N hours (default 12) for operator review |
| `app:tokens:purge-expired` | deletes expired API tokens |
| `app:dev-users:create` | creates synthetic dev users (dev/test only) |
| `app:sessions:backfill-energy` | fills `energy_wh` of old completed sessions in batches |
| `app:report:explain` | shows the MySQL plan of the report queries (read-only) |
| `app:perf:seed` | synthetic data for EXPLAIN experiments (test environment only) |

Good command design (what we followed):
- **Thin command, logic in a service** (`StaleSessionDetector`): the same code runs from the command, the scheduler and tests.
- **Validate options** and return `Command::INVALID` for bad input (`--hours=abc`), `SUCCESS` or `FAILURE` otherwise (exit codes matter for cron/CI).
- **`--dry-run`** for anything that changes data.
- Idempotent: running it twice is harmless.
- Output with `SymfonyStyle` (`success`, `error`, `table`); no secrets in output.
- Test with `CommandTester` (`tests/Service/StaleSessionDetectorTest.php`, `tests/Command/*`). Note: `Application::find()` returns a lazy wrapper.

Try:
```bash
docker compose --env-file .env.docker exec php php bin/console list app
docker compose --env-file .env.docker exec php php bin/console app:sessions:flag-stale --dry-run --hours=1
docker compose --env-file .env.docker exec php php bin/console help app:sessions:flag-stale
```

## 2. The Scheduler component
Cron's problem: it lives outside the application, ignores your environment, and is hard to test. The Scheduler describes recurring jobs **in code**:
- `src/Schedule.php` (`#[AsSchedule]`, name `default`): `RecurringMessage::every('10 minutes', new FlagStaleSessions())` and `every('1 hour', new PurgeExpiredApiTokens())`.
- The schedule is exposed as the Messenger transport **`scheduler_default`**. A worker that consumes it turns each due trigger into a normal message; `FlagStaleSessionsHandler` / `PurgeExpiredApiTokensHandler` then run the work. So the scheduler **reuses Messenger**: retries, logs, `messenger:consume` all apply.
- `->stateful($cache)` remembers the last run (restart does not replay the past); `->processOnlyLastMissedRun(true)` runs a missed job once after downtime, not once per missed period.
- Triggers: `every('10 minutes')`, `cron('*/5 * * * *')`, `from(...)`, jitter, etc.
- Laravel comparison: `Schedule::command(...)->everyTenMinutes()` in `routes/console.php`, but Laravel needs a system cron entry calling `schedule:run` every minute; Symfony runs a long-lived worker.

Inspect and run:
```bash
docker compose --env-file .env.docker exec php php bin/console debug:scheduler      # jobs and next run times
docker compose --env-file .env.docker logs -f scheduler                             # triggers show up as received/handled messages
docker compose --env-file .env.docker exec php php bin/console messenger:consume scheduler_default --limit=1 -vv   # run one tick in the foreground
```

## 3. Workers and the scheduler together (operations)
- Two services ([compose.yaml](../../compose.yaml)): `worker` runs `messenger:consume async` (payments), `scheduler` runs `messenger:consume scheduler_default` (recurring jobs). They are separate so that a slow or failing job cannot hold up payments.
- Both exit after an hour or 128 MB on purpose; Docker restarts them (`restart: unless-stopped`). Code changes need `docker compose --env-file .env.docker restart worker scheduler`.
- Stopping the `worker`: queued payments wait in MySQL. Stopping the `scheduler`: the schedule is stateful, so the last missed run of each job happens when it is back.
- Several workers are safe for payments (row locks, unique keys). Keep exactly **one** scheduler: every instance would run every job. The jobs are idempotent, so this would be wasteful, not harmful; for heavier jobs add `symfony/lock`.
- Monitoring ideas: alert on `messenger:stats` growth, on the failure transport, and on "no `FlagStaleSessions` handled for 30 minutes" in the logs.

## 4. What the job does and why it flags instead of completing
A session that is still `active` after 12 hours is probably a forgotten stop. The app cannot stop it (no meter reading, no billing basis), so it sets `staleFlaggedAt`, logs a warning, and the UI shows a "Review" badge; an operator checks the charge point and stops the session normally. The service returns a `StaleFlagResult`: the selected `candidates` and the number of rows the UPDATE really changed (`flagged`); they differ when another run or an operator got there first, and the command then says "1 of 2 selected session(s) flagged" ([011](../features/011-ultrareview-fixes.md)). The query uses the `(status, stale_flagged_at, started_at)` index (it replaced the first `(status, started_at)` index in migration `Version20261130000310`; measured in [mysql-performance.md](mysql-performance.md), section 10): `WHERE status = 'active' AND started_at < ? AND stale_flagged_at IS NULL ORDER BY started_at LIMIT 500`.

## 5. Common mistakes
- Putting the logic in `execute()` (untestable, not reusable).
- Jobs that are not idempotent (a replayed or overlapping run duplicates work).
- Using the wall clock inside the logic without a way to test it (we pass the threshold, use `ClockInterface`, and tests create old sessions with explicit start times).
- Unbounded work per run (we cap at 500).
- Forgetting that the scheduler only runs while a process consumes `scheduler_default` (our `scheduler` service).
- Several scheduler consumers without a lock.

## 6. Interview questions
- **Cron vs Symfony Scheduler?** Code-defined schedules, testable, share Messenger infrastructure; need a running consumer; cron is simpler for one-off host jobs.
- **How do you make a scheduled job safe to run twice?** Idempotent query/update, unique keys, locks.
- **What does `processOnlyLastMissedRun` do?** After downtime, run once instead of replaying every missed tick.
- **Why flag instead of auto-complete?** Do not invent business data; keep a human in the loop; the flag is reversible.
- **How do you test a command?** `CommandTester` with a booted kernel; test the service separately.
- **How do you run only one scheduler in a cluster?** One dedicated consumer, or a lock keyed by the schedule.
