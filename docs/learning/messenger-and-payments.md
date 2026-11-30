# Messenger, queues, workers, retries and idempotency

How our payments work, why they are built this way, and how to operate them. Read [ADR-0010](../decisions/0010-asynchronous-payments-with-messenger.md) for the decision record.

## 1. The idea in plain English
Stopping a charging session must be fast and must not depend on a payment provider. So the request only **writes down** "this session must be paid" and returns. A separate process, the **worker**, picks the job up later, talks to the provider, and retries when the provider is flaky.

The building blocks (Symfony Messenger):
- **Message**: a small data object describing the job. Ours: `App\Message\ProcessPayment` (just the payment id).
- **Handler**: the code that does the job. Ours: `App\MessageHandler\ProcessPaymentHandler` (`#[AsMessageHandler]`), which calls `App\Service\PaymentService::process()`.
- **Bus**: `MessageBusInterface::dispatch()` hands a message to the handlers (or to a transport).
- **Transport**: where messages wait. Ours: the MySQL table `messenger_messages` (`doctrine://default`, queue `payments`), plus the queue `failed` for messages that gave up. Routing (`config/packages/messenger.yaml`) says `ProcessPayment` goes to `async`.
- **Worker**: `php bin/console messenger:consume async`, a long-running process that takes messages from the transport and calls handlers. In Docker it is the `worker` service in `compose.yaml`.

Laravel comparison: message ≈ a queued Job's payload, handler ≈ `handle()`, transport ≈ queue connection (`database` driver), worker ≈ `php artisan queue:work`, failure transport ≈ `failed_jobs` table, `messenger:failed:retry` ≈ `queue:retry`. Difference: in Symfony the message and handler are separate classes, and one message can have several handlers.

## 2. Our flow, step by step
1. `SessionService::stop()` runs one **database transaction** (`Transactions::run`) that: completes the session, inserts the `payment` row (status `pending`) and calls `PaymentService::request()`, which dispatches `ProcessPayment(paymentId)`.
2. The Doctrine transport inserts the message row with the **same DB connection**, so it is part of the same transaction. Commit = session + payment + message all exist. Rollback = none exists. This is a *transactional outbox* without an extra table.
3. The worker receives the message and calls `PaymentService::process($id)`:
   - lock the payment row (`PESSIMISTIC_WRITE`, `SELECT ... FOR UPDATE`);
   - if the payment is already `succeeded` or `declined`, do nothing (idempotency);
   - count the attempt, call `PaymentProvider::charge()` with the idempotency key `session-<id>`;
   - success: `markSucceeded`, dispatch the Symfony event `PaymentSucceeded`; `CreateInvoiceListener` creates the invoice in the same transaction;
   - declined: `markDeclined`, dispatch `PaymentDeclined`, no exception (a business result);
   - temporary failure: save the attempt, **commit**, then re-throw so Messenger retries.
4. Messenger retries after 1 s, 2 s, 4 s (`retry_strategy`). After the 3rd retry (4 attempts), `PaymentMessageFailureSubscriber` marks the payment `failed` and Messenger moves the message to the `failed` transport.
5. An operator replays it with `messenger:failed:retry`.

## 3. Why these choices (and the trade-offs)
- **Doctrine transport, not Redis/RabbitMQ:** one less moving part, and the shared connection gives transactional dispatch. Cost: polling the database, lower throughput.
- **Dispatch inside the transaction:** avoids "committed but message lost". Dispatching *after* commit can lose the message if the process dies in between; dispatching *before* commit with an external broker can run the job before the data exists.
- **Message carries only the id:** the handler loads current data; a delayed or repeated message never uses stale state.
- **At-least-once delivery:** Messenger can deliver a message twice (worker killed after the handler finished, before the acknowledgement). So the **handler must be idempotent**. We have three layers: DB unique constraints (`payment.session_id`, `payment.idempotency_key`, `invoice.payment_id`), a status check under a row lock, and the provider idempotency key.
- **Retry only temporary errors:** `TemporaryPaymentException` is re-thrown, `PaymentDeclinedException` is handled. Retrying a decline would be wrong and wasteful.
- **Where the production guard lives:** `SimulatedPaymentProvider::charge()` refuses in `prod`, not the constructor. A throwing constructor made the whole container graph fail (every session endpoint returned 500 in prod); the guard must sit at the dangerous action. See [Task 011](../features/011-ultrareview-fixes.md).
- **Known weak spot:** the provider call happens while the row is locked. Fine for a simulation; with a real provider, mark the payment "processing", commit, call the provider with the idempotency key, then record the result.

## 4. Simulating outcomes (deterministic)
`SimulatedPaymentProvider` looks at the **serial number of the station**:

| Serial contains | Result | Expected payment |
|---|---|---|
| anything else | success on attempt 1 | `succeeded`, 1 attempt, invoice |
| `PAY-FLAKY` | temporary failure on attempts 1 and 2 | `succeeded` after 3 attempts (about 3 s) |
| `PAY-DECLINE` | permanent decline | `declined`, 1 attempt, no invoice |
| `PAY-DOWN` | temporary failure on attempts 1-4 | `failed` after about 7 s, message in `failed`; `failed:retry` makes attempt 5 succeed |

Create a station with such a serial (for example `ST-PAY-FLAKY-001`), start and stop a session with a non-zero energy, then open the session page (it refreshes while pending).

## 5. Operating it (commands you can run)
All commands run from the project folder; see the README for the `.env.docker` convention.

```bash
# Start / stop / restart the worker (messages wait safely in MySQL while it is stopped)
docker compose --env-file .env.docker up -d worker
docker compose --env-file .env.docker stop worker
docker compose --env-file .env.docker start worker
docker compose --env-file .env.docker restart worker      # e.g. after changing PHP code

# Logs: every received, handled, retried and rejected message
docker compose --env-file .env.docker logs -f worker

# Queue sizes: async = waiting for the worker, failed = gave up
docker compose --env-file .env.docker exec php php bin/console messenger:stats

# Failed messages: list, inspect one, replay all (or one id), delete one
docker compose --env-file .env.docker exec php php bin/console messenger:failed:show
docker compose --env-file .env.docker exec php php bin/console messenger:failed:show 10 -vv
docker compose --env-file .env.docker exec php php bin/console messenger:failed:retry --force
docker compose --env-file .env.docker exec php php bin/console messenger:failed:remove 10   # destructive: ask first

# Ask all workers to stop after their current message (e.g. before a deployment)
docker compose --env-file .env.docker exec php php bin/console messenger:stop-workers

# Handle exactly one message in the foreground (debugging)
docker compose --env-file .env.docker exec php php bin/console messenger:consume async --limit=1 -vv
```
Real output from our `PAY-DOWN` test: the worker log showed `Sending for retry #1 using 1050 ms delay`, `#2 ... 1834 ms`, `#3 ... 4153 ms` (delays grow ×2 with a small random jitter), then `Removing from transport after 3 retries` and `Rejected message ... will be sent to the failure transport`. `messenger:stats` then showed `failed 1`; after `failed:retry --force` it showed `failed 0` and the payment was `succeeded` with 5 attempts.

**A real incident from this project (and how to recognise it):** while the dev stack was running, a cache rebuild (`composer ci` / a migration / `cache:clear`) replaced the compiled container directory `var/cache/dev/Container...` under a running worker. The next time the worker needed a lazily loaded service it crashed with `Warning: require(/var/www/html/var/cache/dev/Container.../getConsole_ErrorListenerService.php): Failed to open stream`. `restart: unless-stopped` brought it back within seconds and no message was lost (an unacknowledged message is redelivered). Remedy and rule: **after `cache:clear`, a deployment or a code change, restart the worker and the scheduler** (`docker compose --env-file .env.docker restart worker scheduler`); in production send `messenger:stop-workers` before or during a deployment so every worker exits after its current message and the supervisor starts it with the new code.

Why the worker has `--time-limit=3600 --memory-limit=128M` and `restart: unless-stopped`: PHP processes that run for days leak memory and keep old code in memory. The worker exits on purpose and Docker starts a fresh one. Code changes need `restart worker`.

## 6. Where to look in the code
- Dispatch inside the transaction: `src/Service/SessionService.php` (`stop`), `src/Service/PaymentService.php` (`request`), `src/Service/Transactions.php`.
- Idempotency and retries: `PaymentService::process`, `PaymentService::markFailed`, `src/Entity/Payment.php` (unique constraints).
- Failure handling: `src/EventSubscriber/PaymentMessageFailureSubscriber.php`.
- Config: `config/packages/messenger.yaml` (transports, retry, routing, test transport), `compose.yaml` (`worker`).
- Tests: `tests/Service/PaymentServiceTest.php` (all scenarios), `tests/Api/V1/SessionApiTest.php` (API), `tests/Controller/SessionControllerTest.php` (web).

## 7. Common mistakes
- Dispatching before the data is committed (the worker cannot find the row).
- Putting the whole entity in the message (stale data, serialization problems). Send ids.
- A non-idempotent handler (double charge on redelivery).
- Retrying errors that can never succeed (declines, validation errors); use `UnrecoverableMessageHandlingException` or handle them.
- Forgetting that the worker runs old code until restarted.
- Using `wrapInTransaction` for expected business errors: it closes the EntityManager (see [transactions-and-locking.md](transactions-and-locking.md)).
- In tests, forgetting that `in-memory://` is emptied after every HTTP request (`kernel.reset`); our tests hand the message to the handler by id.

## 8. Interview questions
- **Why a queue for payments?** The request should not wait for, or fail because of, a slow external system; retries and backpressure come from the queue.
- **At-least-once vs exactly-once?** Brokers give at-least-once; "exactly once" is achieved by an idempotent handler plus unique constraints and idempotency keys.
- **How do you avoid losing the message when the DB commit and the dispatch are two actions?** Write the message in the same transaction (outbox / Doctrine transport on the same connection), or use a separate outbox table and a relay.
- **What happens when the worker crashes mid-message?** The message is redelivered after the visibility timeout (`redeliver_timeout`); idempotency makes that safe.
- **Retry strategy?** Exponential backoff with jitter, a maximum, then a failure transport with a manual replay; alert on the failure queue size.
- **Sync vs async handlers?** Route to `sync://` in tests/dev or when the result is needed immediately.
- **How do you scale workers?** More `worker` replicas; the row lock and unique keys keep them safe.
- **Event vs message?** An event (EventDispatcher) is in-process and synchronous (our `PaymentSucceeded` listener); a message goes through a transport and may run elsewhere, later.
