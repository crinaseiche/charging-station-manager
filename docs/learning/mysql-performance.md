# MySQL performance: indexes, EXPLAIN, aggregates and N+1

Decision record: [ADR-0013](../decisions/0013-reporting-and-database-performance.md). All numbers below were **measured in this project** (2026-11-30, MySQL 8.4, Docker, test database, 100,000 synthetic sessions, 95,000 payments, 200 stations). Timings are from one machine: use them to compare, not as absolute truth.

## 1. What the reporting feature is
`GET /api/v1/reports/sessions?from=2026-11-01&to=2026-11-07&groupBy=station|day` (operators/admins) and the page `/reports`: completed sessions that ended in a period, energy (Wh), billed cents (sum of session costs) and paid cents (succeeded payments), one row per station or per day, plus totals. Code: `src/Report/SessionReportService.php` (read model), `src/Controller/Api/V1/ReportController.php`, `src/Controller/ReportController.php`, `templates/report/index.html.twig`.

## 2. The query (JOIN, GROUP BY, aggregates, DBAL QueryBuilder)
```sql
SELECT COUNT(s.id) AS sessions,
       COALESCE(SUM(s.meter_stop_wh - s.meter_start_wh), 0) AS energy_wh,
       COALESCE(SUM(s.cost_cents), 0) AS billed_cents,
       COALESCE(SUM(CASE WHEN p.status = 'succeeded' THEN p.amount_cents ELSE 0 END), 0) AS paid_cents,
       st.id AS group_key, st.name AS group_label
FROM charging_session s
LEFT JOIN payment p ON p.session_id = s.id            -- LEFT: sessions without a payment still count
INNER JOIN charging_station st ON st.id = s.station_id -- the name comes from the same query: no N+1
WHERE s.status = 'completed' AND s.ended_at >= :from AND s.ended_at < :toExclusive AND s.currency = :currency
GROUP BY st.id, st.name
ORDER BY paid_cents DESC, st.id ASC
LIMIT 500
```
- Built with the **DBAL QueryBuilder** (`$connection->createQueryBuilder()`), not the ORM: a report is numbers, not entities. Hydrating 95,000 entities to add them up in PHP would be slow and memory hungry; the database aggregates and returns ~200 rows.
- **GROUP BY** collapses rows to one per group; aggregates (`COUNT`, `SUM`) are computed per group. `CASE WHEN` inside `SUM` is conditional aggregation (paid vs billed in one pass).
- **LEFT vs INNER JOIN**: INNER would drop sessions without a payment (and under-count billed); LEFT keeps them with NULL payment columns, which the `CASE WHEN p.status = 'succeeded'` turns into 0. `COALESCE(SUM(...), 0)` only guards the case where every summed value is NULL (SUM of nothing is NULL, not 0).
- The period end is **exclusive next day** (`< to + 1 day`): a range, not `DATE(ended_at) = ...`, so an index on `ended_at` can be used (wrapping a column in a function blocks the index; the *day* grouping still uses `DATE(ended_at)` in `SELECT/GROUP BY`, which is fine there).
- Money rule: one currency only (the tariff currency); amounts in different currencies are never added. Test: `testActiveSessionsAndOtherCurrenciesAreNotCounted`.
- Totals: the rows are capped at 500, so the **totals come from a second aggregate query without the cap** (summing the returned rows would silently under-report with more than 500 stations); `truncated` tells the client the list was cut.
- N+1 check: `tests/Report/SessionReportTest.php::testTheReportNeedsTwoQueriesNoMatterHowMuchDataThereIs` counts `Com_select` before and after: exactly 2 SELECTs (rows + totals) for 12 stations. (For ORM lists the same idea is in `SessionApiTest::testTheListUsesTheSameNumberOfQueriesForOneAndForManySessions` with a fetch join.)

## 3. How to run EXPLAIN yourself
Everything is read-only except the seed command, which **only works with `--env=test`** (it refuses other environments, so the development database is never touched):
```bash
# 1. fill the TEST database with deterministic synthetic data (about 10 seconds; --purge removes it again)
docker compose --env-file .env.docker exec php php bin/console app:perf:seed --env=test --stations=200 --sessions=100000
# 2. the plan MySQL chooses
docker compose --env-file .env.docker exec php php bin/console app:report:explain --env=test --from=2026-11-01 --to=2026-11-07
# 3. run the query and show real times (EXPLAIN ANALYZE)
docker compose --env-file .env.docker exec php php bin/console app:report:explain --env=test --from=2026-11-01 --to=2026-11-07 --analyze
# 4. compare without the reporting index / forcing it
docker compose --env-file .env.docker exec php php bin/console app:report:explain --env=test --analyze --without-index
docker compose --env-file .env.docker exec php php bin/console app:report:explain --env=test --analyze --force-index
```
(`composer ci` recreates the test database, so run the seed again afterwards.)

How to read `EXPLAIN`: `type` (`const`/`eq_ref`/`ref`/`range` are good, `index` scans a whole index, `ALL` is a full table scan), `key` (index used), `rows` (estimated rows examined), `filtered`, `Extra` (`Using index` = covering, nothing read from the table; `Using temporary` / `Using filesort` = extra work for GROUP BY / ORDER BY). `EXPLAIN ANALYZE` (MySQL 8) executes the query and prints the real time and row counts per step.

## 4. The measurement that surprised us (the real story)
*(Numbers differ a little between runs and between sections, for example 174, 179 and 214 ms for "without a useful index": single runs on a laptop. The comparison, not the exact value, is the point.)*

**Step 1, a reasonable index.** We added `(status, ended_at)` for the date-range filter. On 100,000 rows, `EXPLAIN` showed MySQL **ignoring it** and using `idx_charging_session_status_stale_started_at` (the stale-session index, also starting with `status`):

| Plan (report by station, 7 days = 7,386 matching sessions) | rows read from `s` | time |
|---|---|---|
| MySQL's own choice: `ref` on `status='completed'`, then filter `ended_at` (measured when only the narrow index existed) | **95,000** | **174 ms** |
| `FORCE INDEX (status, ended_at)`: range scan | 7,386 | 59 ms |

Why: `status` has only 2 values, so `ref` access looked cheap to the cost model (it estimated 49,862 rows, cost 416) compared with the range scan (13,920 rows, cost 6,264, because every row needs a lookup in the table). The optimizer's estimate was wrong by 2× and it compared plans on a cost model that does not reflect real timing.

**Step 2, experiment.** On the test database only, we tried more indexes (EXPLAIN ANALYZE, same query):
| Extra index | Optimizer picked | time |
|---|---|---|
| none | stale-session index (full `status` scan) | 214 ms |
| `(status, currency, ended_at)` | stale-session index | 165 ms |
| `(status, ended_at, currency)` | stale-session index | 164 ms |
| `(status, ended_at, currency, station_id, cost_cents, meter_start_wh, meter_stop_wh)` (**covering**) | **the new index, on its own** | **38 ms** |

**Step 3, decision.** A **covering index** holds every column the query reads, so MySQL never touches the table (`Using index`) and its cost drops far below the competing plan, so it is chosen without a hint. Final index: `idx_charging_session_report (status, ended_at, currency, station_id, cost_cents, meter_start_wh, meter_stop_wh)`.

| Final result, 100,000 sessions, 7-day report (single runs; a range where measured twice) | by station | by day | totals query |
|---|---|---|---|
| Without the reporting index (stale-session index + filter) | 158-179 ms, 95,000 rows read | 165-221 ms, 95,000 rows read | 144 ms, 95,000 rows read |
| With the covering index (optimizer's own choice) | **35-38 ms**, 7,386 rows (`Covering index range scan`) | **23-27 ms**, 7,386 rows | **20 ms**, 7,386 rows |

The totals query (no grouping, no row cap, run in the same read-only transaction as the rows so both see one snapshot) scans the same 7,386 index entries with one lookup per row on `uniq_payment_session`; `app:report:explain` shows all three plans.

Final plan (by station): `s: range, key=idx_charging_session_report, rows=14672, Extra: Using where; Using index; Using temporary; Using filesort`, then `st: eq_ref PRIMARY` and `p: eq_ref uniq_payment_session` (one lookup per row, all by unique key). `Using temporary; Using filesort` remain for GROUP BY / ORDER BY, on only ~7,400 rows.

Trade-offs of the covering index: it is bigger and slows writes a little (one row update when a session stops), and it must be revisited when the report reads other columns. Alternatives: `FORCE INDEX` (works, but couples code to an index name and can be wrong when the data changes), a summary table updated per session or per day (fastest reads, more code and consistency work), or a read replica.

## 5. Plans of the other hot queries (same data, `EXPLAIN` / `EXPLAIN ANALYZE`)
| Query | Plan | Time |
|---|---|---|
| Stale-session candidates (detector): `status='active' AND stale_flagged_at IS NULL AND started_at < ? ORDER BY started_at LIMIT 500` | `range` on `idx_charging_session_status_stale_started_at`, `Using index condition`, station by `eq_ref PRIMARY` | 2.8 ms |
| "Does the station have an active session?" (start rule) | `ref` on `idx_charging_session_station_status`, `Using index` (covering) | 0.008 ms |
| Session list, newest first, page 1 (with station, fetch join) | `index` scan backward on `idx_charging_session_started_at` (`LIMIT 20` stops early), station `eq_ref PRIMARY` | 0.15 ms |
| Session list of one station | `ref` on `idx_charging_session_station_status` + `Using filesort` (about 500 rows per station) | 0.02 ms |
| Payment of a session | `const` on the unique key `uniq_payment_session` | negligible |
Possible improvement noted, not needed yet: `(station_id, started_at)` would remove the filesort of the per-station list.

## 6. Index design rules we applied
1. **Equality columns first, then the range column, then columns for covering.** `(status, ended_at, ...)`: `status = ?` is equality, `ended_at` is a range.
2. **Leftmost prefix**: an index `(a, b, c)` serves `a`, `a,b`, `a,b,c` but not `b` alone.
3. **Do not wrap indexed columns in functions** in `WHERE` (`DATE(ended_at) = ...` cannot use the index; use a range).
4. **Unique constraints are indexes**: `payment.session_id`, `invoice.payment_id`, `charging_station.serial_number`, `api_token.token_hash`.
5. **Foreign keys get an index** (Doctrine adds it); a composite index with the FK column first makes the single one redundant (small waste, noted).
6. **Every index costs writes and space**: add one per proven query, check with EXPLAIN, remove unused ones.
7. **Verify on realistic volume**: with 20 rows every plan looks fine; the problem above only appeared at 100,000.

## 7. N+1 and unnecessary queries (checked in this project)
- Session list: `ChargingSessionRepository::search()` uses `join('s.station', 'st')->addSelect('st')` (fetch join): 2 queries (rows + count) regardless of page content; test compares query counts for 1 vs 6 sessions.
- Stale detector candidates: station is fetch-joined (found by review: the command printed station names, one lazy load per station).
- Report: 1 aggregate query.
- Payment/invoice on the session page: 2 small `const` lookups.
- Writes: stopping a session = 1 transaction with `SELECT ... FOR UPDATE` (session), `UPDATE session`, `INSERT payment`, `INSERT messenger_messages`, `COMMIT`.
- `COUNT(*)` for pagination meta is a second query by design (the list needs the total).

## 8. Common mistakes
- Believing an index you created is used (check `key` in EXPLAIN).
- Testing performance with a nearly empty table.
- `SELECT *` and entity hydration for reports.
- Functions on indexed columns in `WHERE`; leading wildcard `LIKE '%x%'` (our `q` search cannot use an index; acceptable at this size).
- Adding indexes without measuring; ignoring write cost.
- OFFSET pagination on huge tables (page 10,000 reads and discards rows); use keyset pagination.

## 9. Interview questions
- **How do you find out why a query is slow?** `EXPLAIN` (then `EXPLAIN ANALYZE`), slow query log, check rows examined vs returned, indexes, N+1.
- **What does a covering index do?** It contains all columns the query needs, so the table is not read (`Using index`).
- **MySQL did not use my index. Why?** Cost-based optimizer chose another plan (stale statistics, low-cardinality first column, cheaper-looking alternative); fix by better index design, `ANALYZE TABLE`, histograms, or as a last resort a hint.
- **Index column order?** Equality, then range, then order/covering columns; leftmost-prefix rule.
- **GROUP BY in the database or in PHP?** In the database; return only results.
- **LEFT JOIN vs INNER JOIN?** LEFT keeps unmatched left rows.
- **What is N+1 and how do you detect/prevent it?** One query per row of a list; fetch joins, batch loading, tests counting queries, profiler.
- **How would you scale reports further?** Summary tables, read replica, caching, pre-aggregation in a scheduled job.
