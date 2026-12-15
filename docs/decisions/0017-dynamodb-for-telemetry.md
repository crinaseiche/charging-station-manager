# ADR-0017: DynamoDB (Local) as the telemetry store

- **Status:** Accepted (2026-12-14, learning scope; see Consequences). Amended by [ADR-0019](0019-session-telemetry-in-dynamodb.md) (2026-12-15): DynamoDB is now the only telemetry store; the `TELEMETRY_SINK` switch and the MySQL table are removed, readings carry `sessionId`.
- **Date:** 2026-12-14
- **Task:** [020](../features/020-dynamodb-telemetry-store.md)

## Context
Task 019 showed that meter-reading consumers are limited by one MySQL write per reading. Telemetry is append-only, keyed by station and time, read by known patterns and never joined, which fits a key-value/wide-column store. The project must stay local and free: DynamoDB Local in Docker, no AWS account.

## Decision
- Telemetry readings may be stored in DynamoDB (single table `csm-telemetry`, designed from four access patterns); business data stays in MySQL.
- Keys: `PK=STATION#id`, `SK=READING#<time>#<readingId>`; a "latest" item per station; GSI1 on `DAY#date#shard` with 4 write shards for the cross-station daily export.
- Idempotency by conditional writes on deterministic keys; out-of-order protection by a conditional update on `measuredAt`.
- The sink is chosen per process by `TELEMETRY_SINK` (default `mysql`), so nothing changes unless asked.
- Client: `async-aws/dynamo-db` (typed, per-service package, PHPStan-friendly, uses the existing `symfony/http-client`).

## Consequences
- Two stores for one kind of data: a deliberate learning set-up; production would choose one.
- No joins or ad-hoc queries on readings: new questions need a new key design or index (or an export).
- DynamoDB Local does not emulate partitions, throttling, capacity limits, adaptive capacity or replication lag; numbers measured locally say nothing about AWS throughput. Those limits are documented, not demonstrated.
- Cross-item writes (reading + latest) are not atomic; correctness comes from idempotent, conditional writes instead of transactions.

## Alternatives considered
- `aws/aws-sdk-php`: official and widespread, but one very large package with untyped arrays; same API concepts.
- `TransactWriteItems` for reading + latest: atomic, but double cost and conflicts on the hot "latest" item.
- Keep MySQL and batch inserts: likely enough for this volume; not a DynamoDB lesson.
- `PK=STATION#id#day` (time-bucketed partitions): bounds partition size but splits range queries across days; noted as the scaling option.
