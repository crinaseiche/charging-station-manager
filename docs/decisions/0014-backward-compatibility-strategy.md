# ADR-0014: Backward compatibility strategy for the API and the database

- **Status:** Accepted
- **Date:** 2026-11-30
- **Task:** [009](../features/009-backward-compatibility.md)

## Context
Consumers of API v1 and rows in the database already exist. Features keep arriving (stale flags, payments, reports) and a cleaner money model is wanted. Changes must not break clients or require downtime, and "we did not break anything" must be checkable, not a belief.

## Decision
- **API v1 rules:** additive changes are allowed (new fields, endpoints, optional query parameters); removing, renaming, retyping, tightening validation, changing status codes or error shapes is a breaking change and needs a new version or an announced deprecation period. Clients are expected to ignore unknown fields.
- **Deprecation, not removal:** `SessionView` gained `cost {amountCents, currency}`; the flat `costCents` stays with an identical value and is marked `deprecated: true` in OpenAPI; `currency` is not deprecated because it is the currency of `priceCentsPerKwh` and `cost` is null while a session is active.
- **Contract tests:** `tests/Api/V1/ContractTest.php` checks the field names and JSON types of the station, session, payment, report and error shapes and checks that deprecated and new fields agree. Any change to a public shape must update this test on purpose, in the same PR.
- **Compatibility ledger:** the table in [legacy-code-and-compatibility.md](../learning/legacy-code-and-compatibility.md) lists every change that touched existing consumers (including the two deliberate behaviour changes: 409 on deleting a station with sessions, and mandatory authentication).
- **Database changes use expand, backfill, contract:** `charging_session.energy_wh` is added nullable (online, instant), written by new code (dual write), read tolerantly (falls back to `stop - start`), filled for old rows by the idempotent, batched command `app:sessions:backfill-energy`; readers move and a CHECK constraint is added in later releases. **Applied migrations are never edited** (a replaced index got a new migration).
- **Refactoring legacy code:** characterization tests first, then extraction (documented with the real `StationController` to `StationService` change and a kata).

## Consequences
- Deprecated fields stay in every response until a version change: a small cost in payload and in maintenance.
- Contract tests make intentional API changes slightly more laborious, which is the point.
- Backfills are operational steps: someone must run and verify them (the command reports what remains).
- Readers moved in [Task 017](../features/017-report-reads-energy-wh.md): the report sums `COALESCE(energy_wh, meter_stop_wh - meter_start_wh)` (still tolerant) and the report index gained `energy_wh`. Next contract steps: a CHECK constraint (completed sessions have `energy_wh`), then dropping the fallback and the meter columns from the report index.

## Alternatives considered
- Rename fields and bump to `/api/v2` immediately: heavy for a small change.
- Remove the flat fields at once: breaks unknown clients.
- Put the data migration inside the schema migration: long locks and a failure mode that is hard to resume.
- Header-based versioning or consumer-driven contract tools (Pact): sensible with many consumers; overkill for one team here.
