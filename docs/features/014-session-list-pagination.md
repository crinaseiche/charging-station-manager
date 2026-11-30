# Task 014 – Pagination for the web sessions list

- **Status:** Planned (not started; follows Task 013, whose pager it reuses)
- **Branch / commit:** `feature/task-014-session-list-pagination` (after Task 013)
- **Decisions:** none new expected

## Requirements
`/sessions` shows only the 50 newest sessions with no pager and no message, so older sessions cannot be reached in the web UI. Add pagination (20 per page, deterministic order newest first with the id as tie-break) and keep the existing "only sessions flagged for review" filter in every link. The API list is already paginated and does not change. The web UI is forgiving with invalid input (arrays included); the API keeps its validation.
Out of scope: new filters (station, status) unless agreed when the task starts; changes to sessions, payments or authorization.

## Plan (to be refined when the task starts)
- Reuse `SessionListQuery`, `ChargingSessionRepository::search()` / `countMatching()` and `PageMeta`; reuse the pager markup from Task 013 (a Twig include).
- Check the plans with EXPLAIN on the seeded test database (`app:perf:seed`): the list is ordered by `started_at`, which has an index.
- Tests: page content and totals, clamping, filter kept in links, constant query count (the station is fetch-joined), `composer ci`.

## Implementation summary
*Fill in after implementation.*

## Verification
*Actual results only. Nothing is implemented yet.*

## Known limitations / follow-ups
None yet.
