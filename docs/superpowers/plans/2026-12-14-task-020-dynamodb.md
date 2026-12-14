# Task 020 DynamoDB Telemetry Store Implementation Plan

> **For agentic workers:** executed natively (autonomous mode approved by the user 2026-12-14), one independent review of the whole branch at the end.

**Goal:** Store telemetry readings in DynamoDB Local behind a sink switch, expose them through two API endpoints, and provide reproducible experiments for the DynamoDB concepts listed in the spec.

**Architecture:** single table `csm-telemetry` (PK/SK, GSI1 with 4 day shards, TTL `expiresAt`); `MeterReadingSink` interface with MySQL and DynamoDB implementations selected by `TELEMETRY_SINK`; read side `TelemetryReadings` used by the API; `app:dynamodb:lab` experiments.

**Tech Stack:** Symfony 7.4, `async-aws/dynamo-db` ^3.12, `amazon/dynamodb-local:3.3.2`.

**Spec:** `docs/features/020-dynamodb-telemetry-store.md`, `docs/decisions/0017-dynamodb-for-telemetry.md`

## Global Constraints
- PHP 8.5 strict types, PHPStan level 8, `composer ci` green; no other new dependency.
- Local only: endpoint from `DYNAMODB_ENDPOINT`; dummy credentials `local`/`local`; nothing points at AWS.
- `TELEMETRY_SINK` default `mysql`: existing behaviour unchanged.
- Tests that need DynamoDB are in group `dynamodb`, skip without it unless `REQUIRE_DYNAMODB_TESTS=1` (CI).

## Review Focus
1. Duplicate or out-of-order readings: stored once, "latest" never goes back in time (test).
2. Tampered or foreign API cursor: 400, never a read outside the station (test).
3. DynamoDB down: API answers 503 problem, consumers fail the message so Messenger retries (test with a bad endpoint).
4. `from` > `to` or bad timestamps: 400 (test).
5. Table missing: setup command creates it idempotently; second run is a no-op (test).

---

### Task 1: Infrastructure
**Files:** `compose.yaml` (dynamodb, dynamodb-qa, php env), `.env`, `.env.test`, `config/services.yaml` (DynamoDbClient), `.github/workflows/ci.yml`, `composer.json/lock`.
- [ ] `composer require async-aws/dynamo-db:^3.12` in Docker.
- [ ] Service `dynamodb` (persistent `-sharedDb -dbPath`), `dynamodb-qa` (`-inMemory`), CI service; `php`/`worker`/QA get `DYNAMODB_*`.
- [ ] Verify: container up, a ListTables call from `php` succeeds.

### Task 2: Table and store
**Files:** `src/Telemetry/DynamoDb/{TelemetryTable,DynamoMeterReadingStore}.php`, `src/Telemetry/{MeterReadingSink,ConfiguredMeterReadingSink}.php`, `src/Command/SetupDynamoDbCommand.php`, handler + native consumer use the interface. Test `tests/Telemetry/DynamoMeterReadingStoreTest.php`.
- [ ] Tests: store once (`true` then `false`), key layout, latest only moves forward, older reading ignored, invalid reading rejected, setup twice OK.
- [ ] Implement; `app:dynamodb:setup`.

### Task 3: Read side and API
**Files:** `src/Telemetry/DynamoDb/TelemetryReadings.php`, `src/Controller/Api/V1/TelemetryController.php`, DTOs in `src/Api`, test `tests/Api/TelemetryApiTest.php`.
- [ ] Tests: pages newest-first with cursor, last page has no cursor, foreign/garbage cursor 400, bad range 400, latest 404/200, unknown station 404, unauthenticated 401, DynamoDB down 503.

### Task 4: Experiments and bench
**Files:** `src/Command/DynamoDbLabCommand.php`, `BenchTelemetryCommand` `--sink`.
- [ ] Each experiment runs against the dev table prefix `lab-` tables (never the telemetry table except `pagination`), prints measured values.
- [ ] Run all; record results.

### Task 5: Docs, review, PR
- [ ] Feature doc, ADR, ARCHITECTURE, README, learning guide + interview Q&A, ROADMAP.
- [ ] Independent review, fixes, `composer ci`, QA check, push, PR (no merge).
