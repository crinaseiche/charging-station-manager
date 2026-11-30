# Task 009 – Backward Compatibility, Safe Migration and Legacy Refactoring

- **Status:** Implemented and verified locally by the agent; part of the overnight pull request.
- **Branch / commit:** `feature/task-005-payments-security-scheduling`
- **Decisions:** [ADR-0014](../decisions/0014-backward-compatibility-strategy.md)

## Requirements
Demonstrate a realistic, small backward-compatible API evolution; preserve existing consumers; add regression tests and document the strategy; include a practical example of a safe database migration and of legacy code refactoring.

## Implementation summary
- **API evolution:** `cost {amountCents, currency}` added to the session response; `costCents` kept (same value) and marked deprecated in OpenAPI (`currency` is not deprecated: a review showed `cost` is null on active sessions) (`CostView`, `SessionView`).
- **Regression tests:** `tests/Api/V1/ContractTest.php` checks the field names and JSON types of station, list envelope, session (legacy fields, additive fields, deprecated = new), payment, report and error responses (a subset check: extra fields are allowed, missing or retyped ones fail) and the `deprecated` flags in the OpenAPI document.
- **Safe migration (expand, backfill, contract):** migration `Version20261130001516` (nullable `energy_wh`), dual write in `ChargingSession::complete()`, tolerant read in `getEnergyWh()`, `EnergyBackfill` + `app:sessions:backfill-energy` (keyset-paginated, idempotent, `--dry-run`, reports completed rows without a stop meter).
- **Legacy refactoring example:** documented case study (`StationController` to `StationService`, protected by the `StationControllerTest` characterization tests (assertions unchanged)) and a kata in [docs/learning/legacy-code-and-compatibility.md](../learning/legacy-code-and-compatibility.md), plus the compatibility ledger of Tasks 003-009.

## Verification
Agent-verified locally in Docker (2026-11-30):
- `composer ci`: PHPStan level 8, **299 tests / 1159 assertions** for the whole branch at that commit (311 after [011](011-ultrareview-fixes.md)). New in this task: `ContractTest` (8 tests), `EnergyBackfillTest` (8 tests).
- Dev database: migration applied; `app:sessions:backfill-energy --dry-run` reported 7 sessions without `energy_wh`; the real run updated 7 and a second run 0 (idempotent). The API answer for those sessions is identical before and after (tolerant read).
- Not verified: the removal steps (readers migrated, CHECK constraint, removing the deprecated fields) are described, not executed; behaviour with very large backfills (the tests use small batches).

## Known limitations / follow-ups
- `energy_wh` is not read by the report yet (next release step, with an index change).
- No consumer inventory (who calls which fields); a real deprecation needs access logs or API keys.
