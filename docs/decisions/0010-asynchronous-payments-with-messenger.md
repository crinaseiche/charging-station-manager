# ADR-0010: Asynchronous payments with Symfony Messenger

- **Status:** Accepted (supersedes [ADR-0005](0005-ignore-messenger-table-in-schema-diff.md))
- **Date:** 2026-11-30
- **Task:** [005](../features/005-asynchronous-payments.md)

## Context
Completing a session must not wait for a payment provider, and a provider failure must not lose or duplicate a payment. We need a queue, retries, a place for messages that keep failing, and exactly one payment and invoice per session.

## Decision
- **Transport:** the MySQL-backed Doctrine transport (`messenger_messages`, queue `payments`), failure transport `failed` (same table). No Redis/RabbitMQ: the database is already there and gives transactional behaviour. The `schema_filter` of ADR-0005 is removed and a migration creates the table.
- **Reliable dispatch:** `SessionService::stop()` completes the session, inserts the `payment` row and dispatches `ProcessPayment` inside one transaction. The Doctrine transport writes with the same connection, so either all three commit or none (a transactional outbox without extra tables). The message carries only the payment id.
- **Idempotency (three layers):** unique `session_id` and `idempotency_key` on `payment` (no duplicate payment); `PaymentService::process()` locks the row (`FOR UPDATE`) and skips final payments (a repeated message is harmless); the provider gets the same idempotency key on every attempt. `invoice.payment_id` is unique and the listener checks first (no duplicate invoice).
- **Retries:** temporary failure = `TemporaryPaymentException`: the attempt is saved, the transaction commits, then the exception is re-thrown so Messenger retries (1 s, 2 s, 4 s, 3 retries). When retries are used up, `PaymentMessageFailureSubscriber` marks the payment `failed` and Messenger moves the message to `failed`; an operator replays it with `messenger:failed:retry`. A decline is a business result: status `declined`, no retry, no exception.
- **Events:** `PaymentSucceeded` / `PaymentDeclined` are dispatched inside the transaction. `CreateInvoiceListener` (attribute listener) issues the invoice in the same commit; `PaymentAuditSubscriber` (subscriber) logs outcomes.
- **Simulation:** `SimulatedPaymentProvider` is deterministic and driven by the station serial (`PAY-FLAKY`, `PAY-DECLINE`, `PAY-DOWN`); the real provider would implement `PaymentProvider`.
- **Worker:** a `worker` Compose service (same image, `messenger:consume async`, time and memory limits, `restart: unless-stopped`). Tests use the `in-memory://` transport.

## Consequences
- The provider is called while the payment row is locked: fine for a simulation, but a real provider call should happen outside the lock using its idempotency key.
- Delivery is at-least-once; correctness relies on the idempotency layers above.
- One worker consumes everything; more workers can be added safely thanks to the row lock.
- A session that cost 0 has no payment.

## Alternatives considered
- Redis or RabbitMQ transport: more infrastructure, loses the shared transaction.
- Dispatch after commit: can lose the message if the process dies between commit and dispatch.
- Handling the payment synchronously in the stop request: slow and fragile.
