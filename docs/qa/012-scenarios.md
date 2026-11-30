# Task 012 – station occupancy: QA scenarios

Criteria, from [012-station-occupancy.md](../features/012-station-occupancy.md):
- C1 The station list shows an availability per station: `available` (status active, no active session), `charging` (an active session, whatever the status), `unavailable` (any other status, no active session).
- C2 A charging station shows the start time ("since ... UTC") and a link to the session.
- C3 The web list has an occupancy dropdown (GET form) that filters the list.
- C4 The operational status (set by people) and the occupancy (follows from sessions) are shown apart.
- C5 An operator can put a charging station into maintenance and can still stop its session.
- C6 For stations with session history, admins see "Has sessions" instead of Delete (list and detail page); stations without sessions keep Delete; viewers and operators never see Delete.
- C7 Every signed-in user can follow the session link; stopping still needs operator.
- C8 The API documentation lists the `occupancy` filter and the `activeSession` field.

| ID | Scenario |
|---|---|
| O00 | Isolation check (standing rule). |
| O01 | Sign in as admin. Create four stations through the UI, all with prefix `QA-`: QA-Free (status active), QA-Busy (active), QA-Maint (maintenance), and one with a third status if the form offers one (e.g. QA-Out). Serials `QA-SN-101` and up. |
| O02 | List: availability per station matches C1 (Free=available, Busy=available, Maint=unavailable, third status=unavailable). Status and availability are separate columns/values (C4). |
| O03 | Start a session on QA-Busy (meter start 1000). List shows QA-Busy as charging with "since ... UTC" and a Session link (C2). The link opens that session. QA-Free is still available. |
| O04 | Dropdown filter (C3): for each value (available, charging, unavailable) only the matching QA- stations are listed; "all"/empty shows all. Check the URL and that choosing the same value again and reloading keeps the selection. |
| O05 | Edit QA-Busy to status maintenance while its session runs. List: still charging (C1), status shows maintenance (C4). The session page still allows stopping (C5). |
| O06 | Stop that session (meter end 6000). QA-Busy becomes unavailable (maintenance). Edit it back to active: available. |
| O07 | Delete visibility as admin (C6): QA-Busy (has a session) shows "Has sessions" and no Delete, on the list and on its detail page; QA-Free shows Delete. Do NOT delete anything. |
| O08 | Start a second session on QA-Free as admin and leave it running for the next roles. Sign out. |
| O09 | Operator: availability column and session link visible; no Delete anywhere; Start/Stop controls work (stop the session on QA-Free; start nothing else); Edit is available. |
| O10 | Viewer: availability column, "since" and session link visible; the session page can be opened but has no Stop control; no Start, Edit or Delete controls. |
| O11 | Unusual input: `/stations?occupancy=bogus`, `/stations?occupancy=`, `/stations?occupancy[]=charging`, `/stations?occupancy=CHARGING`. Describe what a user sees (no crash/500 expected). |
| O12 | Swagger UI at `/api/doc` (C8): the `GET /api/v1/stations` operation lists an `occupancy` parameter with its allowed values, and the station schema shows `occupancy` and `activeSession`. |
| O13 | On every page: console messages and failed or 4xx/5xx requests. |
