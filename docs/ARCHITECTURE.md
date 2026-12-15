# Architecture

Describes what **exists today**. Rationale lives in [ADRs](decisions/README.md), status in [ROADMAP](ROADMAP.md), commands in the [README](../README.md).
Versions are as of 2026-11-28; `composer.lock` and `compose.yaml` are authoritative.

## Stack (implemented)
| Layer | Technology |
|---|---|
| Language / runtime | PHP 8.5.13 (FPM), Composer 2.11 |
| Framework | Symfony 7.4 LTS (v7.4.25), `webapp` pack |
| API docs | NelmioApiDocBundle 5.14 (swagger-php 7.11) |
| Async and scheduling | Symfony Messenger (MySQL Doctrine transport; AMQP transport `symfony/amqp-messenger` with ext-amqp 2.3 for events), Scheduler, Rate Limiter (login throttling) |
| Message broker | RabbitMQ 4.4 (`rabbitmq:4.4-management-alpine`) |
| Security | Symfony Security (form login, opaque bearer tokens, roles, voter) |
| Persistence | Doctrine ORM 3.8, DBAL 4.6, Migrations 3.10, DoctrineBundle 3.4 |
| Database | MySQL 8.4 LTS (8.4.13), default `caching_sha2_password` auth |
| Web server | Nginx 1.30 (`nginx:1.30-alpine`) |
| Tests | PHPUnit 13.4 |
| Quality | PHP CS Fixer 3.95, PHPStan 2.3 (level 8) with Symfony and Doctrine extensions |
| CI | GitHub Actions (`.github/workflows/ci.yml`) |
| Orchestration | Docker Engine inside WSL2 Ubuntu + Docker Compose |

## Runtime topology
```
Windows browser ──► 127.0.0.1:8080 ─► nginx ──FastCGI php:9000──► php-fpm ──► db:3306 (MySQL)
DBeaver ─────────► 127.0.0.1:3307 ─────────────────────────────────────────►
Windows browser ──► 127.0.0.1:15672 ─► rabbitmq (Management UI; AMQP rabbitmq:5672 inside app-network only)
relay ─(outbox rows in db)─► rabbitmq ─► events-analytics, events-notifications ─► db
charger (app:sim:charge) ─HTTP─► nginx ─► php: POST /api/v1/sessions/{id}/meter-values ─► rabbitmq (telemetry) ─► telemetry ─► dynamodb
Live pages, API /sessions/{id}/monitoring, /stations/{id}/readings ─► dynamodb:8000 (DynamoDB Local; 127.0.0.1:8000 for NoSQL Workbench)
php, events-analytics ─► redis:6379 (report cache, rate limiter state, locks; no host port)
```
| Service | Image | Notes |
|---|---|---|
| `nginx` | `nginx:1.30-alpine` | serves `public/` read-only; only `index.php` is executed; `/healthz` for the health check |
| `php` | built from `docker/php/Dockerfile` | runs as host UID/GID; source bind-mounted at `/var/www/html`; extensions: intl, pdo_mysql, zip, amqp (OPcache is built in) |
| `db` | `mysql:8.4` | data in named volume `db_data` |
| `worker` | same image as `php` | `messenger:consume async` (payments); restarts itself, recycled after 1 h / 128 MB ([ADR-0010](decisions/0010-asynchronous-payments-with-messenger.md)) |
| `scheduler` | same image as `php` | `messenger:consume scheduler_default` (recurring jobs); exactly one instance ([ADR-0012](decisions/0012-stale-session-detection-and-scheduler.md)) |
| `rabbitmq` | `rabbitmq:4.4-management-alpine` | message broker, data in named volume `rabbitmq_data`, fixed hostname (node `rabbit@rabbitmq`) |
| `relay` | same image as `php` | declares the AMQP topology, then `messenger:consume outbox` (publishes events with confirms); exactly one instance ([ADR-0015](decisions/0015-rabbitmq-with-outbox-relay.md)) |
| `events-analytics`, `events-notifications` | same image as `php` | `messenger:consume events_analytics` / `events_notifications`; scalable (`--scale`) |
| `telemetry` | same image as `php` | creates the DynamoDB table and the telemetry queue, then `messenger:consume telemetry` (meter values → DynamoDB) ([ADR-0019](decisions/0019-session-telemetry-in-dynamodb.md)) |
| `redis` | `redis:8.6-alpine` | Report cache (cache-aside, tags), rate limiter state, locks; AOF everysec, `volatile-lru`, volume `redis_data` ([ADR-0018](decisions/0018-redis-cache-and-rate-limiter.md)) |
| `dynamodb` | `amazon/dynamodb-local:3.3.2` | DynamoDB API emulator (Java + SQLite), volume `dynamodb_data` (owned by uid 1000 via the one-shot `dynamodb-volume-init`); table `csm-telemetry` ([ADR-0017](decisions/0017-dynamodb-for-telemetry.md)) |

One bridge network `app-network` (services reach each other by name). Ports are published on `127.0.0.1` only. Startup order via health checks: `db` → `php` → `nginx`. See [ADR-0001](decisions/0001-docker-development-environment.md).

## Layout
```
compose.yaml, .env.docker.example   Docker Compose and its (synthetic) variables
docker/{php,nginx}/                 Dockerfile, php.ini, php-fpm pool, Nginx vhost
src/Entity, Enum, Repository        domain persistence layer
src/Controller, src/Form, src/Web   web UI for charging stations (see Web interface); src/Web reads the lists' query strings forgivingly
src/Controller/Api/V1, src/Api      REST API controllers (stations: attributes, sessions: YAML routes) and DTOs
src/Service, src/Report             station, session and payment services, cost calculator, stale detector, reporting read model (+ Redis cache-aside)
EventListener/ApiRateLimitListener   per-user API limit on Redis, fails open; login throttling shares the Redis state (Task 021)
src/Security, src/Payment           API tokens, station voter, security handlers; payment provider interface and simulation
src/Message/Event, src/Messaging    integration events (`SessionCompleted`), event id, inbox, projection, simulated notifications
src/Message/Telemetry, src/Telemetry   meter readings, ingestion rules, DynamoDB store and reads (src/Telemetry/DynamoDb) (Tasks 019, 020, 022)
src/Monitoring                        live session monitoring read model (MySQL session + DynamoDB readings) (Task 022)
src/Message, MessageHandler, Event, EventListener, EventSubscriber, Command, Schedule.php   async and scheduled work, events, console commands
templates/, assets/styles/          Twig templates and the CSS file
migrations/                         Doctrine migrations
tests/ (Entity, Controller, Api, Service, Security, Report, Command, Messaging)   unit, integration, web, API, security, messaging tests
.github/workflows/ci.yml            CI pipeline
.php-cs-fixer.dist.php, phpstan.dist.neon   quality tool configuration
docs/                               this documentation; docs/learning/ = interview guides
```

## QA environment
Optional Compose profile `qa` (Task 015): `db-qa` (own MySQL, data in memory), `php-qa` and `worker-qa` (an allowlist of source directories read-only, no `.env.local`, `.env.docker` or `.git`; tmpfs `var/`), `rabbitmq-qa` (in memory) with `relay-qa`, `events-qa` and `telemetry-qa`, `dynamodb-qa` and `redis-qa` (in memory), `nginx-qa` (`127.0.0.1:8081`) on the internal network `csm-qa-net` without internet, host or development services. The browser QA agent (`.mcp.json`, `.claude/agents/qa-tester.md`) joins that network only. See [docs/qa/README.md](qa/README.md) and [Task 015](features/015-qa-infrastructure.md).

## Configuration
`.env.docker` (ignored) feeds Compose; Compose builds `DATABASE_URL` and injects it into `php`, overriding the placeholder in `.env`. `.env.local` (ignored) holds `APP_SECRET`. Details: [ADR-0002](decisions/0002-environment-configuration-and-credentials.md).

## Data model
Table `charging_station` (entity `App\Entity\ChargingStation`): `id`, `name`, `serial_number` (**unique**), `address`, `max_power_kw` (double), `status` (varchar: `active|inactive|maintenance`, enum `StationStatus`), `created_at`, `updated_at`. All columns `NOT NULL`.
Table `charging_session` (`ChargingSession`): `id`, `station_id` (foreign key to `charging_station`, `ON DELETE RESTRICT`), `status` (`active|completed`), `started_at`, `ended_at`, `meter_start_wh`, `meter_stop_wh`, `price_cents_per_kwh` and `currency` (tariff snapshot), `cost_cents` (integer cents), `version` (optimistic lock). Indexes `(station_id, status)`, `(started_at)`, `(status, stale_flagged_at, started_at)` for the stale detector and the covering report index `(status, ended_at, currency, station_id, cost_cents, meter_start_wh, meter_stop_wh, energy_wh)` (`energy_wh` since [Task 017](features/017-report-reads-energy-wh.md)). See [ADR-0009](decisions/0009-charging-sessions.md).
Also: `payment` (one per session, unique `session_id` and `idempotency_key`, status `pending|succeeded|declined|failed`, attempts), `invoice` (one per payment, number `INV-nnnnnn`), `app_user` (e-mail, roles, password hash), `api_token` (SHA-256 hash, expiry), `messenger_messages` (queues `payments`, `failed`, `outbox`, `events_failed`), `processed_event` (consumer inbox, key `(consumer, event_id)`), `station_daily_energy` (analytics projection, unique `(station_id, day, currency)`), `notification_log` (simulated receipts, unique `event_id`). Meter readings live only in DynamoDB (`meter_reading` was dropped in Task 022): table `csm-telemetry` (Task 020), `PK`/`SK` (reading and latest items per station, both with `sessionId` since Task 022), GSI1 by day (4 shards), TTL `expiresAt`. `charging_session` also has `stale_flagged_at` and `energy_wh` (nullable, filled for old rows by a backfill command) ([ADR-0012](decisions/0012-stale-session-detection-and-scheduler.md), [ADR-0013](decisions/0013-reporting-and-database-performance.md), [ADR-0014](decisions/0014-backward-compatibility-strategy.md)).
**Occupancy** (`available|charging|unavailable`, enum `StationOccupancy`) is derived from the station status and its active session, never stored ([012](features/012-station-occupancy.md)).
Validation lives on the entity (not blank, length, positive power, unique serial). `updated_at` is refreshed by a `PreUpdate` callback. See [ADR-0003](decisions/0003-charging-station-data-model.md), [ADR-0004](decisions/0004-timestamps-with-lifecycle-callbacks.md), [ADR-0005](decisions/0005-ignore-messenger-table-in-schema-diff.md) (superseded by ADR-0010).

## Web interface
Server-rendered Twig pages (Turbo is installed). `StationController` handles `/stations` (list), `/stations/new`, `/stations/{id}` (details), `/stations/{id}/edit` and `/stations/{id}/delete` (confirmation page, POST with CSRF token); `HomeController` redirects `/` to the list. The list has an Availability column (Available, Charging since ... with a link to the session, Unavailable), paging (5 per page, `?page=`), filters `q`, `status` and `occupancy` (links and form keep them; bad values are ignored or clamped, never an error page), and hides Delete for stations that have sessions (the server still refuses). Sessions: `/sessions` (paged, 5 per page, newest first, `?status=` and `?stale=1` filters; one pager include shared with the stations list), `/sessions/{id}`, start form on the station page, stop form on the session page. Live monitoring (Task 022): `/sessions/live` (active sessions with their latest reading) and a section on the session page (energy, power, chart, history, stop-vs-last-reading comparison), refreshed every 5 s by Stimulus controllers from JSON; Chart.js via the importmap. One form type, `ChargingStationType`, serves create and edit; the serial number can only be entered on create. Invalid forms answer 422, unknown ids 404, success redirects with a flash message. Every page needs a login (role-aware buttons); `/reports` is for operators and admins. Rationale: [ADR-0007](decisions/0007-web-ui-conventions-for-crud.md).

## REST API
Versioned JSON API under `/api/v1/stations`: list (pagination, `status`, `q`, `sort`), show, create, PUT, PATCH, delete. `Api\V1\StationController` is thin: argument resolvers parse the body (`StationInput`) and query (`StationListQuery`), `StationService` applies it and runs the entity constraints (shared with the web UI), `StationView` shapes responses (including the derived `occupancy` and the nullable `activeSession`; `GET /stations?occupancy=` filters). `ApiExceptionListener` renders every error under `/api/` as `application/problem+json`. Sessions: `POST /stations/{id}/sessions`, `POST /sessions/{id}/stop`, `GET /sessions`, `GET /sessions/{id}` (routes in `config/routes/api_sessions.yaml`); `DELETE` of a station with sessions answers 409. `SessionService` starts a session under a pessimistic lock on the station row (the same lock guards station deletion) and stops it under a pessimistic lock on the session row plus a version check (optimistic). Telemetry (Task 022): `POST /sessions/{id}/meter-values` (chargers, 202), `GET /sessions/{id}/monitoring`. Payment: `GET /sessions/{id}/payment`; reports: `GET /reports/sessions`; auth: `POST /auth/token`, `/auth/logout`, `GET /auth/me`. OpenAPI is generated at `/api/doc.json`, Swagger UI at `/api/doc` (web login required). Rationale: [ADR-0008](decisions/0008-rest-api-conventions.md), compatibility rules: [ADR-0014](decisions/0014-backward-compatibility-strategy.md).

## Security
Two firewalls ([ADR-0011](decisions/0011-authentication-and-authorization.md)): `main` (session, form login, CSRF, logout, throttling) for the web and Swagger UI; `api` (stateless, `json_login` + `access_token`, throttling, problem+json errors) for `^/api/v1`. Opaque bearer tokens (hashed, 1 h, max 10 per user, purged hourly). Roles viewer < operator < admin, plus `ROLE_CHARGE_POINT` for charger gateways (only the meter-values endpoint, no viewer role); `access_control` for URL and method, `StationVoter` for per-station rules. Synthetic dev users: `app:dev-users:create` (dev/test only).

## Asynchronous work
Stopping a session writes the payment and its `ProcessPayment` message in one transaction; the worker processes it idempotently with retries (1/2/4 s), a failure transport and operator replay; success dispatches `PaymentSucceeded`, which issues the invoice. The same transaction writes a `SessionCompleted` event to the `outbox` queue; the relay publishes it to RabbitMQ (topic `charging.events`, alternate exchange `charging.unroutable`, quorum queues per consumer), and two idempotent consumers update the projection and the notification log (Task 018, [learning guide](learning/rabbitmq-and-event-driven.md)). Telemetry readings go straight to RabbitMQ (exchange `telemetry`, capped quorum queue with reject-publish) and are consumed into DynamoDB by the `telemetry` service or, as an experiment, a native prefetch consumer ([019](features/019-telemetry-throughput.md), [022](features/022-live-session-monitoring.md)); a per-station Redis limit guards the ingestion endpoint. `App\Schedule` runs `FlagStaleSessions` (10 min) and `PurgeExpiredApiTokens` (1 h) through the scheduler service. Operations: [docs/learning/messenger-and-payments.md](learning/messenger-and-payments.md).

## Testing
PHPUnit runs inside the `php` container against a separate database `<MYSQL_DATABASE>_test` (Doctrine adds the suffix in the `test` environment). It needs a one-off grant, described in the README. Current suite (test count: [ROADMAP](ROADMAP.md)): entity validation (no DB), persistence and services (real MySQL, including lock behaviour on a second connection), web and API tests with `WebTestCase` (authenticated as each role), security, payment, scheduler, report, command and contract tests; Messenger uses the `in-memory://` transport in tests, except the Doctrine `outbox` (atomicity tests); group `amqp` runs against a real RabbitMQ (skipped when none is reachable, required in CI).

## Quality checks and CI
Every check is a Composer script, run identically locally (`docker compose --env-file .env.docker exec php composer ci`) and in GitHub Actions: strict `composer.json` validation, security audit, PHP syntax, code style (read-only), YAML/Twig/container linting, PHPStan level 8, migrations on a freshly created test database plus schema validation, PHPUnit. CI runs on pull requests to `main` and pushes to `main` as two parallel jobs (static checks; database and tests with MySQL 8.4 and RabbitMQ 4.4 services). Rationale: [ADR-0006](decisions/0006-ci-with-composer-scripts-and-github-actions.md).

## Not implemented yet
Operators/customers as entities, external integrations, a real payment provider, real notifications (only simulated), continuous deployment, cloud infrastructure. Status of each: [ROADMAP](ROADMAP.md).
