# ADR-0015: RabbitMQ for domain events behind a Messenger outbox relay

- **Status:** Accepted (2026-12-14, implemented in Task 018 A2–A4)
- **Date:** 2026-12-13
- **Task:** [018](../features/018-rabbitmq-event-workflow.md)

## Context
We want an event-driven workflow on RabbitMQ (fan-out to independent consumers). Writing to MySQL and publishing to a broker cannot be committed atomically (the dual-write problem). Payments already rely on the Doctrine transport sharing the business transaction ([ADR-0010](0010-asynchronous-payments-with-messenger.md)).

## Decision
- Payments stay on the Doctrine transport, unchanged.
- `SessionCompleted` (stable UUID v4 `eventId`, self-contained JSON payload) is dispatched to a Doctrine `outbox` queue inside `SessionService::stop()`'s transaction. The Doctrine transport uses the EntityManager's DBAL connection, so it commits or rolls back with the session (tested).
- One relay worker consumes `outbox` and re-dispatches to the AMQP `events` transport (`TransportNamesStamp` + `AmqpStamp` routing key) with publisher confirms. Retries up to 20 times (≤ 60 s apart), so a broker outage only delays delivery. At start-up it declares the AMQP topology and waits while RabbitMQ is unreachable.
- Topic exchange `charging.events` with alternate exchange `charging.unroutable`. Durable quorum queues, one per consumer, bound to `session.completed`. Handlers are restricted with `fromTransport`.
- Consumers are idempotent through an inbox table `processed_event (consumer, event_id)` written in the same transaction as their side effect. Messenger retries (1/2/4 s) return only to the failing queue. Exhausted messages go to `events_failed`, a **Doctrine** queue (changed during implementation: the AMQP receiver cannot list messages, so `messenger:failed:show` would be blind).
- New dependency: `symfony/amqp-messenger` (needs `ext-amqp` 2.3 in the PHP image).

## Consequences
- An event exists if and only if the session committed. Delivery is at least once (a relay crash after a confirm republishes). Database side effects happen once per consumer.
- No ordering guarantee (retries, outages, parallel consumers); consumer logic is order-independent (increments).
- Extra latency (the outbox is polled). The relay is a single instance and the throughput ceiling (measured in Task 018). The outbox grows in MySQL during an outage; an outage longer than ~15 min moves events to `failed` (operator replay).
- Symfony's AMQP receiver uses `basic.get`: no prefetch. A message redelivered after a crash is routed into the retry path (poison-message protection).
- More infrastructure: a broker in dev, QA (in memory) and CI.

## Alternatives considered
- Explicit `outbox_event` table plus a `SKIP LOCKED` relay command: more code that rebuilds what `messenger_messages` provides.
- Publishing after commit: loses events if the process dies between commit and publish.
- Moving payments to RabbitMQ: reintroduces the dual write for the most critical flow.
- Change data capture (Debezium): too much infrastructure for this project.
- A native RabbitMQ dead-letter exchange on the consumer queues: Messenger nacks the original on every retry, so it would dead-letter a copy per attempt.
