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

*Planned (A2–A4): the outbox and relay with publisher confirms; consumers, idempotency, retries and the dead-letter queue; load and scaling measurements; the SQS/SNS comparison.*
