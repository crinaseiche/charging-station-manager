# Task 013 – Pagination and filters for the web stations list

- **Status:** Done (PR #10 merged, `a871fa3` on `main`)
- **Branch / commit:** `feature/task-013-station-list-pagination` (from `main` after Task 012). Learning guide: [pagination-and-search](../learning/pagination-and-search.md)
- **Decisions:** none new (no ADR); reuses the pagination convention of [ADR-0008](../decisions/0008-rest-api-conventions.md)

> **Update (2026-12-01):** the web page size is 5 since [Task 016](016-session-status-filter.md), which also added the status filter to the sessions list. The text and measurements below describe the state with 20 per page.

## Requirements
Paginate `/stations` (20 per page) and add the `status` and `q` (search) filters beside `occupancy`. Every pager link and the filter form keep the active filters. The web UI is forgiving: an invalid value is ignored or clamped, never an error page. The API keeps its strict validation (422) and is not changed.
Out of scope: sorting controls, page-size selector, cursor pagination, JavaScript/Turbo frames, the sessions list ([Task 014](014-session-list-pagination.md)), any API or authorization change.

## Plan
- Reuse `StationListQuery`, `ChargingStationRepository::search()` / `countMatching()` and `PageMeta`. The controller builds the query from the query string by hand and stops using `findForList()` (added in Task 012, then removed). No filter logic is duplicated.
- Deterministic order: `name, id` (the id breaks ties), so a station never appears on two pages or is skipped.
- Forgiving input: read each parameter from `$request->query->all()` and accept only strings. An array (`?q[]=x`, `?page[]=1`), an unknown enum value or garbage is ignored; `page` is clamped to 1..last page; `q` is trimmed and cut to 150 characters. `InputBag::getString()` and `getInt()` throw a 400 for arrays and must not be used on these parameters (found in Task 012, fixed there).
- Template: filter form (occupancy, status, q; submitting returns to page 1), pager (Previous, "Page 2 of 7", Next, "Showing 21-40 of 130"), links built with `path('app_station_index', filters|merge({page: n}))`.
- Queries per page load: stations page, `COUNT`, active sessions of the page, history of the page (admins only), user load. Constant for any number of stations.
- No migration, no dependency, no new index. EXPLAIN (seeded test database) of the page and count queries, with and without `q`, is recorded here. Expected: a filesort for `ORDER BY name, id` (no index on `name`); `LIKE '%q%'` cannot use an index.

## Tests (planned)
Page contents and the "Showing x-y of z" text; Previous/Next presence; clamping of `page=0`, `abc`, `999`, arrays; each filter and combinations; **pager links keep all filters**; the filter form resets to page 1; empty result without pager; count equals the filtered total; same query count on page 1 and a later page and for 20 vs 60 stations; history query only for admins; Delete and "Has sessions" correct on page 2; anonymous redirect; existing tests unchanged; `composer ci`.

## Review walkthrough (requested)
Offset vs cursor (keyset) pagination, deterministic ordering, the `COUNT` query, filesort, and why a leading wildcard prevents index use.

## Implementation summary
- New `App\Web\StationListInput`: reads the query string forgivingly (never throws) and builds the same `StationListQuery` the API uses; `meta($total)` clamps the page and returns the API's `PageMeta` (an empty result is page 1 of 0 pages, like the API). `StationController::index` is thin: parse, count, fetch, render.
- `ChargingStationRepository::findForList()` (Task 012) is removed; `search()` and `countMatching()` serve both front ends. The page query is skipped when the count is 0.
- Template: filter form (search, status, occupancy; no `page` field, so a new filter starts at page 1), "Showing x-y of z", Previous / "Page n of m" / Next with the active filters in every link, empty-state message with a Clear link. Small CSS for the pager.
- Input rules: `page` accepts ASCII digits only (more than nine digits = "very far"), clamped to 1..last page; `q` is cleaned (control characters become spaces, Unicode whitespace trimmed, invalid UTF-8 ignored, cut to 150 characters); unknown `status` / `occupancy` values, arrays and `limit` / `sort` are ignored. The page size is fixed at 20.
- The existing empty message for an occupancy filter changed to "No stations match these filters." (one message for all filters); the one assertion in `StationOccupancyWebTest` was updated.
- Also in this branch (found while preparing QA): the QA containers' `var/` tmpfs got `mode=1777` in `compose.yaml`, see Known limitations.

## Decisions and trade-offs
- **Offset pagination**, 20 per page: page numbers and totals, same convention as the API. Cost grows with depth; rows can shift between page loads. Keyset is the alternative for large data.
- **Order `name, id`**: makes the order total for one data set (no duplicates or gaps when nothing changes). It is **not** protection against inserts or deletes between page requests: a row inserted before your position shows up twice, a deleted one makes you skip a row.
- **Forgiving web input, strict API**: same repository and DTO, two input policies. No new dependency, no migration.
- **No new index** (see the EXPLAIN results). 

## Verification
Agent-verified locally in Docker (2026-12-01):
- `composer ci`: PHPStan level 8, code style, lints, migrations and schema, **474 tests / 1789 assertions** (350 before). New: `StationListInputTest` (about 90 cases: huge and overflowing numbers, whitespace, Unicode spaces, invalid UTF-8, arrays, control characters, 150 limit, metadata for empty and far pages) and `StationListPaginationWebTest` (paging, ties, clamping, every filter and combination, pager links keep filters, form starts at page 1, wildcards typed literally, empty results, roles, Delete on page 2, query counts).
- Independent browser QA (`qa-tester`, fresh instance, run p1, QA copy rebuilt from this branch, 41 `QA-` stations created through the UI; summary in [qa/013-report-p1.md](../qa/013-report-p1.md)): **15 of 15 scenarios PASS, 0 FAIL, S1-S3 none**. Covered C1-C6: paging and order, every odd page value (0, negative, text, decimal, 20 digits, padded, array), each filter and combination, links and form keeping filters and starting at page 1, empty results, hostile search text, roles, keyboard, back/forward, 375 px. Five S4 observations, no change needed (listed in the report). Cost: 146,801 tokens, 277 tool calls, about 258 s.
- **Constant number of queries**, not constant time: the statement count is the same for 5 and 60 stations, for page 1 and 3, and with filters; the admin-only history query adds exactly one.
- EXPLAIN ANALYZE on the **test** database seeded with `app:perf:seed` (5,008 stations, 100,008 sessions, 5,004 active; removed afterwards). Single runs:

| Query | Plan | Time |
|---|---|---|
| page 1, no filter | table scan (5,008 rows) + `Sort name, id, limit 20` | 2.3 ms |
| page 250 (offset 4,980) | scan + sort keeping 5,000 rows | 6.5 ms |
| `COUNT`, no filter | `Count rows` (smallest index) | 0.7 ms |
| `status=active` page / count | scan + filter + sort | 3.4 / 1.7 ms |
| `q` page / count | scan + `LIKE '%..%'` on 3 columns (no index possible) | 6.7 / 3.2 ms |
| `occupancy=charging` page / count | stations sorted, probe of materialized active sessions (`idx_charging_session_report`) | 12.5 / 3.3 ms |
| `occupancy=available` page / count | anti-join via `idx_charging_session_station_status` | 5.0 / 9.8 ms |

- **Index decision.** Experiment (index on `name` created in the test database, dropped again; a first attempt crashed and left it behind, which was found and removed): page 1 fell to 0.05 ms, `status=active` page 1 to 0.05 ms, `occupancy=available` page to 0.19 ms, `occupancy=charging` page to 2.5 ms. The deep page stayed at 4.6 ms (the optimizer still chose scan + sort), `COUNT` and the `q` search did not improve. Decision: **no index now**. At this size every query is under 13 ms, the limiting queries (deep offset, COUNT, `LIKE '%..%'`) are not helped, and an index costs a migration and writes. Revisit when the table has tens of thousands of rows or page 1 passes about 50 ms; the index would be `(name)` (the primary key is appended implicitly).

## Known limitations / follow-ups
- Offset pagination: deep pages get slower and concurrent changes can shift rows between pages; `COUNT` is linear in the matching rows. Keyset pagination is the alternative.
- The page and the total come from two queries: if the last row of the last page is deleted between them, that request shows an empty list with a non-zero total (the next request is correct). Accepted, same family as the other offset-pagination limits.
- A page beyond the last one is clamped silently (the URL keeps the requested number); the pager links are correct.
- `q` is a full scan with a leading wildcard; fine for thousands of stations, `FULLTEXT` or a search engine beyond that.
- The web list sorts by name only (no sort controls, by design). The sessions list still has no pager ([Task 014](014-session-list-pagination.md)).
- **QA tmpfs mode (found in this task):** after `docker compose restart`, `worker-qa` crash-looped with "Unable to create the cache directory". Cause: a restarted container remounts the `var/` tmpfs without the open mode, and the worker runs as the host user, not root. A fresh container worked, a restarted one did not (reproduced), and `tmpfs: /var/www/html/var:size=256m,mode=1777` fixed it for `php-qa` and `worker-qa` (restart survived). The same would have hit `php-qa` on its first restart.
