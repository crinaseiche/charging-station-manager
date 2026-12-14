# RabbitMQ and event-driven reliability (Task 018)

Hands-on guide, built up slice by slice. Design and the "why": [Task 018](../features/018-rabbitmq-event-workflow.md), [ADR-0015](../decisions/0015-rabbitmq-with-outbox-relay.md). Today's MySQL-backed messaging: [messenger-and-payments.md](messenger-and-payments.md).

## Vocabulary (short)
- **Message:** a small object describing work to do (a *command*, e.g. `ProcessPayment`) or a fact that happened (an *event*, e.g. `SessionCompleted`).
- **Producer / consumer:** the program that sends a message, and the program that receives and processes it. These are roles: the relay consumes from MySQL and produces to RabbitMQ.
- **Message broker:** a server whose only job is to receive, store and hand out messages (RabbitMQ; the AWS counterparts are SQS and SNS).
- **Exchange:** RabbitMQ's sorting desk. Producers always publish to an exchange; it stores nothing and copies each message to the matching queues. Types:
  - *fanout*: every bound queue gets a copy;
  - *direct*: the binding key must equal the routing key;
  - *topic*: like direct, with wildcards `*` (one word) and `#` (zero or more words).
- **Queue:** a mailbox that stores messages until a consumer acknowledges them.
- **Binding:** a rule "queue Q wants messages from exchange E with key K".
- **Routing key:** the label on a message (`session.completed`), compared with the bindings.
- **Publisher confirm:** the broker tells the producer "I stored it".
- **Consumer acknowledgement (ack):** the consumer tells the broker "I processed it, delete it". An unacked message is given out again if the consumer's connection dies.
- **Dual write:** one action saved to two systems without a shared transaction. A crash in between loses an event or creates a ghost one. The fix here is the **outbox** (the event is saved in MySQL in the same transaction) plus the **relay** (which copies it to RabbitMQ later and can retry).
- **Idempotent consumer:** processing the same message twice has the same effect as once (here: the stable `eventId` plus a `processed_event` row in the same transaction).

## Lab A1: explore RabbitMQ by hand
Prerequisite: `docker compose --env-file .env.docker up -d --wait rabbitmq`, then open `http://localhost:15672` and log in with `RABBITMQ_DEFAULT_USER` / `RABBITMQ_DEFAULT_PASS` from your `.env.docker`. Nothing in the application uses the broker yet, so everything you see is what you create.

1. **Overview.** Read the Overview page (node `rabbit@rabbitmq`, version, the listening ports 5672 and 15672), then the **Exchanges** tab. The `amq.*` exchanges and the nameless "(AMQP default)" exchange are built in. The default exchange is a direct exchange that every queue is bound to automatically, with its own name as the key.
2. **Queue, publish, get.** Create a classic durable queue `demo`. On its page, **Publish message** with payload `{"sessionId": 42}`; this goes through the default exchange. Observe *Ready: 1*. Then **Get messages**:
   - with *Nack message requeue true*, the message stays in the queue and is marked `redelivered`;
   - with *Automatic ack*, it is removed.
   This is ack vs no ack, by hand.
3. **Topic exchange, two queues.**
   - Create the exchange `demo.events` (type `topic`) and the queues `demo.analytics` and `demo.notifications`.
   - Bind both from `demo.events` with key `session.completed`.
   - Publish once on the exchange page with that key.
   Observe: each queue has 1 message. One publish gives one copy per bound queue (publish/subscribe).
4. **Unroutable.** Publish with key `session.started`. Observe: no queue grows, and the UI shows that the message was published but not routed. RabbitMQ dropped it silently. Task 018 adds an alternate exchange so this becomes visible.
5. **Wildcard.** Add a binding `session.*` to `demo.analytics` and publish `session.started` again. Observe: only `demo.analytics` receives it.
6. **What survives a restart.**
   - Publish one message with *Delivery mode 2 (persistent)* and one with *1 (non-persistent)* into the durable queue `demo`.
   - Run `docker compose --env-file .env.docker restart rabbitmq`.
   Observe: the queue and the persistent message survive, and the non-persistent one is gone. Durability needs both a durable queue **and** persistent messages. Symfony publishes persistent messages by default.
   - The `demo.*` messages from exercises 3–5 also survived. A get with *Nack message requeue true* shows `delivery_mode: 2` under Properties: they were persistent.
   - Queue "Durable: true" is about the queue, not its messages. Check the message property instead of trusting a default.
7. **Clean up.** Delete the `demo*` queues and the `demo.events` exchange.

## What was built (A2–A4)
```
stop() ── one MySQL transaction ── session=completed, payment, ProcessPayment (queue payments),
                                   SessionCompleted{eventId} (queue outbox)          ─ COMMIT
relay (1)  : outbox ─► publish + confirm ─► charging.events (topic) ─ session.completed ─┬► analytics.session-completed
                                            no match ─► charging.unroutable ─► unroutable  └► notifications.session-completed
events-analytics     : queue ─► inbox + station_daily_energy (1 tx) ─► ack
events-notifications : queue ─► inbox + notification_log      (1 tx) ─► ack
failure: retry 1 s/2 s/4 s back to the SAME queue ─► events_failed (MySQL) ─► messenger:failed:retry

telemetry (B, Task 019, no outbox): publish + confirm ─► telemetry (direct) ─ meter.reading ─► telemetry.meter-readings
   (quorum, max 10 000, reject-publish = nack when full) ─► Messenger (basic.get) or native (basic.consume + prefetch)
   ─► meter_reading (unique reading_id) ; failures ─► telemetry_failed (MySQL)
```
| Concern | RabbitMQ (native) | Symfony Messenger | This project |
|---|---|---|---|
| Event saved with the business data | – | Doctrine transport on the same connection | dispatch inside `stop()` |
| Fan-out, routing | exchange, bindings, alternate exchange | declares them (`setup-transports`, auto_setup) | topology in `messenger.yaml` |
| "Stored" signal | publisher confirms | `confirm_timeout` (throws on nack/timeout) | relay retries ~15 min, then `failed` |
| Redelivery after a crash | unacked message requeued when the connection closes | rejects a *redelivered* message into its retry path | – |
| Retries, dead letters | TTL + dead-letter mechanism | delay queues, retry strategy, failure transport | policies per transport |
| Duplicates | none | none | `eventId` + `processed_event` inbox |

Commands: `app:sim:sessions --count=N [--serial=...]` (load), `app:events:status` (counters), `app:events:measure <relay|analytics|notifications> --count=N` (events/s), `messenger:failed:show|retry --transport=events_failed`.

## Lab A2–A4: the event workflow
Start everything: `docker compose --env-file .env.docker up -d --wait relay events-analytics events-notifications`. All commands below are `docker compose --env-file .env.docker ...`.
1. **Topology.** UI → Exchanges: `charging.events` (topic, *Features: D, AE*), `charging.unroutable` (fanout). Queues: the two `*.session-completed` queues and `unroutable`, type *quorum*. Open `charging.events` → Bindings. *Why:* the relay declared all of it before its first publish, so no event can arrive before its queue exists.
2. **Happy path.** `exec php php bin/console app:sim:sessions --count=5`, then `exec php php bin/console app:events:status`. Observe outbox 0, analytics +5, notifications +5. In the browser, a stopped session does the same.
3. **Outbox under a broker outage.** `stop rabbitmq`; run step 2 with `--count=20`; `app:events:status` shows *20 waiting in the outbox*; `logs --tail=5 relay` shows "Sending for retry #n". `start rabbitmq`; within a minute the outbox is 0 and each consumer has +20. *Why:* the event is a MySQL row until RabbitMQ confirms it; nothing is lost, only delayed.
4. **Unroutable.** UI → `charging.events` → Publish message, routing key `session.started`. Observe: `unroutable` has 1 message, nothing else changed. Purge it afterwards.
5. **Duplicate.** `stop events-analytics events-notifications`; one `app:sim:sessions --count=1`; in the UI, *Get messages* on `analytics.session-completed` (Nack, requeue true), copy the payload, and publish it again on `charging.events` with key `session.completed`, property `content_type=application/json` and header `type=App\Message\Event\SessionCompleted`. `start` both; the logs show "added" then "duplicate skipped" and the counters grow by 1, not 2.
6. **Crash mid-message.** `app:sim:sessions --count=1 --serial=ST-NOTIFY-SLOW-1` (20 s handler); while the UI shows *Unacked 1*, `kill events-notifications`. Observe: back to *Ready 1*. `start events-notifications`: the log shows "Redelivered message ... rejected and trigger the retry logic", then one receipt.
7. **Retries and the dead-letter queue.** `--serial=ST-NOTIFY-FLAKY-1`: two failures, then a receipt (logs: retry #1, #2). `--serial=ST-NOTIFY-DOWN-1`: 4 attempts, then `exec php php bin/console messenger:failed:show --transport=events_failed` lists it with its error. Repair the station in the browser (`/stations/{id}/edit`, rename to `ST-FIXED-1`), then `messenger:failed:retry <id> --transport=events_failed --force`: one receipt, analytics unchanged.
8. **Throughput (A4).** `stop relay events-analytics events-notifications`; `app:sim:sessions --count=2000`; run `app:events:measure relay --count=2000` in one terminal and `start relay` in another. Then the same for `analytics` with one consumer, and with `up -d --scale events-analytics=3` (competing consumers: each message goes to one of them). Results: [Task 018](../features/018-rabbitmq-event-workflow.md#verification).

## Lab B: telemetry throughput and backpressure (Task 019)
New terms: **prefetch** (how many unacknowledged messages the broker pushes to one consumer ahead of time), **competing consumers** (several workers on one queue, each message goes to one of them), **backpressure** (the system telling a producer to slow down instead of buffering without limit). Run with `--env=prod`; results in the [feature doc](../features/019-telemetry-throughput.md).
1. `app:telemetry:bench --mechanism=messenger --workers=1 --skip-store`, then `--workers=4`: broker-only throughput scales with workers because each `basic.get` waits for one round trip.
2. `--mechanism=native --prefetch=1`, then `--prefetch=50`: same single process, an order of magnitude faster. While it runs, Management UI → Queues → `telemetry.meter-readings`: *Consumers* is 1 and *Unacked* ≈ the prefetch; with Messenger *Consumers* stays 0.
3. Repeat 1–2 without `--skip-store`: everything collapses to a few hundred/s. The bottleneck moved to MySQL (one commit per reading).
4. Backpressure: `app:telemetry:publish --count=12000` with no worker: about 2000 "rejected" (broker nacks). UI: the queue stops at 10 001. Then `rabbitmqctl purge_queue telemetry.meter-readings`.

## Behaviour worth knowing (verified here)
- Symfony's AMQP receiver polls with `basic.get`; no prefetch, one round trip per message (increment B looks at this).
- A message redelivered after a crash is *not* processed straight away: Symfony rejects it into the retry path, so a message that keeps crashing workers ends in `events_failed` instead of looping.
- Every retry delay creates a temporary queue `delay_<exchange>_<queue>_<ms>_retry` (with jitter, many of them); they expire on their own.
- The relay serializes the `TransportNamesStamp` into a message header; harmless, visible in the UI.
- `events_failed` is a MySQL queue because the AMQP receiver cannot list messages (`failed:show` would be blind).
- A Messenger worker is invisible in `list_consumers`; a forgotten one silently steals messages from an experiment.
- A quorum queue with `x-max-length` + `reject-publish` accepts one message past the limit, then nacks; `list_queues` counts can lag a few seconds.

## SQS/SNS equivalent (comparison only)
| Here (RabbitMQ) | AWS |
|---|---|
| topic exchange + bindings | SNS topic + one SQS queue per consumer, subscription *filter policies* |
| ack / unacked requeue on disconnect | `DeleteMessage` / *visibility timeout* expiry |
| retries via delay queues, `events_failed` | `maxReceiveCount` redrive policy → DLQ, DLQ redrive |
| alternate exchange | none needed: SNS without a matching subscription just drops (monitor `NumberOfNotificationsFilteredOut`) |
| publisher confirms | the `SendMessage`/`Publish` HTTP response |
| inbox for duplicates | still needed (standard queues are at-least-once; FIFO dedups only within 5 min per `MessageDeduplicationId`) |
| prefetch window (`basic.qos`) | up to 10 messages per `ReceiveMessage`; no push |
| `x-max-length` + reject-publish (nack) | no length limit: SQS buffers (up to 14 days); backpressure is the consumer-lag alarm, not a refusal |
| ordering: none | FIFO queues + `MessageGroupId` (lower throughput) |
| outbox + relay | still needed: the dual write is the same problem |
Symfony: `symfony/amazon-sqs-messenger` (long polling, batches of up to 10 per `ReceiveMessage`).
