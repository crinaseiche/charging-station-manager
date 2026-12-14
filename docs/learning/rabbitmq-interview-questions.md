# RabbitMQ and event-driven design: interview questions (Tasks 018, 019)

Short answers grounded in what this project built and measured. Details: [guide](rabbitmq-and-event-driven.md), [ADR-0015](../decisions/0015-rabbitmq-with-outbox-relay.md), [ADR-0016](../decisions/0016-telemetry-consumers-and-backpressure.md), [Task 019 results](../features/019-telemetry-throughput.md).

**1. What is the dual-write problem and how did you solve it?**
Saving to MySQL and publishing to a broker are two systems without a shared transaction; a crash between them leaves one without the other. We write the event into an outbox table in the same MySQL transaction as the session and payment (`SessionService::stop()`), and a relay publishes it afterwards. A rollback removes the event with the data.

**2. Why not publish to RabbitMQ after the commit?**
The process can die between commit and publish: the session is completed but no consumer ever hears of it. The outbox turns that into "published later" instead of "never".

**3. What delivery guarantee do you get end to end?**
At-least-once. The relay can publish twice (crash after the confirm, before deleting the outbox row), and consumers can see redeliveries. Each consumer records `eventId` in an inbox table (`processed_event`) in the same transaction as its side effect, so database effects happen once. External side effects (e-mail) would need the provider's idempotency key.

**4. Publisher confirms vs consumer acks?**
A confirm is the broker telling the *producer* "stored" (or nack: refused). An ack is the *consumer* telling the broker "processed, delete it". The relay deletes its outbox row only after a confirm; a consumer acks only after its transaction committed.

**5. What happens if RabbitMQ is down?**
Measured: events pile up in the outbox, the relay retries with backoff (about 15 min budget), and after the broker returns all 20 of 20 events arrived in both queues. Payments are unaffected because they never touch RabbitMQ.

**6. How do you route one event to several consumers?**
A topic exchange `charging.events` with one quorum queue per consumer, both bound to `session.completed`. Each consumer has its own queue, retries and failure handling, so a failing notifications service does not block analytics.

**7. What happens to a message no queue is bound for?**
Normally it is dropped and still confirmed. We set an alternate exchange (`charging.unroutable`) so it lands in a visible `unroutable` queue instead.

**8. How do retries work, and why no native dead-letter exchange?**
Messenger republishes a failed message to a delay queue that dead-letters it back to the *same* queue after 1 s, 2 s and 4 s, then moves it to `events_failed` for `messenger:failed:retry`. Messenger nacks the original on every attempt, so a native DLX on the main queue would collect a copy per attempt.

**9. Ordering?**
Not guaranteed: retries, outages and parallel consumers reorder events. The projection uses increments that do not depend on order. Strict ordering would need a single consumer per key (or SQS FIFO with `MessageGroupId`) at a throughput cost.

**10. Why quorum queues?**
They are replicated, durable and the RabbitMQ 4 default for important data. Observed difference: with `x-max-length` and `reject-publish`, a quorum queue accepts one message past the limit before refusing.

**11. What is prefetch and why did it matter here?**
The number of unacknowledged messages the broker pushes to a consumer in advance. Symfony's AMQP receiver polls with `basic.get` (one round trip per message, no prefetch): about 370 messages/s per worker, broker side. A native `basic.consume` consumer with prefetch 50 handled about 6600/s in one process.

**12. So should you replace Messenger's consumer?**
No. With storing in MySQL every variant fell to 74–562 readings/s: the per-message database write was the bottleneck, not the broker. Fix the bottleneck first (batch inserts), and keep Messenger's retries, failure transport and signal handling.

**13. How do you scale consumers?**
Competing consumers: several workers on one queue, each message to one of them. Broker-only Messenger throughput went from 370 to 2251/s with 8 workers. Shared database rows limit that: analytics went only from 96 to 170 events/s with 3 workers (all update the same daily row; hypothesis, not profiled), notifications from 115 to 286.

**14. How does a producer learn the system is overloaded?**
Backpressure: the telemetry queue is capped (`x-max-length: 10000`, `x-overflow: reject-publish`). Publishing 12 000 with no consumer gave 10 001 confirms and 1999 nacks, which the producer sees as exceptions. Alternative `drop-head` silently discards the oldest data.

**15. What happens if a consumer crashes mid-message?**
Its database transaction rolls back, the unacked message returns to the queue when the connection closes (observed: Unacked 1 → Ready 1). Symfony rejects a *redelivered* message into its retry path, so a message that keeps crashing workers ends in `events_failed` instead of looping.

**16. How would this map to AWS?**
SNS topic with one SQS queue per consumer (filter policies instead of bindings), visibility timeout instead of unacked redelivery, redrive policy to a DLQ instead of `events_failed`. The outbox and the inbox are still needed; SQS has no backpressure refusal, so you alarm on queue age instead.

**17. What were the biggest pitfalls you hit?**
Messenger workers are invisible to `rabbitmqctl list_consumers` (they poll), so a forgotten worker silently consumed benchmark messages. `setup-transports` without arguments created a Doctrine table before migrations ran. The RabbitMQ `guest` user cannot log in over the network (CI needed its own user).
