# Task 016 – status filter on the sessions list: QA scenarios

Criteria, from [016-session-status-filter.md](../features/016-session-status-filter.md):
- C1 `/sessions` has a Status dropdown (All, Active, Completed) with Filter and Clear, like `/stations`; the Status badge column is unchanged.
- C2 `?status=active` / `?status=completed` list only that status, with a correct "Showing x-y of z"; the pager links keep the status (and the review filter if set).
- C3 An unknown status value is ignored (full list), never an error page. A status with no rows shows "No sessions match these filters." with a Clear link.
- C4 The page size is 5 on `/sessions` and `/stations`.

Data: the QA database (26 running sessions). The tester stops the sessions of three stations through the UI to get completed ones, so both statuses exist.

| ID | Scenario |
|---|---|
| U00 | Isolation check. |
| U01 | Sign in as admin; stop three running sessions (session page, Stop). |
| U02 | `/sessions`: dropdown, Filter and Clear exist; 5 rows per page; badges Active/Completed shown. |
| U03 | Select Active and Filter: only Active badges, total = running sessions, "Page 1 of n", Next keeps `status=active`; Clear returns to the full list. |
| U04 | Select Completed: exactly the three stopped sessions, one page, no pager links. |
| U05 | URL values: `?status=paused`, `?status=ACTIVE`, `?status[]=active`, `?status=%FF`, `?status=`: full list, no error. |
| U06 | Review link keeps status: with Completed selected, "Only sessions flagged for review" keeps `status=completed` in its URL and shows "No sessions match these filters." or the review empty message (nothing is flagged). |
| U07 | `/stations` shows 5 stations per page and its pager and filters still work. |
| U08 | Roles: operator and viewer see the same filter and numbers. |
| U09 | Console and network: failed requests on every page. |
