# Architecture

Describes what **exists today**. Rationale lives in [ADRs](decisions/README.md), status in [ROADMAP](ROADMAP.md), commands in the [README](../README.md).
Versions are as of 2026-11-28; `composer.lock` and `compose.yaml` are authoritative.

## Stack (implemented)
| Layer | Technology |
|---|---|
| Language / runtime | PHP 8.5.13 (FPM), Composer 2.11 |
| Framework | Symfony 7.4 LTS (v7.4.25), `webapp` pack |
| API docs | NelmioApiDocBundle 5.14 (swagger-php 7.11) |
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
```
| Service | Image | Notes |
|---|---|---|
| `nginx` | `nginx:1.30-alpine` | serves `public/` read-only; only `index.php` is executed; `/healthz` for the health check |
| `php` | built from `docker/php/Dockerfile` | runs as host UID/GID; source bind-mounted at `/var/www/html`; extensions: intl, pdo_mysql, zip (OPcache is built in) |
| `db` | `mysql:8.4` | data in named volume `db_data` |

One bridge network `app-network` (services reach each other by name). Ports are published on `127.0.0.1` only. Startup order via health checks: `db` → `php` → `nginx`. See [ADR-0001](decisions/0001-docker-development-environment.md).

## Layout
```
compose.yaml, .env.docker.example   Docker Compose and its (synthetic) variables
docker/{php,nginx}/                 Dockerfile, php.ini, php-fpm pool, Nginx vhost
src/Entity, Enum, Repository        domain persistence layer
src/Controller, src/Form            web UI for charging stations (see Web interface)
src/Controller/Api/V1, src/Api      REST API controllers (stations: attributes, sessions: YAML routes) and DTOs
src/Service, src/EventListener      station and session services, cost calculator; API error listener
templates/, assets/styles/          Twig templates and the CSS file
migrations/                         Doctrine migrations
tests/Entity/, Controller/, Api/, Service/   unit, integration, web and API tests
.github/workflows/ci.yml            CI pipeline
.php-cs-fixer.dist.php, phpstan.dist.neon   quality tool configuration
docs/                               this documentation
```

## Configuration
`.env.docker` (ignored) feeds Compose; Compose builds `DATABASE_URL` and injects it into `php`, overriding the placeholder in `.env`. `.env.local` (ignored) holds `APP_SECRET`. Details: [ADR-0002](decisions/0002-environment-configuration-and-credentials.md).

## Data model
Table `charging_station` (entity `App\Entity\ChargingStation`): `id`, `name`, `serial_number` (**unique**), `address`, `max_power_kw` (double), `status` (varchar: `active|inactive|maintenance`, enum `StationStatus`), `created_at`, `updated_at`. All columns `NOT NULL`.
Table `charging_session` (`ChargingSession`): `id`, `station_id` (foreign key to `charging_station`, `ON DELETE RESTRICT`), `status` (`active|completed`), `started_at`, `ended_at`, `meter_start_wh`, `meter_stop_wh`, `price_cents_per_kwh` and `currency` (tariff snapshot), `cost_cents` (integer cents), `version` (optimistic lock). Indexes `(station_id, status)` and `(started_at)`. See [ADR-0009](decisions/0009-charging-sessions.md).
Validation lives on the entity (not blank, length, positive power, unique serial). `updated_at` is refreshed by a `PreUpdate` callback. See [ADR-0003](decisions/0003-charging-station-data-model.md), [ADR-0004](decisions/0004-timestamps-with-lifecycle-callbacks.md), [ADR-0005](decisions/0005-ignore-messenger-table-in-schema-diff.md).

## Web interface
Server-rendered Twig pages (Turbo is installed). `StationController` handles `/stations` (list), `/stations/new`, `/stations/{id}` (details), `/stations/{id}/edit` and `/stations/{id}/delete` (confirmation page, POST with CSRF token); `HomeController` redirects `/` to the list. Sessions: `/sessions`, `/sessions/{id}`, start form on the station page, stop form on the session page. One form type, `ChargingStationType`, serves create and edit; the serial number can only be entered on create. Invalid forms answer 422, unknown ids 404, success redirects with a flash message. No authentication. Rationale: [ADR-0007](decisions/0007-web-ui-conventions-for-crud.md).

## REST API
Versioned JSON API under `/api/v1/stations`: list (pagination, `status`, `q`, `sort`), show, create, PUT, PATCH, delete. `Api\V1\StationController` is thin: argument resolvers parse the body (`StationInput`) and query (`StationListQuery`), `StationService` applies it and runs the entity constraints (shared with the web UI), `StationView` shapes responses. `ApiExceptionListener` renders every error under `/api/` as `application/problem+json`. Sessions: `POST /stations/{id}/sessions`, `POST /sessions/{id}/stop`, `GET /sessions`, `GET /sessions/{id}` (routes in `config/routes/api_sessions.yaml`); `DELETE` of a station with sessions answers 409. `SessionService` starts a session under a pessimistic lock on the station row and stops it under the optimistic lock; the same lock guards station deletion. OpenAPI is generated at `/api/doc.json`, Swagger UI at `/api/doc`. No authentication. Rationale: [ADR-0008](decisions/0008-rest-api-conventions.md).

## Testing
PHPUnit runs inside the `php` container against a separate database `<MYSQL_DATABASE>_test` (Doctrine adds the suffix in the `test` environment). It needs a one-off grant, described in the README. Current suite: entity validation tests (no DB), persistence tests (real MySQL), web tests of every station page and API contract tests, both with `WebTestCase`, a service unit test and an OpenAPI document test.

## Quality checks and CI
Every check is a Composer script, run identically locally (`docker compose --env-file .env.docker exec php composer ci`) and in GitHub Actions: strict `composer.json` validation, security audit, PHP syntax, code style (read-only), YAML/Twig/container linting, PHPStan level 8, migrations on a freshly created test database plus schema validation, PHPUnit. CI runs on pull requests to `main` and pushes to `main` as two parallel jobs (static checks; database and tests with a MySQL 8.4 service). Rationale: [ADR-0006](decisions/0006-ci-with-composer-scripts-and-github-actions.md).

## Not implemented yet
Authentication and authorization, Messenger workers/scheduled jobs, operators, charging sessions, external integrations, continuous deployment, cloud infrastructure. The `webapp` pack installed Messenger, Mailer and Security packages, but none are configured or used. Status of each: [ROADMAP](ROADMAP.md).
