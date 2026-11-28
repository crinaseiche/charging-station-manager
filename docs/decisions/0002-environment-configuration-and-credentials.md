# ADR-0002: Environment configuration and credentials

- **Status:** Accepted
- **Date:** 2026-11-28
- **Task:** [001](../features/001-environment-bootstrap.md)

## Context
Docker Compose and Symfony both need configuration, including database credentials. Duplicated values drift, and secrets must never be committed.

## Decision
- `.env.docker.example` is committed with **synthetic** development values; the real `.env.docker` is created from it and git-ignored. It also holds `HOST_UID`/`HOST_GID` and the published ports.
- Compose builds `DATABASE_URL` from the `MYSQL_*` variables and injects it into the `php` container. Symfony gives real environment variables priority over `.env` files, so credentials exist in **one** place.
- The committed `.env` keeps only an inert placeholder `DATABASE_URL` (password `CHANGE_ME`).
- `.env.local` (git-ignored) holds a locally generated `APP_SECRET`, following Symfony convention.
- Compose is always run with `--env-file .env.docker`.
- MySQL keeps its default `caching_sha2_password` authentication; DBeaver uses `allowPublicKeyRetrieval=true` locally.

## Consequences
- A fresh clone needs the README setup steps (copy the example, set UID/GID, create `APP_SECRET`).
- Running Symfony commands outside the container would not see the real `DATABASE_URL`; this is intentional because PHP is not installed on the host.

## Alternatives considered
- Real credentials in `.env.local` plus Compose variables: rejected, duplicates the values.
- `mysql_native_password`: rejected, deprecated and disabled by default in 8.4.
- Symfony secrets vault: unnecessary for synthetic local credentials.
