# Task 020 – DynamoDB as the telemetry store (DynamoDB Local)

- **Status:** In progress. Implemented and verified 2026-12-14 on `feature/task-020-dynamodb` (stacked on PR #19); code review pending; user lab pending.
- **Branch / commit:** `feature/task-020-dynamodb`
- **Decisions:** [ADR-0017](../decisions/0017-dynamodb-for-telemetry.md)

## Requirements
Learn DynamoDB through a realistic use case, locally only (DynamoDB Local in Docker, no AWS resources): partition and sort keys, composite keys, a GSI, Query vs Scan, consistency, conditional writes and concurrency, idempotency, pagination, hot partitions, high volume, TTL, trade-offs with MySQL. Separate what runs locally from what needs real AWS. Keep existing behaviour; no unnecessary complexity.

**Use case:** meter-reading telemetry (Task 019). It is append-heavy, time-ordered, read by station and time range, and was MySQL-bound in Task 019, which is the classic DynamoDB shape. Business data (stations, sessions, payments) stays in MySQL: it needs transactions, joins and ad-hoc reports.

**Access patterns (designed first):**
| # | Pattern | Operation |
|---|---|---|
| AP1 | Readings of one station in a time range, newest first, paged | Query base table `PK = STATION#id`, `SK BETWEEN` |
| AP2 | Latest reading of a station (strong or eventual) | GetItem `STATION#id` / `LATEST` |
| AP3 | All readings of one day across stations (export) | Query GSI1 per shard `DAY#date#0..3` |
| AP4 | Store a reading exactly once, ignore late/out-of-order ones for "latest" | conditional Put / Update |

**Out of scope:** real AWS (IAM, provisioned capacity, global tables, Streams), moving business data off MySQL, a UI.

## Design
- **Table** `csm-telemetry` (single table, on-demand): `PK`, `SK` (strings); `GSI1` on `GSI1PK`/`GSI1SK` (projection ALL); TTL attribute `expiresAt` (epoch seconds, measured + 30 days).
- **Reading item:** `PK=STATION#7`, `SK=READING#2026-12-14T09:00:00Z#<readingId>`, `GSI1PK=DAY#2026-12-14#<crc32(readingId) % 4>`, `GSI1SK=<measuredAt>#STATION#7`, plus `readingId`, `stationId`, `meterWh`, `measuredAt`, `expiresAt`. Put with `attribute_not_exists(PK)`: a redelivered reading fails the condition = duplicate (idempotency without an inbox).
- **Latest item:** `PK=STATION#7`, `SK=LATEST`; `UpdateItem` with condition `attribute_not_exists(measuredAt) OR measuredAt < :m` (an older or repeated reading changes nothing). Always attempted, also after a duplicate Put, so a crash between the two writes heals on redelivery.
- **Integration:** a `MeterReadingSink` interface with the MySQL store (Task 019) and a DynamoDB store; `TELEMETRY_SINK=mysql|dynamodb` (default `mysql`) chooses it for both consumers; `app:telemetry:bench --sink=dynamodb`.
- **API:** `GET /api/v1/stations/{id}/readings?from&to&limit&cursor` (AP1; opaque cursor = encoded `LastEvaluatedKey`, validated) and `GET /api/v1/stations/{id}/readings/latest?consistent=true|false` (AP2). 503 problem if DynamoDB is unreachable.
- **Experiments** `app:dynamodb:lab <name>`: `query-vs-scan`, `consistency`, `concurrency` (lost update vs optimistic lock vs atomic counter, parallel processes), `hot-partition`, `batch`, `ttl`, `pagination`. `app:dynamodb:setup` creates the table idempotently.
- **Environments:** `dynamodb` service (`amazon/dynamodb-local:3.3.2`, volume, `127.0.0.1:8000` for NoSQL Workbench / AWS CLI); QA `dynamodb-qa` in memory; CI service, tests in group `dynamodb`. Dummy credentials (Local accepts any).

## Implementation summary
- `dynamodb` service (`amazon/dynamodb-local:3.3.2`, `-sharedDb`, volume `dynamodb_data`, health check, `127.0.0.1:8000`) plus a one-shot `dynamodb-volume-init` (chown of the new volume; the emulator runs as uid 1000). QA: `dynamodb-qa` in memory; CI: service + `REQUIRE_DYNAMODB_TESTS`.
- Client `async-aws/dynamo-db` 3.12 (`config/services.yaml`, no logger: it logs every expected 400 as an error). Settings `DYNAMODB_*` in `.env` (dummy keys); tests use `csm-telemetry-test`.
- `src/Telemetry/DynamoDb`: `TelemetryTable` (key design, idempotent create + TTL, drop for tests/labs), `DynamoMeterReadingStore` (conditional Put + conditional "latest" update), `TelemetryReadings` (AP1–AP3), `ReadingPage`, `InvalidCursorException`. `MeterReadingSink` + `ConfiguredMeterReadingSink` (`TELEMETRY_SINK`, default `mysql`); `MeterReadingRules` (validation shared with the MySQL store, now also checks the reading id).
- API `TelemetryController`: readings (cursor pages, 400 bad cursor, 422 bad range) and latest (`consistent`), 503 when DynamoDB is unreachable.
- Commands: `app:dynamodb:setup`, `app:dynamodb:lab <experiment>` (lab tables `lab-*` only), `app:telemetry:bench --sink=dynamodb`.
- Tests: `DynamoMeterReadingStoreTest` (9) and `TelemetryApiTest` (9), group `dynamodb`; `ConfiguredMeterReadingSinkTest` (2, no DynamoDB needed); OpenAPI contract test lists the two operations.
- Code review (independent, 2026-12-14): no critical issues. Fixed: a future `from` without `to` gave 503 (now 422); the cursor now carries the first page's range (the default 24 h window moved between pages and could reject a valid cursor); reads filter expired items; reading id limited to 36 characters like the MySQL column (the MySQL path also refuses other ids now, tested); 503 only for network, 5xx and throttling errors (others are a logged 500); `consistent=maybe` is 400; `dayExport` uses the UTC day; CI health check; the root init container keeps only `CHOWN`, read-only filesystem; lab fails on a failed worker.

## Verification
2026-12-14, by the agent, all against DynamoDB Local 3.3.2 on one laptop: `composer ci` green, 611 tests, 2257 assertions. QA: table created in `dynamodb-qa`, 50 readings published and stored through the native consumer with `TELEMETRY_SINK=dynamodb`. Table survived a container restart.

| Experiment (`app:dynamodb:lab`) | Result |
|---|---|
| `query-vs-scan`, 2000 items / 20 stations | Query: 100 returned, 100 read, 2.5 RCU; Scan + filter: 100 returned, **2000 read, 50 RCU** |
| same, 20 000 items | Query 1000 read, 25 RCU, 1 call; Scan 20 000 read, 499.5 RCU, 4 calls (1 MB pages) |
| `concurrency`, 4 processes × 50 | lost update: **68 of 200**; optimistic lock: 200 (524 condition failures retried); atomic `ADD`: 200 |
| `consistency` | eventual 0.5 RCU, strong 1 RCU, both saw the new value (one copy locally); strong read on GSI refused: "Consistent reads are not supported on global secondary indexes" |
| `pagination`, 25 items, Limit 10 | pages 10 / 10 / 5, `LastEvaluatedKey` empty after the last |
| `hot-partition`, 10 000 readings of one day | 1 shard: 100 % on one key; 4: max 25 %; 16: max 7 % (key calculation, no throttling locally) |
| `batch`, 2000 items | PutItem 175 items/s, BatchWriteItem 235 items/s, 0 unprocessed |
| `ttl`, wait 90 s | 3 items stay in the table; the `expiresAt > now` filter hides the 2 expired ones. **No deletion by DynamoDB Local observed.** |

Telemetry bench, DynamoDB sink, 5000 readings, `--env=prod`: native 1 worker prefetch 50: 106 and 114 readings/s; native 4 workers: 45/s; Messenger 4 workers: 64/s. More workers were slower: DynamoDB Local (one Java process over SQLite) is the bottleneck, so this measures the emulator, not DynamoDB. A same-session MySQL comparison run was refused by the agent's permission check; Task 019's MySQL numbers (74–562/s) are the reference.

## Known limitations / follow-ups
- Locally impossible: partitions, throttling, adaptive capacity, on-demand scaling, replication lag (eventual reads never stale), TTL deletion (not observed within 90 s), Streams, global tables, IAM, cost. Documented as AWS behaviour, not demonstrated.
- Idempotency differs from MySQL for a reading id re-sent with a different time or station: DynamoDB stores a second item (pinned by a test); a redelivered message is a duplicate in both.
- The native consumer (Task 019) rejects a reading without requeue when DynamoDB is unreachable, so it is lost there; Messenger retries it.
- Reading + latest are two writes without a transaction; a crash between them heals on redelivery (latest is re-attempted), but a reader can briefly see a reading newer than "latest".
- The bench's DynamoDB progress count queries 10 partitions every 250 ms (one run counted this way gave 106/s, an earlier run ended by queue depth 114/s: a rough, single-comparison estimate of the overhead); partitions grow with every run.
- No batching in the consumers (one PutItem + one UpdateItem per reading); `latest` per station is a hot item by design.
- `PK=STATION#id` grows without bound per station; at scale a time bucket (`STATION#id#month`) would cap partition size.
