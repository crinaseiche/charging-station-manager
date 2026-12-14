# ADR-0015: RabbitMQ for domain events behind a Messenger outbox relay

- **Status:** Proposed
- **Date:** 2026-12-13
- **Task:** [018](../features/018-rabbitmq-event-workflow.md)

## Context
We want an event-driven workflow on RabbitMQ (fan-out to independent consumers). Writing to MySQL and publishing to a broker cannot be committed atomically (the dual-write problem). Payments already rely on the Doctrine transport sharing the business transaction ([ADR-0010](0010-asynchronous-payments-with-messenger.md)).

## Decision
- Payments stay on the Doctrine transport, unchanged.
- `SessionCompleted` (stable UUID `eventId`) is dispatched to a Doctrine `outbox` queue inside `SessionService::stop()`'s transaction. The Doctrine transport uses the EntityManager's DBAL connection, so it commits or rolls back with the session.
- One relay worker consumes `outbox` and re-dispatches to the AMQP `events` transport (`TransportNamesStamp`) with publisher confirms. It has a long retry policy, so a broker outage only delays delivery.
- Topic exchange `charging.events` with an alternate exchange for unroutable messages. Durable quorum queues, one per consumer, are bound to `session.completed`. Handlers are restricted with `fromTransport`.
- Consumers are idempotent through an inbox table `processed_event (consumer, event_id)` written in the same transaction as their side effect. Messenger retries return only to the failing queue. Exhausted messages go to `events_failed`.
- New dependency: `symfony/amqp-messenger` (needs `ext-amqp` in the PHP image).

## Consequences
- An event exists if and only if the session committed. Delivery is at least once (a relay crash after a broker confirm republishes the event). Database side effects happen once per consumer.
- No ordering guarantee (retries, outages, parallel consumers); consumer logic must not depend on order.
- About 1 s extra latency (the outbox is polled). The relay is a single instance and the throughput ceiling. The outbox grows in MySQL during an outage. An outage longer than the relay retries moves events to `failed` (operator replay).
- Symfony's AMQP receiver uses `basic.get`, so broker prefetch does not apply (relevant for high-throughput work).
- More infrastructure: a broker in dev, QA and CI.

## Alternatives considered
- Explicit `outbox_event` table plus a `SKIP LOCKED` relay command: more code that rebuilds what `messenger_messages` provides.
- Publishing after commit: loses events if the process dies between commit and publish.
- Moving payments to RabbitMQ: reintroduces the dual write for the most critical flow.
- Change data capture (Debezium): too much infrastructure for this project.
