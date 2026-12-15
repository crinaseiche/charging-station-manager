# Architecture Decision Records

Short records of significant technical decisions and why they were made. Open an ADR only when you touch the area it covers. Copy [`_TEMPLATE.md`](_TEMPLATE.md) for a new one (next number = last + 1). Never rewrite history: supersede an ADR with a new one.

| ID | Title | Status | Task |
|---|---|---|---|
| [0001](0001-docker-development-environment.md) | Docker development environment | Accepted | 001 |
| [0002](0002-environment-configuration-and-credentials.md) | Environment configuration and credentials | Accepted | 001 |
| [0003](0003-charging-station-data-model.md) | Charging station data model | Accepted | 002.1 |
| [0004](0004-timestamps-with-lifecycle-callbacks.md) | Timestamps with lifecycle callbacks | Accepted | 002.1 |
| [0005](0005-ignore-messenger-table-in-schema-diff.md) | Ignore the Messenger table in schema diffs | Superseded by 0010 | 002.1 |
| [0006](0006-ci-with-composer-scripts-and-github-actions.md) | CI with Composer scripts and GitHub Actions | Accepted | 002.1.2 |
| [0007](0007-web-ui-conventions-for-crud.md) | Web UI conventions for CRUD | Accepted | 002.2 |
| [0008](0008-rest-api-conventions.md) | REST API conventions | Accepted | 003 |
| [0009](0009-charging-sessions.md) | Charging sessions, locking and money | Accepted | 004 |
| [0010](0010-asynchronous-payments-with-messenger.md) | Asynchronous payments with Symfony Messenger | Accepted | 005 |
| [0011](0011-authentication-and-authorization.md) | Authentication and authorization | Accepted | 006 |
| [0012](0012-stale-session-detection-and-scheduler.md) | Stale session detection with console command and Scheduler | Accepted | 007 |
| [0013](0013-reporting-and-database-performance.md) | Reporting read model and database performance | Accepted | 008 |
| [0014](0014-backward-compatibility-strategy.md) | Backward compatibility strategy for the API and the database | Accepted | 009 |
| [0015](0015-rabbitmq-with-outbox-relay.md) | RabbitMQ for domain events behind a Messenger outbox relay | Accepted | 018 |
| [0016](0016-telemetry-consumers-and-backpressure.md) | Telemetry consumers, prefetch and backpressure | Accepted | 019 |
| [0017](0017-dynamodb-for-telemetry.md) | DynamoDB (Local) as the telemetry store | Accepted | 020 |
| [0018](0018-redis-cache-and-rate-limiter.md) | Redis for the report cache and the shared rate limiter | Accepted | 021 |
| [0019](0019-session-telemetry-in-dynamodb.md) | Session telemetry: charger ingestion endpoint, DynamoDB only, per-station limit | Accepted | 022 |
