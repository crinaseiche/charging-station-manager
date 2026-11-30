# Task 012 – Station occupancy

- **Status:** Implemented; verified by the agent (`composer ci`) and by the independent QA agent in a browser (run o1); in review.
- **Branch / commit:** `feature/task-012-station-occupancy`
- **Decisions:** none new (no ADR: a derived read model, easy to change). Builds on [ADR-0009](../decisions/0009-charging-sessions.md), [ADR-0014](../decisions/0014-backward-compatibility-strategy.md).

## Requirements
Show whether a station is in use. Keep the operational status (set by people) apart from the occupancy (follows from the sessions); list availability, start time and a session link; expose `activeSession` in the API without breaking clients; filter by occupancy in the web list (dropdown) and the API; hide Delete for stations with session history (server check stays); no N+1; nothing persisted, no migration, no dependency. Out of scope: pagination of the web list, filters other than occupancy on the web list, any change to authorization.

## Rules
| Occupancy | When |
|---|---|
| `charging` | the station has an active session, **whatever its status** (a car is connected; the operator must see and stop it) |
| `available` | status `active` and no active session |
| `unavailable` | any other status and no active session |

One place decides: `StationOccupancy::resolve()`. The SQL filter mirrors it (`EXISTS` / `NOT EXISTS`).

## Implementation summary
- New: `Enum\StationOccupancy`, `Api\ActiveSessionSummary`.
- API: `StationView` gains `occupancy` and nullable `activeSession {id, startedAt}` (additive, on every station response); `GET /api/v1/stations?occupancy=` (422 for unknown values). Existing fields unchanged; the contract test still checks them.
- Web: Availability column (badge, "since ... UTC", `Session #n` link), occupancy dropdown (GET form), "Has sessions" instead of Delete for admins on stations with sessions (list and detail page).
- Queries (`ChargingStationRepository`, `ChargingSessionRepository`):
  1. filter: correlated `EXISTS` / `NOT EXISTS` on `charging_session`, shared by the list and the count;
  2. `activeForStations(ids)`: one query, scalar hydration (3 columns, no entities), `station_id IN (...) AND status = 'active'`;
  3. `stationIdsWithSessions(ids)`: one `SELECT DISTINCT station_id ... IN (...)`, only run for admins.
- Authorization unchanged: `STATION_DELETE` stays admin only in the voter ("has history" is state, not permission). `/sessions/{id}` needs `ROLE_VIEWER`, so every signed-in user can follow the link; stopping still needs `ROLE_OPERATOR`.
- Operators can put a station into maintenance while it charges (existing voter rule) and can still stop that session: `SessionService::stop()` never looks at the station status.

## Verification
Agent-verified locally in Docker (2026-12-01):
- `composer ci` passes: PHPStan level 8, code style, lints, migrations and schema, **349 tests / 1370 assertions** (311 before); 350 after merging Task 015 (its CSRF regression test).
- New tests: all six status x session combinations; the filter (each value, with `status`, `q`, pagination totals, contradictory combination = empty); unknown value 422; no token 401; fields on show, list, create, PATCH; maintenance + running session = `charging`; operator stops a session after maintenance (API and web); read-only fields rejected in a body; web column, dropdown, link, viewer follows the link but cannot stop; Delete hidden for admin with history and never shown to viewer/operator; forged POST still refused; **query count identical for 1 and 8 stations** (API and web).
- EXPLAIN / EXPLAIN ANALYZE on the **test** database seeded with `app:perf:seed` (2000 stations, 100,000 sessions, 101 active, at most one per station; removed afterwards):
  - Filter, default optimizer: MySQL did **not** use `(station_id, status)`. It materializes the active sessions through the covering index `idx_charging_session_report` (status first, contains station_id): 101 rows read, 0.25 ms (`charging`), 3.2 ms (`available`); the history (99,900 rows) is never read. With `semijoin=off` (per-station subquery) it does use `idx_charging_session_station_status` as a covering lookup, but is slower (about 6 ms). The station table is scanned (2001 rows) in both: the web list is unpaginated.
  - `activeForStations`: range scan on `(station_id, status)` (`type=range`, 48 rows for 48 ids, 0.14 ms).
  - `stationIdsWithSessions`: covering skip scan for deduplication on the foreign-key index `IDX_FBAE428021BDB235` (0.8 ms), no table rows.
  - No new index. Conclusion: the filter cost follows the number of active sessions; the plan depends on the optimizer, so re-check after index changes.
Independent browser QA (`qa-tester`, run o1, 2026-11-30, QA copy rebuilt from the merged branch, synthetic users, `QA-` data created through the UI; summary in [qa/012-report-o1.md](../qa/012-report-o1.md)): **13 of 13 scenarios PASS, 0 FAIL, S1-S3 none**. Covered C1-C8: availability per station, "since ... UTC" and session link, the dropdown filter, status apart from occupancy, maintenance while charging and stopping that session as operator, "Has sessions" instead of Delete for admins (list and detail), operator and viewer views (viewer follows the link, cannot stop, forged GET `/stations/{id}/delete` answers 403), invalid `occupancy` values ignored (200, full list), Swagger UI lists the `occupancy` parameter and the `activeSession` field. Cost: 92,841 tokens, 121 tool calls, about 134 s (harness figures). Three S4 observations, no change needed: operators cannot edit a station in maintenance (intended, see `StationVoter`); dev-mode exception page on 403 (QA runs in dev); the list table is wider than a 375 px window.

## Known limitations / follow-ups
- The station list table does not fit a 375 px window (found by QA, S4); a layout task, not part of this one.
- The occupancy is a snapshot; `SessionService::start()` (station row lock) stays the authority.
- The web list is not paginated; `IN` lists grow with the table. Paginate before large fleets.
- The dropdown is the only web filter (the list had none); there is nothing else to preserve yet.
- `IDX_FBAE...` (foreign key) and `idx_charging_session_station_status` overlap on `station_id`; not changed here.
