# Task 018 slice A2, step 1 – Connect Symfony Messenger to RabbitMQ: Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The PHP containers can publish to RabbitMQ through a new Messenger transport `events` (topic exchange `charging.events`). Nothing is routed to it yet, and the existing Doctrine transports are untouched.

**Architecture:** Three layers. `ext-amqp` (C extension, AMQP protocol) in the PHP image; `symfony/amqp-messenger` (Messenger transport adapter); a transport `events` whose DSN is built in `messenger.yaml` from separate env vars with `urlencode`, so credentials with special characters are safe. Compose passes the broker credentials from `.env.docker`, the same pattern as `DATABASE_URL`. In the test environment, `events` is `in-memory://`.

**Tech Stack:** PHP 8.5 + PECL `amqp` (version pinned at build), `symfony/amqp-messenger` 7.4.*, RabbitMQ 4.4.

**Spec:** [Task 018 feature doc](../../features/018-rabbitmq-event-workflow.md), [ADR-0015](../../decisions/0015-rabbitmq-with-outbox-relay.md), A1 plan for the broker service.

## Global Constraints
- Only one new Composer package: `symfony/amqp-messenger` 7.4.*. One new extension: `amqp`.
- No credential values in committed files except the existing synthetic placeholders. `.env.docker` is never read or edited by the agent.
- The `async` (payments) and `failed` transports, routing, handlers and the `worker` behaviour do not change.
- `composer ci` green at PHPStan level 8. Docker Compose commands run alone (no pipes or chaining).

## Verified facts (2026-12-14)
- `EnvVarProcessor` supports `urlencode` (`rawurlencode()`): `vendor/symfony/dependency-injection/EnvVarProcessor.php:380`.
- Symfony 7.4 AMQP `Connection`, read on GitHub during design:
  - without a `queues` option it declares a queue named after the exchange;
  - `setup()` also declares the `delays` exchange;
  - `auto_setup` defaults to true.
- **To re-check in vendor after installing (Task 2):** that `Connection::fromDsn()` URL-decodes the user and password from the DSN (otherwise the encoded value would be sent literally), and that `queues: []` really means "no queues".

## Review Focus
1. **A password with `@ : / % #`** must reach RabbitMQ unchanged. Covered by a unit test on the DSN shape (Task 2, Step 1).
2. **Old `.env.docker` files.** The broker variables already exist since A1, and the PHP services reuse them. No new variable is needed.
3. **A container that lacks the env vars** (CI, a QA container, a manual `bin/console`). `.env` holds non-secret defaults, so the container compiles. Only actually using `events` there would fail with a clear connection error.
4. **No stray queue.** `setup-transports events` must create only the exchange `charging.events` (plus Symfony's `delays`), not a queue `charging.events`.
5. **Doctrine transports unaffected.** `debug:messenger` routing unchanged; `messenger:stats` still lists `async`/`failed`; the full test suite stays at 565 tests.

---

### Task 1: `ext-amqp` in the PHP image and in CI

**Files:**
- Modify: `docker/php/Dockerfile` (add `librabbitmq-dev` to the apt list; `pecl install amqp-<version>` then `docker-php-ext-enable amqp`, with a comment explaining what it is)
- Modify: `.github/workflows/ci.yml` (add `amqp` to `extensions:` in both jobs)

- [ ] **Step 1:** Look up the newest stable PECL `amqp` release that supports PHP 8.5. Pin it in the Dockerfile.
- [ ] **Step 2:** Rebuild and restart.
  - Run: `docker compose --env-file .env.docker build php worker scheduler`
  - Run: `docker compose --env-file .env.docker up -d php worker scheduler`
  - Expected: all three healthy or running.
- [ ] **Step 3:** Check the extension.
  - Run: `docker compose --env-file .env.docker exec php php --ri amqp`
  - Expected: `amqp support => enabled` and the pinned version.

### Task 2: `symfony/amqp-messenger` and the `events` transport

**Files:**
- Modify: `composer.json` / `composer.lock` (via `composer require symfony/amqp-messenger:7.4.*` inside the `php` container)
- Modify: `.env`:
  - non-secret defaults `RABBITMQ_HOST=rabbitmq`, `RABBITMQ_PORT=5672`, `RABBITMQ_USER=app`, `RABBITMQ_PASSWORD=change_me`, with a comment that Compose overrides them;
  - update the commented `amqp://` example.
- Modify: `compose.yaml`: `php`, `worker`, `scheduler` get `RABBITMQ_USER: ${RABBITMQ_DEFAULT_USER}` and `RABBITMQ_PASSWORD: ${RABBITMQ_DEFAULT_PASS}`. QA services are unchanged (they get the `.env` defaults; QA wiring comes with the relay step).
- Modify: `config/packages/messenger.yaml` (transport `events`, plus the `when@test` override)
- Create: `tests/Messenger/AmqpDsnTest.php`

**Interfaces:**
- Produces: transport name `events`, exchange `charging.events` (type `topic`, durable). Later steps send with `TransportNamesStamp(['events'])` and add `default_publish_routing_key`/routing keys, confirms and queues.

- [ ] **Step 1: Write the failing test** `AmqpDsnTest::testCredentialsWithSpecialCharactersSurviveTheDsn()`.
  - Build the DSN exactly like the config does: `'amqp://'.rawurlencode($user).':'.rawurlencode($password).'@rabbitmq:5672/%2f/charging.events'`, with `$user = 'app'` and `$password = 'p@ss:w/rd%#?'`.
  - Pass it to `Symfony\Component\Messenger\Bridge\Amqp\Transport\Connection::fromDsn($dsn)`.
  - Assert that the connection options (exact accessor confirmed in vendor) hold `login`/`user` = `'app'`, `password` = `'p@ss:w/rd%#?'`, `host` = `'rabbitmq'`, `vhost` = `'/'`, and exchange name `'charging.events'`.
  - Second test: `testTheEventsTransportIsInMemoryInTests()` asserts that the `messenger.transport.events` service in the test container is an `InMemoryTransport`.
- [ ] **Step 2:** Run `docker compose --env-file .env.docker exec php vendor/bin/phpunit tests/Messenger/AmqpDsnTest.php`. Expected: FAIL (class not found).
- [ ] **Step 3:** `composer require symfony/amqp-messenger:7.4.*`. Re-check the two vendor facts above and note the results in the feature doc. If `fromDsn` does not decode, switch to passing `login`/`password` as transport options instead of in the DSN, and update the test.
- [ ] **Step 4:** Add the transport:
  ```yaml
  events:
      dsn: 'amqp://%env(urlencode:RABBITMQ_USER)%:%env(urlencode:RABBITMQ_PASSWORD)%@%env(RABBITMQ_HOST)%:%env(RABBITMQ_PORT)%/%%2f/charging.events'
      options:
          exchange: { name: charging.events, type: topic }
          queues: []   # send-only for now; without this Symfony would declare a queue named after the exchange
  ```
  plus `when@test: … events: 'in-memory://'`. Add a comment block explaining the layers, the `%%2f`, and why `urlencode` is used.
- [ ] **Step 5:** Run the test from Step 2. Expected: PASS.
- [ ] **Step 6:** Run `docker compose --env-file .env.docker exec php composer ci`. Expected: green, 567 tests (565 + 2).

### Task 3: Live check against the broker, and documentation

- [ ] **Step 1:** `docker compose --env-file .env.docker up -d php worker scheduler` (picks up the new env vars), then:
  - `docker compose --env-file .env.docker exec php php bin/console debug:messenger`: routing unchanged;
  - `docker compose --env-file .env.docker exec php php bin/console messenger:setup-transports events`: success.
- [ ] **Step 2:** `docker compose --env-file .env.docker exec rabbitmq rabbitmqctl list_exchanges name type durable`. Expected: `charging.events topic true` and `delays direct true`.
- [ ] **Step 3:** `docker compose --env-file .env.docker exec rabbitmq rabbitmqctl list_queues name`. Expected: **no** `charging.events` queue.
- [ ] **Step 4:** `docker compose --env-file .env.docker exec php php bin/console messenger:stats async failed`. Expected: the Doctrine queues are listed as before.
- [ ] **Step 5:** Update the docs:
  - README "RabbitMQ" (rebuild after pulling, `setup-transports`);
  - ARCHITECTURE stack row "Async" (adds the AMQP transport, not yet used);
  - the learning guide (a short "connection" section and the user's verification exercise);
  - the feature doc (A2 step 1 summary and actual verification);
  - ROADMAP.
- [ ] **Step 6:** Present for review. The user verifies the extension, the transport configuration and the exchange in the UI. No commit or push without approval.
