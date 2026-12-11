# ADR-0013: Reporting read model and database performance

- **Status:** Accepted
- **Date:** 2026-11-30
- **Task:** [008](../features/008-session-reporting.md)

## Context
Operators need totals of completed sessions, energy and revenue per station or per day. The result must be correct (money, currencies, unpaid sessions), cheap on large tables, and checked with real query plans rather than assumed.

## Decision
- **Read model with DBAL, not the ORM:** `SessionReportService` runs two aggregate queries built with the DBAL QueryBuilder (the grouped rows, and the totals without grouping or row cap) inside one read-only transaction (one consistent snapshot), and returns DTOs. No entities are hydrated, no N+1 (station name by JOIN, payment by LEFT JOIN).
- **Totals and the row cap:** rows are capped (500); the totals come from a separate un-capped aggregate query and `truncated` tells the caller that the list was cut.
- **Definitions:** "sessions, energy, billed" come from completed sessions that *ended* in the period (UTC days, both ends included, at most 366 days); "paid" sums succeeded payments only; one currency (the tariff currency), never mixed.
- **Access:** reports show revenue, so API and web need `ROLE_OPERATOR` (access_control, tested).
- **Index by measurement:** a plain `(status, ended_at)` index was ignored by the MySQL optimizer on 100,000 rows. A **covering** index `idx_charging_session_report (status, ended_at, currency, station_id, cost_cents, meter_start_wh, meter_stop_wh)` is chosen on its own: about 175 ms to about 36 ms (by station), 165-220 ms to about 25 ms (by day), 144 ms to 20 ms (totals) for a 7-day report. Details and the experiment: [mysql-performance.md](../learning/mysql-performance.md). Since [Task 017](../features/017-report-reads-energy-wh.md) the index also holds `energy_wh` (the report reads it; without it the index stopped being chosen, 5-8x slower).
- **Tools:** `app:report:explain` (read-only EXPLAIN / EXPLAIN ANALYZE, `--without-index`, `--force-index`) and `app:perf:seed` (deterministic synthetic data, set-based SQL, **refuses every environment except `test`**, `--purge` deletes only its own `PERF-` rows).

## Consequences
- The covering index must be revisited when the report reads other columns; it costs a little on every session update and some space.
- Reports read live data (no snapshot): a payment that succeeds later changes "paid" for old periods, which is the intent.
- A summary table or replica is the next step if volumes grow by orders of magnitude.

## Alternatives considered
- `FORCE INDEX` on the narrow index: 59 ms, but ties code to an index name and can be wrong when data changes.
- Aggregating in PHP over entities: slow and memory hungry.
- Materialized/summary table: fastest reads, but extra write paths and consistency work for a small data set.
