# Task 013 – station list pagination and filters: QA scenarios

Criteria, from [013-station-list-pagination.md](../features/013-station-list-pagination.md):
- C1 `/stations` shows 20 stations per page, ordered by name, with "Showing x-y of z", "Page n of m", Previous and Next.
- C2 `status` and `q` (search in name, address, serial number) filters work beside `occupancy`; filters combine.
- C3 Every pager link and the filter form keep the active filters; submitting the form returns to page 1.
- C4 The web page is forgiving: a bad or extreme value in the URL is ignored or clamped, never an error page.
- C5 An empty result shows a message and no pager; the Clear link restores the full list.
- C6 Authorization and business rules are unchanged: Delete / "Has sessions" are right on every page; viewers and operators never see Delete.
- C7 The API is unchanged (not tested here; covered by the automated tests).

Data (all prefixed `QA-`, created through the UI as admin, 41 stations): `QA-P-01` ... `QA-P-36` (active), `QA-Maint` (maintenance), `QA-Out` (inactive), `QA-Charge` (active, gets a session), `QA-Café & Bar` (active). Plus `QA-Zed` (active) = 41. Serial numbers `QA-SN-001` and up, any address, any power.
Expected order: QA-Café & Bar, QA-Charge, QA-Maint, QA-Out, QA-P-01 ... QA-P-16 on page 1 (20); QA-P-17 ... QA-P-36 on page 2 (20); QA-Zed on page 3.

| ID | Scenario |
|---|---|
| P00 | Isolation check (standing rule). |
| P01 | Sign in as admin and create the 41 stations. |
| P02 | Page 1: 20 rows in the expected order, "Showing 1-20 of 41", "Page 1 of 3", a Next link, Previous not a link (C1). |
| P03 | Pages 2 and 3: expected rows, "Showing 21-40 of 41" / "Showing 41-41 of 41", both links on page 2, no Next on page 3 (C1). |
| P04 | Click through Next from page 1 to 3 and Previous back; write down every name seen: 41 distinct names, none twice (C1). |
| P05 | URL values (C4): `?page=0`, `?page=-1`, `?page=abc`, `?page=1.5`, `?page=999`, `?page=99999999999999999999`, `?page=%202%20`, `?page[]=2`, `?page=`. Each: valid page, no error; say which page you got. |
| P06 | Filters (C2): `?status=maintenance` (QA-Maint only), `?status=inactive` (QA-Out only), `?q=zed` (QA-Zed; case does not matter), `?q=qa-p-` (36 stations, 2 pages), `?q=cafe` (say whether the accented name matches), `?q=QA-SN-007` (serial number). |
| P07 | Filters with paging (C3): `?q=qa-p-` then Next: the URL still has `q`, page 2 shows "Showing 21-36 of 36" with QA-P-21 ... QA-P-36 (16 rows). Same with `?status=active&q=qa-p-`. |
| P08 | On page 3 of the unfiltered list pick Status = Maintenance and press Filter: you land on page 1 of the result, not on page 3 (C3). The dropdowns and the search box keep their values. |
| P09 | Start a session on QA-Charge. Occupancy: `charging` = 1 station, `available` = 38 stations (2 pages, Next keeps `occupancy`), `unavailable` = 2 stations (C2). Combine `status=active&occupancy=available`. |
| P10 | Empty result (C5): `?q=zzzz-nothing`, `?q=zzzz-nothing&page=3`, `?status=maintenance&occupancy=charging`: a message, no pager, the Clear link restores the full list. |
| P11 | Unusual input (C4): a 300-character `q`, `q=<script>alert(1)</script>`, `q=%25` and `q=_` (the stations have no % or _ in them: expect no match, not "everything"), `q=%FF`, `q[]=x`, `status[]=active`, `status=ACTIVE`, `limit=1000`, `q=` with only spaces (`q=%20%20`). Describe what you see; no error page expected, no script execution, 20 rows per page whatever `limit` says. |
| P12 | Roles (C6): as admin on page 2, stations without sessions show Delete; QA-Charge (page 1) shows "Has sessions" and no Delete. Sign out; as operator and as viewer, open pages 1 and 2: pager works, no Delete anywhere. |
| P13 | Browser behaviour: use browser back/forward across pages 1-2-3; reach Next with the keyboard (Tab, Enter); at a 375 px wide window say whether the filter form and the pager are usable. |
| P14 | Console and network on every page: failed or 4xx/5xx requests. |
