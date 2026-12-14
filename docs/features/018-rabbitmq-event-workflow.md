# Task 018 – RabbitMQ event workflow behind a Messenger outbox relay (increment A)

- **Status:** Done. A1 merged (PR #17), A2–A4 merged 2026-12-14 (PR #18); the user's lab for A2–A4 is pending. Increment B is [Task 019](019-telemetry-throughput.md).
- **Branch / commit:** A1 `6564512`, A2–A4 `d783b37` on `main`
- **Decisions:** [ADR-0015](../decisions/0015-rabbitmq-with-outbox-relay.md) (Accepted); payments stay as in [ADR-0010](../decisions/0010-asynchronous-payments-with-messenger.md)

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

**A2–A4** (plans: [a2-1](../superpowers/plans/2026-12-14-task-018-a2-1-amqp-connection.md); the rest ran autonomously at the user's request):
- PHP image: `pecl install amqp-2.3.0` (librabbitmq 0.15); `symfony/amqp-messenger` 7.4; CI `setup-php` gets `amqp`. DSN built in `config/services.yaml` from `RABBITMQ_*` with `urlencode`, so any password works.
- `SessionCompleted` (`src/Message/Event`, interface `IntegrationEvent`), routed to the Doctrine `outbox` queue; dispatched in `SessionService::stop()` inside the transaction, before the payment request.
- `RelayIntegrationEventHandler` (`fromTransport: outbox`) re-dispatches to `events` with `TransportNamesStamp` + `AmqpStamp`. `messenger.yaml`: topic `charging.events` with alternate exchange `charging.unroutable`, quorum queues `analytics.session-completed` and `notifications.session-completed`, confirms (5 s), JSON serializer, consumer transports sharing the declarations through YAML anchors, retries 1/2/4 s, `events_failed` (Doctrine).
- Consumers: `ProjectSessionEnergyHandler` → `station_daily_energy` (upsert increments, UTC day); `SendSessionReceiptHandler` → `SimulatedNotificationSender` (`NOTIFY-FLAKY|DOWN|SLOW`, current serial read at processing time) → `notification_log`. Both go through `Inbox::processOnce()` (`processed_event`, same transaction). Migration `Version20261214105217` (3 tables, entities for schema validation).
- Compose: `relay` (one instance; declares the AMQP topology, waits while RabbitMQ is down), `events-analytics`, `events-notifications` (scalable). QA: `rabbitmq-qa` (tmpfs), `relay-qa`, `events-qa` on `csm-qa-net`. CI: RabbitMQ 4.4 service, `REQUIRE_AMQP_TESTS=1`.
- Commands: `app:sim:sessions`, `app:events:status`, `app:events:measure`. Tests: `tests/Messaging` (outbox atomicity on the real Doctrine outbox, relay, consumers, JSON round trip, real-broker group `amqp`).
- Deviations found while verifying: `events_failed` moved from RabbitMQ to MySQL (the AMQP receiver cannot list, so `failed:show` was blind); the relay sets up only the AMQP transports (a bare `setup-transports` created `messenger_messages` before the migrations and broke them on a fresh QA database).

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

**A2–A4** (2026-12-14, by the agent, dev stack unless stated):
- `composer ci` green: 586 tests, 2173 assertions after the review fixes (the 3 real-broker tests ran, not skipped).
- Topology after `setup-transports`: the exchanges, both quorum queues, `unroutable`, bindings `session.completed` (`rabbitmqctl list_bindings`).
- Happy path: 5 stops gave 5 events in each consumer. QA: 5 stops on a fresh QA stack, projection equal to the completed sessions.
- Broker outage, relay starting while it was down: 20 stops gave 20 waiting outbox rows, then 20/20 in each consumer after `start rabbitmq`. The relay crash-looped in `setup-transports` → fixed with a wait loop. Outage under a running relay: 10 stops, "Sending for retry #1..#3" with backoff, then 10/10 delivered, 0 in `failed`.
- Unroutable: a publish with key `session.started` landed in `unroutable` (1), the consumer queues stayed at 0.
- `NOTIFY-FLAKY`: two failures, a receipt on the 3rd attempt. `NOTIFY-DOWN`: 4 attempts, then listed by `failed:show --transport=events_failed`; a replay while still down puts it back with a new id. A replay after repairing the station is covered by a test (live: user lab).
- Crash: `kill events-notifications` during the 20 s `NOTIFY-SLOW` handler; the queue went from Unacked 1 to Ready 1; on restart Symfony rejected the redelivered message into retry #1, then one receipt.
- Duplicate: a second identical publish of a real event; the log shows "added" then "duplicate skipped", the counters grew by 1.
- After 4054 completed sessions: 4040 events processed once by each consumer (the 14 others predate Task 018).
- Throughput, dev environment (debug, `-vv` logs, WSL2 laptop), 2000 events, single runs:

| Stage | Events/s |
|---|---|
| Producer `app:sim:sessions` (start + stop, payment, outbox) | 45 alone, 34 with the relay running |
| Relay (1 instance, confirm per publish) | 39 |
| Analytics, 1 / 3 consumers | 96 / 170 |
| Notifications, 1 / 3 consumers | 115 / 286 |

  Reading: the relay is the ceiling (one row lock, one confirm round trip per event). Analytics scales worse than notifications; all events hit one `station_daily_energy` row (hypothesis: row-lock contention). With 3 workers running, `rabbitmqctl list_consumers` was empty: Messenger polls with `basic.get`.

- Independent code review (subagent, read-only, checked against vendor source): no critical issue. Fixed: retry copies on the consumer transports now use publisher confirms; the start-up wait loop prints the real error (verified: "Socket error: could not connect to host" during an outage); `AmqpDsnTest` now builds from the real `services.yaml`/`messenger.yaml`; the inbox uses a plain DBAL transaction; `app:sim:sessions` exists in dev/test only; stale comments, the status labels and a test exception class. Smoke test after the fixes: 3 stops, 3/3 in each consumer.

## Known limitations / follow-ups
- See ADR-0015: at-least-once delivery, no ordering guarantee, single broker node and single relay (39 events/s here), exactly-once only for database side effects.
- Review follow-ups not done: one relay is a convention, not enforced (extra relays are safe but unordered); `processed_event` has no retention; concurrent first inserts of a new projection row can deadlock (retried, safe thanks to the inbox, but can exhaust 3 retries under heavy load); the simulated sender does not use `eventId` as a provider idempotency key; consumer retry routing is verified live, not by a broker test.
- `app:events:status` cannot tell pre-Task-018 sessions from lost events (it notes the difference).
- Deliberate leftover (not deleted, kept as a lab exhibit): `events_failed` (MySQL) holds message 135, the `ST-NOTIFY-DOWN-1` event of the retry lab (2026-12-14); `messenger:failed:show 135 --transport=events_failed -vv`. Replay only after "repairing" the station; removing it needs the owner's approval. On 2026-12-14 the notifications counter was 2 below analytics (4067 / 4069): 135 is one; the other was not identified (needs a read-only SQL check of `processed_event` by consumer). Measurements are single runs in a dev environment, not benchmarks.
- Increment B (meter-reading telemetry, worker scaling, prefetch with a native consumer, overload and backpressure) is a separate task with its own design.
