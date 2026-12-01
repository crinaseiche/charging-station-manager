# Task 014 – QA reports q1 to q3 (summary)

Tester: `qa-tester` subagent (fresh instances), Playwright Chromium, `http://nginx-qa`; data created through the UI. Scenarios: [014-scenarios.md](014-scenarios.md). Summaries of the reports, not verbatim. The "flagged for review" flag can only be set for sessions older than one hour, so the filter was tested in two steps (q2 now, q3 an hour later).

## q1 – data setup (not a test)
Isolation check OK; sessions started on stations 1-25 (session ids 2-26); `/sessions` showed "Showing 1-20 of 26", 20 rows. No errors. Cost: 39,288 tokens, 92 tool calls, about 63 s.

## q2 – acceptance (everything that does not need flagged sessions)
Result: PASS 10 (T00-T05, T06a, T07-T11), FAIL 0, BLOCKED 0; S1 0, S2 0, S3 0, S4 2. Cost: 79,885 tokens, 153 tool calls, about 149 s.

| ID | Covers | Result |
|---|---|---|
| T00 isolation | standing rule | PASS |
| T01 data: 13 more sessions, 3 stopped and restarted (42 sessions) | data | PASS |
| T02-T03 pages 1-3 | C1 | PASS ("Showing 1-20 / 21-40 / 41-42 of 42", newest first, session 1 is the oldest and on page 3) |
| T04 click through all pages | C1 | PASS (42 distinct ids, started times never increase across pages) |
| T05 `page` 0, -1, abc, 1.5, 999, 20 digits, ` 2 `, `page[]=2`, empty | C3 | PASS (1, 1, 1, 1, 3, 3, 2, 1, 1; never an error) |
| T06a review filter with nothing flagged | C2 | PASS (empty message, no table, no pager, "Show all sessions" works) |
| T07 `stale` true / 0 / abc / array / `%FF`, `limit=1000`, `status` | C3 | PASS (ignored or handled; 20 rows whatever `limit` says) |
| T08 operator and viewer | C4 | PASS |
| T09 columns, links, completed sessions show energy and cost | C4 | PASS |
| T10 back/forward, keyboard, 375 px | usability | PASS |
| T11 console and network | | PASS (0 errors, only 200 and 302) |

Observations (S4, no change): at 375 px the table needs horizontal scrolling and the pager wraps (follow-up already recorded for the stations list); no two sessions started in the same second in the QA data, so the same-second tie-break was not seen in the browser (the automated test creates 45 sessions with one start time and checks that every session appears once, in descending id order).

## q3 – acceptance of the review filter (an hour later)
The developer flagged the 23 running sessions older than one hour (`app:sessions:flag-stale --hours=1`; session 1 and 5-26). Result: PASS 8 (U00-U08), FAIL 0, BLOCKED 0; no findings of any severity.

| ID | Covers | Result |
|---|---|---|
| U01 full list, "Review" badge only on flagged rows | C4 | PASS (42 sessions, 3 pages) |
| U02-U03 `?stale=1`: "Showing 1-20 / 21-23 of 23", every row a Review badge, links keep `stale=1`, 23 distinct ids newest first | C2 | PASS |
| U04 Previous, "Show all sessions" | C2 | PASS |
| U05 `page=999` (last filtered page), `0`, `abc`; `stale` true/yes/on (flagged), 0/false/abc/array/`%FF` (full list) | C3 | PASS (no error page) |
| U06 stopping a flagged session clears its flag: filtered total 23 to 22, full list still 42 | C2 | PASS |
| U07 viewer sees the same numbers, links work | C4 | PASS |
| U08 console and network | | PASS (0 errors; only 200 and expected 302) |

Cost (harness figures): q3 53,394 tokens, 69 tool calls, about 88 s; with q1 and q2 (above) 172,567 tokens and 314 tool calls for the data setup and both acceptance runs.
