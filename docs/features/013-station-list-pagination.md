# Task 013 – Pagination and filters for the web stations list

- **Status:** Planned (plan approved 2026-12-01; implementation starts after Task 012 is reviewed and merged)
- **Branch / commit:** `feature/task-013-station-list-pagination` (from `main` after Task 012)
- **Decisions:** none new (no ADR); reuses the pagination convention of [ADR-0008](../decisions/0008-rest-api-conventions.md)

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
*Fill in after implementation.*

## Verification
*Actual results only. Nothing is implemented yet.*

## Known limitations / follow-ups
Offset pagination gets slower for deep pages (keyset pagination is the alternative). The sessions list has no pager yet (Task 014).
