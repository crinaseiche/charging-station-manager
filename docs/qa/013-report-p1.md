# Task 013 – QA report p1 (summary)

Tester: `qa-tester` subagent, fresh instance, Playwright Chromium, `http://nginx-qa` (database reset, 8 migrations, three synthetic users, 41 `QA-` stations created through the UI). Scenarios: [013-scenarios.md](013-scenarios.md). Summary of the report, not verbatim.

Cost (harness figures): 146,801 tokens, 277 tool calls, about 258 s (41 stations created through the UI make most of it).

Result: PASS 15 (P00-P14), FAIL 0, BLOCKED 0, NOT TESTED 0; S1 0, S2 0, S3 0, S4 5. Verdict recommendation: ready for review (a human decides).

| ID | Covers | Result |
|---|---|---|
| P00 isolation | standing rule | PASS |
| P01 41 stations created | data | PASS |
| P02-P04 pages 1-3, Next/Previous, 41 distinct names | C1 | PASS ("Showing 1-20 / 21-40 / 41-41 of 41", correct rows) |
| P05 `page` 0, -1, abc, 1.5, empty, 999, 20 digits, ` 2 `, `page[]=2` | C4 | PASS (page 1, 1, 1, 1, 1, 3, 3, 2, 1; never an error) |
| P06 status, `q` (name, accent-insensitive, serial) | C2 | PASS |
| P07 filters kept in links while paging | C3 | PASS |
| P08 form submit starts at page 1, values kept | C3 | PASS |
| P09 occupancy with a running session, combinations | C2 | PASS (1 charging, 38 available over 2 pages, 2 unavailable) |
| P10 empty results, Clear link | C5 | PASS |
| P11 300-char `q`, markup, `%`, `_`, invalid UTF-8, arrays, `limit=1000`, blank `q` | C4 | PASS (no error, no script, 20 rows per page) |
| P12 admin / operator / viewer, Delete and "Has sessions" | C6 | PASS (viewer direct delete URL: 403) |
| P13 back/forward, keyboard, 375 px | usability | PASS |
| P14 console and network | | PASS (only the expected 403) |

Observations (S4, no change): the dev debug toolbar overlaps the pager (dev/QA copy only); `status=ACTIVE` and invalid UTF-8 are ignored without a hint (the specified behaviour); the submitted form URL contains empty `occupancy=` (cosmetic); operators have no Edit on a maintenance station (intended voter rule); the table is wider than a 375 px window (follow-up in the feature doc).
