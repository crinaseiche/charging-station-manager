# Task 005 – Asynchronous Payments and Invoices

- **Status:** Implemented and verified locally by the agent; part of the overnight pull request.
- **Branch / commit:** `feature/task-005-payments-security-scheduling`
- **Decisions:** [ADR-0010](../decisions/0010-asynchronous-payments-with-messenger.md), builds on [ADR-0009](../decisions/0009-charging-sessions.md)

## Requirements
Start a payment asynchronously when a session is completed; simulated provider; MySQL (Doctrine) transport; dedicated worker container; reliable dispatch, transaction consistency, retries with backoff, failure transport, idempotency, no duplicate payments; payment status in web UI and REST API; deterministic success, temporary and permanent failure; document queue inspection and worker operation. Plus a payment event, listeners/subscribers and a minimal invoice (no PDF), never duplicated.

## Implementation summary
- `Payment` and `Invoice` entities (unique `session_id`, `idempotency_key`, `payment_id`, `number`), migration `Version20261129233744` (also creates `messenger_messages`).
- `ProcessPayment` message, `ProcessPaymentHandler`, `PaymentService` (request, process, markFailed), `PaymentProvider` + `SimulatedPaymentProvider`.
- Events: `PaymentSucceeded`, `PaymentDeclined`; `CreateInvoiceListener`, `PaymentAuditSubscriber`, `PaymentMessageFailureSubscriber`.
- `SessionService::stop()` creates the payment and the message in the stopping transaction.
- API: `GET /api/v1/sessions/{id}/payment` (status, attempts, reference, failure reason, invoice). Web: payment panel on the session page, auto-refresh while pending.
- `compose.yaml` service `worker`; `messenger.yaml` retry strategy; `in-memory://` transport in tests.

## Verification
Agent-verified locally in Docker (2026-11-30):
- `composer ci`: PHPStan level 8, **165 tests / 687 assertions** (146 before). New tests cover: payment and exactly one queued message per stopped session, no payment for a free session, rollback of payment and message together, success + invoice, repeated processing (no second charge or invoice), idempotent invoice listener, temporary failures and retry counter, decline, retries exhausted then failure subscriber then successful replay, scenarios by serial, API payment endpoint, web payment panel.
- Real worker, MySQL queue, dev database (via Nginx): station serials normal / `PAY-FLAKY` / `PAY-DECLINE` / `PAY-DOWN` gave succeeded (1 attempt), succeeded (3 attempts), declined, failed (4 attempts, message in `failed`). `messenger:failed:retry` then succeeded on attempt 5 with an invoice. Worker log showed retry delays of about 1 s, 2 s, 4 s and the move to the failure transport.
- Stopping the worker left the message in `async` (count 1); after `start worker` it was handled.
- The smoke test left synthetic stations and sessions ("Smoke ...") in the dev database; nothing else was changed.
- Not verified: the pages in a browser; several workers in parallel.

## Known limitations / follow-ups
- Provider call under a row lock (ADR-0010). No payment UI list or manual retry button (use `messenger:failed:retry`).
- Operations guide: [docs/learning/messenger-and-payments.md](../learning/messenger-and-payments.md).
