# Task 018 – RabbitMQ event workflow behind a Messenger outbox relay (increment A)

- **Status:** In progress (A1 implemented and lab done, in a pull request for review; A2-A4 Planned)
- **Branch / commit:** `feature/task-018-rabbitmq`
- **Decisions:** [ADR-0015](../decisions/0015-rabbitmq-with-outbox-relay.md) (Proposed); payments stay as in [ADR-0010](../decisions/0010-asynchronous-payments-with-messenger.md)

## Requirements
Hands-on learning of RabbitMQ and event-driven reliability for interview preparation, on a realistic EV charging flow, without weakening existing guarantees.
- Stopping a session also emits a `SessionCompleted` event (stable `eventId`, self-contained payload). It is written to a Doctrine `outbox` queue **in the same transaction and on the same connection** as the session, payment and `ProcessPayment` message.
- One relay worker republishes outbox events to RabbitMQ (topic exchange `charging.events`, routing key `session.completed`) with **publisher confirms**. It never sends an event back to its own queue. A broker outage only delays delivery.
- Unroutable messages go to an alternate exchange and land in a visible queue, instead of being silently dropped.
- Two independent consumers (analytics projection `station_daily_energy`, simulated notifications) on durable quorum queues. Each is idempotent through its own inbox (`processed_event`, key `(consumer, event_id)`) written in the same transaction as its side effect.
- Messenger retries go back to the failing queue only. Exhausted messages go to an `events_failed` queue and can be replayed. Failure simulation uses the station serials `NOTIFY-FLAKY` and `NOTIFY-DOWN`.
- Local only (Docker), Management UI on `127.0.0.1:15672`. Dev, QA profile and CI supported. `composer ci` green at PHPStan level 8.
- Each slice ships with explanations (what RabbitMQ does natively, what Messenger does, what we built), manual lab exercises, automated tests and, where it applies, measured numbers.
- **Out of scope:** moving payments off the Doctrine transport; a custom outbox table; change data capture; real e-mail or SMS; RabbitMQ clustering; practical SQS (documented as a comparison only); telemetry throughput (increment B, a separate task).

### Slices (one pull request each)
| Slice | Delivers | Acceptance |
|---|---|---|
| A1 | RabbitMQ service with Management UI (dev only; the app does not connect yet) | UI reachable; a message published by hand can be fetched by hand; data survives recreation; `composer ci` green |
| A2 | `ext-amqp`, `symfony/amqp-messenger`, QA broker and CI wiring (moved from A1, 2026-12-14); event, outbox, relay, topology, confirms, alternate exchange | Commit gives 1 outbox row, rollback gives 0 (test); relay leaves 0 in the outbox and sends 1 to `events` (test); 20 stops during a broker outage give 20/20 in each queue after restart (lab) |
| A3 | Consumers, inbox, projection, notifications, retries, `events_failed` | Duplicate or reordered events give the same rows (tests); kill mid-handler leads to redelivery; `NOTIFY-DOWN` replay gives exactly 1 row (lab) |
| A4 | Load generator `app:sim:sessions`, lab runbook | Measured events/s for the relay and for 1 vs 3 consumers recorded (no invented targets) |

## Implementation summary
**A1** (plan: [2026-12-14-task-018-a1-rabbitmq-service.md](../superpowers/plans/2026-12-14-task-018-a1-rabbitmq-service.md)):
- `compose.yaml`: service `rabbitmq` (`rabbitmq:4.4-management-alpine`). It has a fixed `hostname: rabbitmq`, because the node name, and with it the data directory, depends on the hostname. Credentials come from `RABBITMQ_DEFAULT_USER/PASS` (required; the built-in `guest` user only works from inside the container). The UI is on `127.0.0.1:${RABBITMQ_MANAGEMENT_PORT:-15672}`, AMQP 5672 is internal only, data is in volume `rabbitmq_data`, and the health check is `rabbitmq-diagnostics -q ping`.
- `.env.docker.example`: the three variables. README section "RabbitMQ", ARCHITECTURE topology and service row, and lab guide [rabbitmq-and-event-driven.md](../learning/rabbitmq-and-event-driven.md).
- Scope change (user-approved): the PHP extension, the Messenger integration, the QA broker and CI move to A2, the first slice that uses them.

## Verification
**A1** (2026-12-14, by the agent):
- Before the variables were added to `.env.docker`, `up -d rabbitmq` failed with "required variable RABBITMQ_DEFAULT_PASS is missing a value: Set RABBITMQ_DEFAULT_PASS in .env.docker".
- After they were added, the container became healthy. `rabbitmq-diagnostics status`: RabbitMQ 4.4.1, node `rabbit@rabbitmq`, management plugin enabled, listeners 5672 (AMQP) and 15672 (HTTP).
- A marker vhost `a1-persist-check` was still listed after `up -d --force-recreate rabbitmq` (then deleted).
- The other services were unaffected (`ps`).
- `composer ci` green: 565 tests, 2059 assertions.
- The user's UI lab (2026-12-14), all 7 exercises completed:
  - nack with requeue gave `redelivered = true` on the second get;
  - one topic publish gave one copy in each bound queue;
  - `session.started` was "published, but not routed" and the counts were unchanged;
  - `session.*` routed only to its queue, and a message matching two bindings of the same queue gave one copy;
  - after `restart rabbitmq`, the durable queues and persistent messages survived and the explicit non-persistent message was lost;
  - the messages published from the exchange page showed `delivery_mode: 2` and survived (the agent had predicted a non-persistent default; the user's expectation was right);
  - cleanup done.

## Known limitations / follow-ups
- Planned limitations (see ADR-0015): at-least-once delivery, no ordering guarantee, about 1 s relay latency, single broker node and single relay, exactly-once only for database side effects.
- Increment B (meter-reading telemetry, worker scaling, prefetch with a native consumer, overload and backpressure) is a separate task with its own design.
