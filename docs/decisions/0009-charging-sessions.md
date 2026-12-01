# ADR-0009: Charging sessions, locking and money

- **Status:** Accepted
- **Date:** 2026-11-30
- **Task:** [004](../features/004-charging-sessions.md)

## Context
Sessions start and stop on stations, cost money and are created concurrently. We need a relationship to stations, a rule "one active session per station", safe deletion of stations, exact money and a way to add API endpoints without breaking `v1`.

## Decision
- **Model:** `ChargingSession` (many-to-one to `ChargingStation`, no inverse collection) with foreign key `ON DELETE RESTRICT`. Indexes `(station_id, status)` and `(started_at)`. Statuses `active`, `completed`.
- **Pessimistic lock for start:** in a transaction, `SELECT ... FOR UPDATE` on the station row, then check status and active session, then insert. MySQL has no partial unique index, so the lock enforces the rule. `StationService::delete()` takes the same lock and refuses a station with sessions, so delete and start cannot interleave; the foreign key is the safety net.
- **Optimistic lock for stop:** `#[ORM\Version]` column; a concurrent change makes the flush fail and the API answers 409.
- **`Transactions` helper** instead of `EntityManager::wrapInTransaction()`, which closes the entity manager when the callback throws; a business conflict must not do that.
- **Money:** integer cents plus a currency code; cost = `energyWh * priceCentsPerKwh / 1000`, rounded half up, integers only. The tariff is configuration (`app.tariff.*`, validated at construction) and is copied onto each session at start (snapshot).
- **Overflow guards:** meter 0..2,000,000,000 Wh (fits INT), energy per session at most 1,000,000 Wh, price at most 10,000 cents/kWh; the cost stays below 10,000,000. Checked in `SessionService`/`CostCalculator`, the only places for the rules.
- **API:** new routes only, declared in YAML (`config/routes/api_sessions.yaml`); the stations API keeps attributes. Stop is `POST /sessions/{id}/stop` (a state transition), not a PATCH of `status`. State conflicts are 409.
- **Backward compatibility:** `v1` stays; nothing is removed or renamed. One behaviour change: `DELETE /api/v1/stations/{id}` answers 409 for a station that has sessions (and the web delete shows a message). Before this task such a station could not exist.

## Consequences
- A station with sessions can never be deleted (no archive concept yet).
- Changing the tariff later affects only new sessions.
- Row locks serialize starts per station only; other stations are unaffected.
- A real two-request race is not reproducible in PHPUnit; the lock tests hold the row on a second connection instead.

## Update (2026-12-01, implementation evolved)
- Stop is no longer only optimistic: `SessionService::stop()` locks and reloads the session row (pessimistic), checks the status and compares the version; Doctrine's version check stays as a safety net. Reason: two concurrent stops could end in a unique-key error instead of a clean 409.
- Two more session indexes exist (stale detector, reports): [ADR-0012](0012-stale-session-detection-and-scheduler.md), [ADR-0013](0013-reporting-and-database-performance.md).

## Alternatives considered
- Unique index on an "active" generated column: clever, but harder to explain and to change.
- Only optimistic locking for start: cannot protect an insert of a new row.
- A `Tariff` entity: more CRUD for no learning gain now.
- Floats for money: rounding errors.
- Cascade delete of sessions: destroys billing history.
