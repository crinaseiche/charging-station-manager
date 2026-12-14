# ADR-0016: Telemetry consumers, prefetch and backpressure

- **Status:** Accepted (2026-12-14, as an experiment; see Consequences)
- **Date:** 2026-12-14
- **Task:** [019](../features/019-telemetry-throughput.md) (Task 018, increment B)

## Context
High-volume meter readings need a different trade-off than business events: no business row to keep consistent (no outbox), many small messages, and a consumer that should not fall behind. Symfony's AMQP receiver polls with `basic.get` (verified in `vendor/symfony/amqp-messenger` and with `rabbitmqctl list_consumers`), so broker prefetch cannot be used through Messenger.

## Decision
- Publish readings straight to a `telemetry` direct exchange with publisher confirms; quorum queue `telemetry.meter-readings` capped with `x-max-length: 10000` and `x-overflow: reject-publish`, so overload becomes a nack the producer must handle instead of unbounded broker memory/disk use.
- Keep Messenger (`messenger:consume telemetry`) as the supported consumer. Add a native ext-amqp consumer (`basic.consume` + prefetch) only as a measured experiment, sharing the same idempotent store.
- Idempotency by a unique `reading_id` on the stored row (no separate inbox).

## Consequences
- Measured (Task 019): broker side, prefetch 50 in one process ~6600 readings/s vs Messenger ~370/s per worker; with one INSERT per reading every variant fell to 74–562/s, so the database write, not the broker, limited these runs (not profiled; with storing, native vs Messenger varied with host load and is not settled).
- The native consumer lacks Messenger's retries, failure transport, signals handling and middleware; it is not used in production paths.
- Producers must treat a nack as "slow down / retry later"; `app:telemetry:publish` only counts them.
- A quorum queue lets one message past `x-max-length` before rejecting (observed and tested).
- Failed readings go to their own `telemetry_failed` queue; invalid readings skip retries. A Messenger retry returning (dead-lettered) to a full reject-publish queue can be dropped silently: retries are not a delivery guarantee under overload.

## Alternatives considered
- `x-overflow: drop-head`: keeps the newest readings by silently discarding the oldest; acceptable for some telemetry but loses data without telling anyone.
- Enqueue/php-amqplib with a long-running consumer: new dependency for an experiment.
- Batching inserts per prefetch window: the obvious next step after this measurement; not built.
