# Events, listeners and subscribers

## 1. The idea
An **event** says "something happened" (`PaymentSucceeded`). The **EventDispatcher** calls everything that registered interest, synchronously, in priority order. The code that dispatches does not know who listens: you add behaviour (an invoice, an audit line) without touching the payment code.

Laravel comparison: Symfony `EventDispatcher` ≈ `Event::dispatch()` + listeners; a Symfony **subscriber** ≈ an Event Subscriber class in Laravel; kernel events ≈ middleware stages; a Messenger message is closer to a queued Job/listener.

## 2. Events vs messages (a classic interview question)
| | Event (EventDispatcher) | Message (Messenger) |
|---|---|---|
| Runs | in the same PHP process, immediately | later, usually in a worker, via a transport |
| Failure | exception propagates to the dispatcher | retried, may go to a failure transport |
| Purpose | decouple reactions inside one request/transaction | do work asynchronously, survive restarts |
| Ours | `PaymentSucceeded`, `PaymentDeclined` | `ProcessPayment`, `FlagStaleSessions` |

Because our events are synchronous and dispatched **inside the payment transaction**, a listener that writes to the database is part of that commit: the invoice exists if and only if the payment succeeded.

## 3. Our events in the code
- `src/Event/PaymentSucceeded.php`, `PaymentDeclined.php`: small classes extending `Symfony\Contracts\EventDispatcher\Event` holding the `Payment`.
- Dispatched in `PaymentService::process()`.
- **Listener**: `src/EventListener/CreateInvoiceListener.php`: a class with one method marked `#[AsEventListener]`. The event class is read from the method's type hint. It is **idempotent**: it first looks for an existing invoice, and the unique `payment_id` is the final guard.
- **Subscriber**: `src/EventSubscriber/PaymentAuditSubscriber.php`: implements `EventSubscriberInterface::getSubscribedEvents()` and handles two events in one class (writes audit log lines).
- **Framework events**: `src/EventSubscriber/PaymentMessageFailureSubscriber.php` listens to Messenger's `WorkerMessageFailedEvent` (marks the payment failed when retries are used up). `src/EventListener/ApiExceptionListener.php` listens to `kernel.exception` to render problem+json.

Listener or subscriber? Both are registered automatically (autoconfiguration). A listener is the lightest way for one event; a subscriber keeps all events of one concern together and lets the class declare priorities.

## 4. Priorities and ordering
Higher priority runs first. Example from this project: Messenger's own `SendFailedMessageForRetryListener` has priority 100 and decides whether a failed message will be retried (`setForRetry()`); our subscriber at priority 0 runs after it and can read `willRetry()`. See it with:
```bash
docker compose --env-file .env.docker exec php php bin/console debug:event-dispatcher "Symfony\Component\Messenger\Event\WorkerMessageFailedEvent"
docker compose --env-file .env.docker exec php php bin/console debug:event-dispatcher App\\Event\\PaymentSucceeded
```
`$event->stopPropagation()` (events extending `Event`) stops later listeners.

## 5. Rules of thumb
- Name events in the past tense; keep them small and immutable.
- Listeners must be fast and safe to run twice; do slow work through a message.
- Do not hide essential business steps in listeners if the flow becomes impossible to follow; we use it for invoicing (a reaction), not for charging (the main step).
- A listener exception breaks the dispatcher's caller: inside a transaction that rolls the payment back (good for the invoice, risky for a nice-to-have like an e-mail: send those asynchronously).
- A subscriber's own failure must not break infrastructure code: `PaymentMessageFailureSubscriber` catches everything and logs, because it runs inside the worker's failure handling.

## 6. Tests
`tests/Service/PaymentServiceTest.php`: `testTheInvoiceListenerIsIdempotent` dispatches the event twice and expects one invoice; `testProcessingTheSamePaymentAgainChangesNothing`; `testWhenAllRetriesAreUsedUpThePaymentFailsAndCanBeRetriedLater` calls the subscriber directly (Messenger's own retry listener would re-queue hand-made events).

## 7. Interview questions
- **Listener vs subscriber?** One method per registration vs a class that declares its events; same dispatcher.
- **Are events asynchronous?** No. Use Messenger for async work.
- **How do you debug the order of listeners?** `debug:event-dispatcher`, priorities, the profiler's Events panel.
- **What is `kernel.terminate`?** Fired after the response is sent; useful for cheap post-response work in PHP-FPM.
- **When would you NOT use an event?** When the reaction is part of the core transaction and must be explicit and testable; call a service.
- **How do you make a listener idempotent?** Check state first, rely on unique constraints, and treat duplicates as success.
