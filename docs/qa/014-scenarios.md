# Task 014 – sessions list pagination: QA scenarios

Criteria, from [014-session-list-pagination.md](../features/014-session-list-pagination.md):
- C1 `/sessions` shows 20 sessions per page, newest first, with "Showing x-y of z", "Page n of m", Previous and Next. Older sessions are reachable (before, the list stopped at 50 rows).
- C2 The "flagged for review" filter (`?stale=1`) is kept in every pager link and counts only flagged sessions.
- C3 The web page is forgiving: a bad or extreme `page` / `stale` value is ignored or clamped, never an error page; the page size is fixed whatever `limit` says.
- C4 Every role sees the same list; nothing else on the page changed (columns, badges, links to sessions and stations).

Data. The QA database holds 41 stations (ids 1-41: 1-36 `QA-P-01`..`QA-P-36` active, 37 `QA-Maint`, 38 `QA-Out`, 39 `QA-Charge`, 40 `QA-Café & Bar`, 41 `QA-Zed`) and 26 running sessions (stations 1-25 and 39). In run q2 the tester starts sessions on stations 26-36, 40 and 41 (13 new), stops the sessions of stations 1, 2 and 3 and starts new ones on them (3 new). Expected: 42 sessions in total (3 pages: 20, 20, 2).
The "flagged for review" flag can only be set for sessions older than one hour (`app:sessions:flag-stale`, minimum `--hours=1`), so the filter is tested in two steps: in q2 nothing is flagged yet (empty state); in run q3, about an hour later, the developer flags the then 23 running sessions older than an hour (stations 4-25 and 39) and the tester checks the filtered list (2 pages: 20 and 3).

| ID | Scenario |
|---|---|
| T00 | Isolation check (standing rule). |
| T01 | Sign in as admin and create the data described above. |
| T02 | Page 1 (C1): 20 rows, "Showing 1-20 of 42", "Page 1 of 3", Next is a link, Previous is not. Started times do not increase going down the list (newest first). |
| T03 | Pages 2 and 3 (C1): "Showing 21-40 of 42" and "Showing 41-42 of 42"; page 3 has the two oldest sessions (the one on `QA-Charge`, session 1, is the oldest). |
| T04 | Click Next through all pages and Previous back; note the session id of every row (from the View links): 42 distinct ids, none twice; started times never increase across the whole list; rows with the same started second are in descending id order. |
| T05 | URL values (C3): `?page=0`, `-1`, `abc`, `1.5`, `999`, `99999999999999999999`, `%202%20`, `page[]=2`, `page=`: valid page, no error; say which page you got. |
| T06a (q2) | Review filter, nothing flagged yet: the "Only sessions flagged for review" link opens `?stale=1` with "No sessions are flagged for review.", no table, no pager, and "Show all sessions" returns to the full list; `?stale=1&page=5` is the same. |
| T06b (q3) | Review filter with flagged sessions (C2): use the "Only sessions flagged for review" link: "Showing 1-20 of 23", "Page 1 of 2"; every row has a "Review" badge; Next keeps `stale=1` in the URL; page 2 has 3 rows ("Showing 21-23 of 23"); "Show all sessions" returns to the full list. |
| T07 | Filter values (C3): `?stale=true` (same as 1), `?stale=0`, `?stale=abc`, `?stale[]=1`, `?stale=%FF`, `?limit=1000` (still 20 rows), `?status=active`. Describe what you see; no error page. |
| T08 | Roles (C4): as operator and as viewer open pages 1 and 2 and the filtered list: same numbers, links to sessions and stations work, no extra controls. |
| T09 | Content unchanged (C4): on page 1 the columns are Started (UTC), Station, Status, Energy, Cost, Actions; a station name links to the station; View opens the session. |
| T10 | Browser behaviour: back/forward across pages; Tab to Next and Enter; at 375 px say whether the pager is usable (restore 1280x800 after). |
| T11 | Console and network on every page: failed or 4xx/5xx requests. |
