# Task 001 – Bootstrap Symfony Application and Docker Development Environment

- **Status:** Done
- **Branch / commit:** `main`, `ec487d1`
- **Decisions:** [ADR-0001](../decisions/0001-docker-development-environment.md), [ADR-0002](../decisions/0002-environment-configuration-and-credentials.md)

## Requirements
A reproducible local environment: Symfony 7.4 LTS (`webapp`), PHP 8.5-FPM, Nginx and MySQL 8.4 in separate containers on a Docker network; persistent DB volume; bind-mounted source editable from VS Code; PHP/Composer/Console only inside Docker; MySQL reachable from DBeaver; health checks and startup dependencies; correct file ownership; secure local configuration; Git ignore rules; README; existing `CLAUDE.md` and `.claude` preserved.
Out of scope: business entities, controllers/REST, authentication, Messenger workers, CI/CD, AWS.

## Implementation summary
- Docker: `compose.yaml`, `docker/php/` (Dockerfile, `php.ini`, FPM ping pool), `docker/nginx/default.conf`, `.dockerignore`.
- Config: `.env.docker.example` (committed), `.env.docker` and `.env.local` (ignored), `.gitignore` additions.
- Symfony: skeleton `composer.json` copied into the non-empty project root, then `composer install` and `composer require webapp`. The Flex-generated Postgres service, `compose.override.yaml` (Postgres, Mailpit) and Postgres-specific Doctrine line were removed; the `.env` `DATABASE_URL` became a MySQL placeholder.
- `README.md` documents setup, daily commands, DBeaver access and troubleshooting.
- `composer.lock` and `symfony.lock` are tracked.
- Why: see the two ADRs; topology and configuration are summarised in [ARCHITECTURE](../ARCHITECTURE.md).

## Verification
Agent-verified (2026-11-28):
- `docker compose config` valid; image built; PHP 8.5.13 with intl, pdo_mysql, zip, mbstring, OPcache; Composer 2.11.3.
- Symfony v7.4.25; all three containers `healthy` via `up --wait`.
- `GET /` returned **HTTP 404** from Symfony itself (Welcome page, `X-Debug-Token` header). Expected: no routes exist. `/healthz` returned 200; a stray `*.php` URL returned 404.
- Application connected to MySQL as the app user (MySQL 8.4.13, plugin `caching_sha2_password`).
- A test table survived `docker compose down` + `up` (named volume).
- Created files were owned by the host user (1000:1000, read from `id`); ports listened on `127.0.0.1` only.
- `.env.docker`, `.env.local`, `vendor/`, `var/` ignored; lock files not ignored.

Verified manually by the project owner (reported 2026-11-28): the application in the Windows browser and the MySQL connection in DBeaver.

## Known limitations / follow-ups
- The `webapp` pack installed Messenger, Mailer and Security packages that are unused and unconfigured.
- Docker commands need to run outside the Claude Code sandbox (socket not reachable inside it).
- The test database needs a one-off grant (added in Task 002.1).
