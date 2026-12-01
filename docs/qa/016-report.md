# Task 016 – QA report (run r1)

Independent `qa-tester` run against the QA stack, 2026-12-01. Scenarios: [016-scenarios.md](016-scenarios.md).

**Result: 8 PASS, 1 FAIL that is a data assumption, not a defect. S1/S2: 0, S3: 1 (data), S4: 3.**

| ID | Result | Evidence |
|---|---|---|
| U00 | PASS | `http://nginx`, the host and an external site are all blocked. |
| U01 | PASS | Sessions 40-42 stopped and shown as Completed. |
| U02 | PASS | Status dropdown (All, Active, Completed) and Filter; 5 rows per page, "Showing 1-5 of 42". |
| U03 | PASS | `?status=active`: "Showing 1-5 of 35"; Next and Previous keep `status=active`; Clear returns to All. |
| U04 | FAIL (data) | `?status=completed` showed 7 sessions on 2 pages, not 3: the QA database already held 4 completed sessions (my brief assumed none). The filter and pager are correct for those numbers (35 active + 7 completed = 42). |
| U05 | PASS | `paused`, `ACTIVE`, `status[]=active`, `%FF`, empty: full list, no error. |
| U06 | PASS | With Completed selected the review link is `?status=completed&stale=1`, shows "No sessions match these filters."; "Show all sessions" keeps `status=completed`. |
| U07 | PASS | `/stations`: 5 per page, filters kept in pager links, form submit resets to page 1. |
| U08 | PASS | Operator and viewer: same dropdown and numbers. |
| U09 | PASS | No console errors; no 4xx/5xx (only the expected login redirects). |

S4 notes: Clear appears only when a filter is active (same as stations); debug toolbar visible on the QA instance. No code change was needed.
