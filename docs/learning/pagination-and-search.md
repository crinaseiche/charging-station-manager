# Pagination, sorting and search (Tasks 013, 014 and 016)

The web stations list (`/stations`) is paged (5 per page since Task 016; 20 when the numbers below were measured) and filtered (`status`, `occupancy`, `q`). The REST API list (`GET /api/v1/stations`) uses the same query objects and repository methods. Numbers below are single `EXPLAIN ANALYZE` runs on the **test** database seeded with 5,008 stations and 100,008 sessions (MySQL 8.4); they show the shape of the cost, they are not benchmarks.

## Where to look
| What | File |
|---|---|
| Forgiving reading of the web query string, page clamping, pagination envelope | `src/Web/ForgivingQuery.php`, `src/Web/StationListInput.php`, `src/Web/SessionListInput.php` |
| The same filter/sort/page object the API validates | `src/Api/StationListQuery.php` |
| `search()` (page), `countMatching()` (total), `filtered()` (all filters, once) | `src/Repository/ChargingStationRepository.php` |
| Thin controllers: web and API | `src/Controller/StationController.php`, `src/Controller/Api/V1/StationController.php` |
| Envelope `{page, limit, total, pages}` | `src/Api/PageMeta.php` |
| Pager, filter form | `templates/_pager.html.twig`, `templates/station/index.html.twig` |

## 1. Offset vs cursor (keyset) pagination
- **Offset:** `ORDER BY name, id LIMIT 20 OFFSET 40`. Simple, you can jump to page 7 and show "page 3 of 9". Cost: MySQL must produce and discard the first 40 rows, so deep pages are slower (measured: page 1 about 2 ms, offset 4,980 about 6.5 ms, because the sort then keeps 5,000 rows instead of 20).
- **Cursor/keyset:** `WHERE (name, id) > (:lastName, :lastId) ORDER BY name, id LIMIT 20`. Cost does not grow with depth when an index matches the order; no total, no "jump to page 7", only Next/Previous; the client carries the last row's key.
- **Why offset here:** small data (hundreds to a few thousand stations), a human UI that wants page numbers and a total, and the same convention as the REST API (ADR-0008). Switch when lists get large or when "infinite scroll" feeds a client.
- Laravel: `paginate()` = offset + COUNT; `simplePaginate()` = offset without COUNT (fetches one extra row to know if there is a next page); `cursorPaginate()` = keyset.

## 2. Deterministic sorting (and what it does NOT guarantee)
- `ORDER BY name` alone is not deterministic: rows with equal names may come in any order, differently on each query, so a station can appear on two pages or on none. We add the primary key as the last sort key (`ORDER BY name, id`). For one unchanged data set, every station then appears on exactly one page (test: 45 stations with the same name).
- It is **not** a guarantee across requests when data changes. Each page is a separate query: a station inserted before your position pushes a row onto the next page (you see it twice); a deletion pulls one back (you skip one). Only keyset pagination or a snapshot (same transaction / fixed upper bound) reduces that. Offset pagination accepts it; say so in an interview.

## 3. The COUNT query
- "Showing 21-40 of 130" needs `SELECT COUNT(*)` with the **same filters**. InnoDB has no stored row count (MVCC: each transaction may see a different number), so it counts by scanning the smallest index: cost grows linearly with the rows that match (measured: 0.7 ms for 5,008 rows; with the occupancy filter 3 to 10 ms because of the sessions subquery).
- That is separate from query count: our test proves the *number* of statements is constant for 1, 20 or 60 stations (no N+1). It says nothing about the *time* of each statement, which still grows with the table.
- Mitigations when it hurts: no total (`simplePaginate`), a cached or approximate total, a covering index for the filter, or keyset pagination.
- We skip the page query when the count is 0.

## 4. MySQL filesort
- `ORDER BY name, id` has no index on `name`, so EXPLAIN shows `Sort: name, id, limit input to 20 row(s) per chunk` over a full table scan. "filesort" is the name of MySQL's sort step; it is in memory when it fits (`sort_buffer_size`), on disk otherwise. With `LIMIT` MySQL keeps only the top N rows while scanning (a priority queue), which is why page 1 is cheap in memory but still reads every row.
- Experiment on the test database: `CREATE INDEX (name)`. Page 1 fell from about 2.3 ms to 0.05 ms (index read in order, stops after 20 rows, no sort); `status=active` page 1 the same. But the deep page (offset 4,980) still chose a scan plus sort (4.6 ms), `COUNT` did not change, and the search did not change. Decision in [Task 013](../features/013-station-list-pagination.md): no index yet (a migration and a write cost for a few milliseconds at this size); revisit when the table passes tens of thousands of rows.
- Always measure on realistic data and read the plan (`EXPLAIN ANALYZE`); the optimizer chooses by cost, so an index is sometimes ignored (see the report index story in `mysql-performance.md`).

## 5. Why `LIKE '%text%'` is hard to index
- A B-tree index is sorted by the beginning of the value. `LIKE 'abc%'` is a range (`abc` to `abd`): the index can seek to it. `LIKE '%abc%'` could match anywhere, so there is no starting point: MySQL must read every row (measured: full table scan, about 3 ms for the count and 7 ms for the page at 5,000 rows, with or without an index on `name`).
- We search three columns joined by `OR` (name, address, serial number), which also prevents a single index from being used.
- Options when needed: `FULLTEXT` index (word search, different syntax), a search engine, trigram tables, or restricting to prefix search. Also: `%` and `_` typed by the user are wildcards in `LIKE`; we escape them (`addcslashes`) so they match literally (test).

## 6. One repository and one DTO for two front ends
- `StationListQuery` is both the validated query string of the API (attributes `#[Assert\Range]`, `#[Assert\Choice]`, enums; invalid input gives 422) and the argument of the repository. `ChargingStationRepository::search()` and `countMatching()` apply status, `q`, occupancy, sort and page once, in `filtered()`.
- The web controller does not validate; it **reads forgivingly** (`StationListInput`): bad values are ignored or clamped, then it builds the same `StationListQuery`. Same business rules, two input policies: strict for machines, forgiving for people.
- Result: a filter fixed in the repository is fixed for both; the web UI cannot drift from the API. The price: the web list sorts only by name (the DTO could sort by more, the UI does not offer it).
- Laravel: a FormRequest + query scope reused by a web controller and an API resource controller.

## 7. Ids first (deferred join): a plan that flips with the offset (Task 014)
- The sessions list needs the station of every row, so the page query was `SELECT session, station FROM session JOIN station ORDER BY started_at DESC, id DESC LIMIT 20 OFFSET n`. On 100,000 sessions MySQL answered it from the `started_at` index (reverse scan, stop after n + 20 rows, 0.2 to 0.8 ms) up to page 10, then **switched to a table scan and a sort of all rows** from about page 25 (60 to 240 ms). The cost model thinks the join makes the index walk expensive; it is wrong for a small LIMIT.
- Fix without a new index: **ask for the ids first** (`SELECT id ... ORDER BY started_at DESC, id DESC LIMIT 20 OFFSET n`: a covering index scan, 0.1 ms at page 25, 20 ms at the very last page), then load those 20 rows and their stations by primary key (`WHERE id IN (...)`) and hand them out in the order of the ids. This is called a deferred join (join late, on 20 rows). Cost: one more small query and a reorder in PHP.
- The same trick fixed the filter "flagged for review": the filter column was not in the index used for the sort, so MySQL read up to 99,862 index entries to find 20 flagged rows (159 ms); ids-only used the stale index (0.17 ms).
- Lessons for the interview: (1) a query plan is not stable across parameter values: measure page 1 *and* deep pages; (2) the optimizer's row estimates for a small `LIMIT` can be off by orders of magnitude; (3) prefer shaping the query (covering index, ids first) over hints or new indexes when it solves it; (4) an index (here `(stale_flagged_at, started_at)`) helped the filtered query but not the deep unfiltered pages, so measure each candidate.

## Interview questions
- *Offset or cursor?* Offset: page numbers and totals, cost grows with depth, rows can shift between pages. Cursor: stable cost with a matching index, no totals or random access.
- *Why add `id` to `ORDER BY`?* Ties. Without it MySQL may return equal-name rows in different orders per query. It makes the order total, not the pages immune to concurrent changes.
- *Why is the count slow on a big table?* InnoDB counts rows by scanning an index; cost is linear.
- *What does "constant number of queries" prove?* No N+1. Not that the time is constant.
- *Why a page number such as 99999999999999999999 does not overflow?* Only ASCII digits are accepted; more than nine digits means "very far"; the value is clamped to the last page before it can become an `OFFSET`.
- *The first page is fast and page 30 is 60x slower: why?* The optimizer chose a different plan for a larger offset (scan and sort instead of walking the index). Ids first (deferred join) keeps the cheap plan.
- *Strict or forgiving input?* API 422 (machines need errors); web UI ignores or clamps (people mistype URLs).
