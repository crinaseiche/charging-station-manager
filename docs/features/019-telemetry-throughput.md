# Task 019 – Telemetry throughput: consumers, prefetch and backpressure (Task 018, increment B)

- **Status:** In progress. Implemented and measured 2026-12-14 on `feature/task-018-b-telemetry` (based on the A2–A4 branch), in review; the user's lab is pending.
- **Branch / commit:** `feature/task-018-b-telemetry`
- **Decisions:** [ADR-0016](../decisions/0016-telemetry-consumers-and-backpressure.md); builds on [ADR-0015](../decisions/0015-rabbitmq-with-outbox-relay.md)

## Requirements
Increment B of the Task 018 learning goals, separate from and independent of the event workflow (A):
- High-volume meter readings published straight to RabbitMQ (no outbox: no business write to protect).
- Throughput with several workers (competing consumers) and prefetch values; verify how Messenger consumes; compare with a native consumer where Messenger cannot use prefetch.
- Overload and backpressure: what the producer sees when the broker refuses work.
- Bottleneck analysis with measured numbers only. SQS stays a documented comparison.
- **Out of scope:** production telemetry ingestion, batching inserts, tuning MySQL, multi-node RabbitMQ.

## Implementation summary
- `MeterReadingReported` (`src/Message/Telemetry`) routed to transport `telemetry`: direct exchange `telemetry`, quorum queue `telemetry.meter-readings` with `x-max-length: 10000`, `x-overflow: reject-publish`, confirms; failures after 3 retries go to their own Doctrine queue `telemetry_failed` (never mixed with payments in `failed`).
- `MeterReadingStore` (`src/Telemetry`): one idempotent INSERT per reading (unique `reading_id`), validates the reading (invalid → `UnrecoverableMessageHandlingException`, no retries), table `meter_reading` (migration `Version20261214112619`). `TELEMETRY_SKIP_STORE=1` (experiment only) acknowledges without storing.
- Consumers sharing that store: `StoreMeterReadingHandler` (`messenger:consume telemetry`, `basic.get`) and `app:telemetry:consume-native` (`basic.consume`, `--prefetch`, `--idle`, `--queue`; reports stored and rejected separately, exits non-zero on rejections or on any broker error other than the idle timeout).
- `app:telemetry:publish --count` (confirmed publishes; nacks counted as "rejected"); `app:telemetry:bench --mechanism --workers --prefetch --count [--skip-store]` (publish, start worker processes, measure, stop them; refuses to run if the queue is not empty or another consumer took messages; stops early and prints worker errors if all workers exit); `app:events:measure telemetry`.
- Tests: `TelemetryTest` (store idempotency, invalid readings, skip switch, handler, publisher, option validation), `TelemetryBrokerTest` (group `amqp`: reject-publish nack, native consumer end to end, malformed message rejected, missing queue fails fast).

## Verification
2026-12-14, by the agent: `composer ci` green, 596 tests, 2213 assertions (after the code-review fixes; `amqp` group ran against the dev broker). All runs: `--env=prod` (no dev logging), 5000 readings, one WSL2 laptop, dev Docker stack running; single runs unless two values are given.

| Consumer | Stored in MySQL (readings/s) | Broker only, `--skip-store` (readings/s) |
|---|---|---|
| Messenger, 1 worker | 192, 150, 133, 144 | 370 |
| Messenger, 2 / 4 / 8 workers | 316 / 166, 562 / 272, 292 | 746 / 1417 / 2251 |
| Native, prefetch 1 | 244, 74 | 602 |
| Native, prefetch 10 / 50 | 98 / 97, 96, 360, 105 | 3542 / 6614 |
| Native, 2 workers prefetch 10 / 4 workers prefetch 50 | – / 239 | 4698 / – |

- Publisher (`app:telemetry:publish`, one confirm per message): 520–629 publishes/s, dropping to 186–200/s right after stored runs.
- Messenger consumption confirmed as `basic.get`: with 3 workers running, `rabbitmqctl list_consumers` is empty.
- Overload: 12 000 publishes into the 10 000-message queue with no consumer gave **10 001 confirmed, 1999 rejected** (nack → `TransportException`). The test pins it: a quorum queue with limit 2 accepts the 3rd message and rejects the 4th (refuses only once *over* the limit).
- After the review: a mistyped `--queue` now fails at once (`404 NOT_FOUND`, exit 1) instead of reporting "0 handled".
- After #18 was merged (PR #19 retargeted to `main`, CI green): QA migrated and `php-qa` rebuilt with ext-amqp; in QA 200 readings published and 200 stored by the native consumer. Dev regression: RabbitMQ stopped, 10 sessions completed, all 10 events reached both consumers after the restart.
- Pitfalls met: a forgotten `basic.get` worker silently took 2237 readings during a run (invisible to RabbitMQ) → the bench now checks the queue depth; `rabbitmqctl list_queues` showed 8839 for a queue holding 10 001 (metrics lag on quorum queues).

**Reading (bottleneck analysis):**
- Broker side: Messenger pays one round trip per message (`basic.get`), so one worker plateaus around 370/s and scales nearly linearly with workers. Prefetch removes that wait: one native process with prefetch 50 did ~6600/s.
- With storing, every variant drops to 74–562/s, far below its broker-only number: the per-reading MySQL write dominates (hypothesis: one autocommit INSERT = one log flush; not profiled). Prefetch stopped helping. Native vs Messenger with store is not settled: native ranged 96–360/s, and every native run below 110/s followed a slow publish (181–197/s instead of ~580), so the host was busy then; the clean runs gave native 360 vs Messenger 144. Not repeated enough to conclude. Next steps would be batching inserts per prefetch window or a cheaper commit policy; not done.
- The publisher slowing down after stored runs (it never touches MySQL) points to the shared VM being busy flushing; host metrics were not available to the agent, so this is a hypothesis.

## Known limitations / follow-ups
- Single runs on a laptop with visible noise; numbers show orders of magnitude and trends, not capacity. The `--skip-store` end condition is the queue's READY count, so up to workers × prefetch messages may still be in flight.
- The native consumer is an experiment: no retries, no failure transport, a bad message is rejected and logged. Production code stays on Messenger (ADR-0016). A transient MySQL error in the native consumer also rejects (loses) the reading.
- Bench timing polls every 50 ms: the sub-second broker-only runs (≈0.8–1.4 s) carry about ±5–7 % from that alone.
- No Compose services for telemetry: workers are started by `app:telemetry:bench` or by hand. QA and CI have the transport but no running telemetry workers.
