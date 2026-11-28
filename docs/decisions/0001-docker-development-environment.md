# ADR-0001: Docker development environment

- **Status:** Accepted
- **Date:** 2026-11-28
- **Task:** [001](../features/001-environment-bootstrap.md)

## Context
The project must run reproducibly without PHP, Composer or MySQL on the host. The developer works in WSL2 Ubuntu with VS Code, a Windows browser and DBeaver.

## Decision
- Three containers: PHP-FPM, Nginx (FastCGI to `php:9000`) and MySQL, on one user-defined bridge network.
- Source code is **bind-mounted** (live editing); database files live in the **named volume** `db_data` (survive container recreation).
- Docker Engine runs directly inside WSL2 Ubuntu (not Docker Desktop).
- Published ports bind to `127.0.0.1` only (8080 web, 3307 MySQL); WSL2 localhost forwarding makes them reachable from Windows. No privileged containers, no Docker socket mount.
- The `php` container runs as the host user through Compose `user: "${HOST_UID}:${HOST_GID}"`, with the IDs read from `.env.docker`. Files created in the bind mount are therefore owned by the developer, with no build arguments or `sudo`. Compose fails loudly if the IDs are missing.
- Health checks check real function: authenticated `mysqladmin ping`, a FastCGI `/ping` request to PHP-FPM, and an Nginx `/healthz` route. `depends_on: service_healthy` orders startup.
- Image tags are pinned to minor versions (`php:8.5-fpm`, `mysql:8.4`, `nginx:1.30-alpine`). `nginx:1.30` was chosen after confirming it is the current stable line (`stable-alpine` had the same digest).

## Consequences
- Every command runs through `docker compose --env-file .env.docker ...`.
- In the Claude Code sandbox the Docker socket is unreachable, so Docker commands run outside the sandbox with explicit approval.
- Dev-only choices (bind mounts, debug settings) must be revisited for any production image.

## Alternatives considered
- Docker Desktop: not used by this setup.
- Apache with mod_php: rejected; the split FPM + Nginx layout matches common production setups.
- Build-time UID/GID arguments: rejected as more complex than the runtime `user:` setting.
