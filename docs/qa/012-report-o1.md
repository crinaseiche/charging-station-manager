# Task 012 – QA report o1 (summary)

Tester: `qa-tester` subagent, fresh instance, headless Chromium, `http://nginx-qa` (database reset, migrations applied, three synthetic users). Scenarios: [012-scenarios.md](012-scenarios.md). Summary of the report, not verbatim.

Result: PASS 13, FAIL 0, BLOCKED 0, NOT TESTED 0; S1 0, S2 0, S3 0, S4 3. Verdict recommendation: ready for review (a human decides).

| ID | Covers | Status |
|---|---|---|
| O00 isolation | standing rule | PASS |
| O01-O02 stations created, availability and status shown apart | C1, C4 | PASS |
| O03 session on a station: "Charging since ... UTC", session link | C1, C2 | PASS |
| O04 dropdown filter (each value, all, selection kept) | C3 | PASS |
| O05-O06 maintenance while charging, stop, back to active | C1, C4, C5 | PASS |
| O07 admin: "Has sessions" instead of Delete (list, detail), Delete for a clean station | C6 | PASS |
| O08-O09 operator: no Delete, stops a session, also put a charging station into maintenance | C5, C6 | PASS |
| O10 viewer: sees column and link, no Stop/Start/Edit/Delete, delete URL 403 | C6, C7 | PASS |
| O11 `bogus`, empty, `occupancy[]=`, `CHARGING`, script text | robustness | PASS (200, full list, nothing echoed) |
| O12 Swagger UI: `occupancy` parameter and `activeSession` | C8 | PASS |
| O13 console and network | | PASS (only expected 403s and a CDN logo blocked by the isolation) |

Observations (S4, no change): operators cannot edit a station in maintenance (intended: [StationVoter](../../src/Security/Voter/StationVoter.php)); the 403 page is the dev exception page; the list table is wider than a 375 px window (follow-up).
Cost: 92,841 tokens, 121 tool calls, about 134 s.
