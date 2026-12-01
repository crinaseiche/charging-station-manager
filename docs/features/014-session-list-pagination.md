# Task 014 – Pagination for the web sessions list

- **Status:** Done (PR #11 merged, `4c1f5ae` on `main`)
- **Branch / commit:** `feature/task-014-session-list-pagination` (after Task 013). Learning guide: [pagination-and-search](../learning/pagination-and-search.md)
- **Decisions:** no ADR (reversible, local to one repository method); the "ids first" query is explained below.

> **Update (2026-12-01):** the web page size is 5 since [Task 016](016-session-status-filter.md), which also added the status filter to the sessions list. The text and measurements below describe the state with 20 per page.

## Requirements
`/sessions` shows only the 50 newest sessions with no pager and no message, so older sessions cannot be reached in the web UI. Add pagination (20 per page, deterministic order newest first with the id as tie-break) and keep the existing "only sessions flagged for review" filter in every link. The API list is already paginated and does not change. The web UI is forgiving with invalid input (arrays included); the API keeps its validation.
Out of scope: new filters (station, status) unless agreed when the task starts; changes to sessions, payments or authorization.

## Implementation summary
- `App\Web\SessionListInput` (new): forgiving reader of `page` and `stale` (the old `$request->query->getBoolean()` answered 400 for `?stale[]=1`). `stale` is on for `1`, `true`, `on`, `yes`; everything else is off. Page size fixed at 20.
- `App\Web\ForgivingQuery` (new): the parsing shared with the stations list (`page`, text, flag, search text, the pagination envelope). `StationListInput` now delegates to it; its tests were not changed.
- `templates/_pager.html.twig` (new): the pager of both lists (Task 013's inline markup moved here), keeps the active filters in every link.
- `SessionController::index` is thin like the stations one: parse, count, fetch (skipped when the total is 0), render. Same `SessionListQuery`, `search()` and `countMatching()` as the REST API; the API response is unchanged.
- `ChargingSessionRepository::search()` now runs in two steps (see the EXPLAIN results): ids of the page first, then those rows with their station by primary key, in the order of the ids. One more constant query; same results and order for the web list and the API list.
- No migration, no index, no dependency. Authorization unchanged.

## Decisions and trade-offs
- **Ids first** (a "deferred join"): with one joined query MySQL abandoned the `started_at` index from about page 25 and sorted every row; the ids-only query is answered from the covering index at any depth. The price is a second, tiny query and a reorder in PHP (a row deleted between the two steps is just missing from that page). No index is needed.
- Offset pagination, as in Task 013 (same trade-offs; the order `started_at DESC, id DESC` is total for one data set, not a guarantee against inserts between page loads: new sessions push rows to the next page, so a refresh may show a row twice).
- Filters kept as they are: only "flagged for review" (new filters were out of scope).

## Verification
Agent-verified locally in Docker (2026-12-01):
- `composer ci`: PHPStan level 8, style, lints, migrations, **549 tests / 1994 assertions** (474 before). New: `SessionListInputTest`, `SessionListPaginationWebTest` (paging newest first, the 50-row limit gone, ties on equal start times, Previous/Next, the filter in every link, about 30 odd page and filter values, empty results, roles, constant number of queries for 2 vs 55 sessions, page 1 vs 3, filtered vs not).
- EXPLAIN ANALYZE on the **test** database seeded with `app:perf:seed` (2,000 stations, 100,000 sessions, 200 flagged for the filter test; removed afterwards). Plan and time of the **page query**, before the change (one joined query) and of the ids-only query:

| Page (offset) | joined query (before) | ids only |
|---|---|---|
| 1 (0) | 0.2 ms, reverse scan of `idx_charging_session_started_at` | 0.014 ms, covering index |
| 10 (180) | 0.8 ms, same index | 0.05 ms |
| 25 (480) | **63 ms, plan flips: table scan + sort of 100,000 rows** | 0.12 ms, covering index |
| 100 (1,980) | 69 ms | 0.46 ms |
| 500 (9,980) | 86 ms | 2.0 ms |
| 5000 (99,980) | 239 ms | 20.5 ms |
| `stale=1` page 1 | 16.7 ms, reads 10,757 index rows to find 20 flagged | 0.16 ms |
| `stale=1` page 10 | 159 ms, reads 99,862 index rows | 0.17 ms |
| `COUNT` | 8.8 ms (counts the smallest index) | `COUNT stale=1`: 0.09 ms (skip scan on the stale index) |

- End to end (`ChargingSessionRepository::search()`, Doctrine included, best of 5, after the change): page 1 1.7 ms, page 25 2.0 ms, page 100 2.1 ms, page 500 3.1 ms, page 5000 16.4 ms; `stale=1` page 1 1.1 ms, page 10 1.3 ms.
- Index experiment: an index on `(stale_flagged_at, started_at)` also fixes the filtered query (joined version 0.5 ms), but does nothing for the unfiltered deep pages; with ids-first it is not needed. Not added (it was created in the test database and dropped again).
- Independent browser QA (`qa-tester`, fresh instances; QA copy rebuilt from this branch; 42 sessions created through the UI; summary in [qa/014-report.md](../qa/014-report.md)): **q2 10 of 10 and q3 8 of 8 scenarios PASS, 0 FAIL, no S1-S3 findings.** Covered C1-C4: pages and totals, newest first, every odd page and filter value, the 50-row limit gone (older sessions reachable), the empty state of the filter, the filtered list (23 flagged sessions over two pages, links keeping `stale=1`), a stopped session leaving the filtered list, operator and viewer, keyboard, 375 px. Two S4 notes: narrow-window layout (existing follow-up), and no two sessions started in the same second in the QA data (the tie-break is covered by the automated test). Flagging needs sessions older than one hour, so the filter was tested in two runs an hour apart. Cost: setup q1 39,288 tokens, q2 79,885, q3 53,394 (172,567 tokens, 314 tool calls in all).
- Only the numbers above are measured; the query counts and plans can differ on other data.

## Known limitations / follow-ups
- Offset pagination: the very last pages still read all index entries before them (16 ms at 100,000 sessions) and `COUNT` is linear; keyset pagination on `(started_at, id)` would remove both.
- The page and the total come from separate queries (a deletion between them can show an empty page once).
- The list has no station or status filter (out of scope); the API list has them.
- The table is wider than a 375 px window (same follow-up as the stations list).
