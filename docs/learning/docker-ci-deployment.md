# Docker, CI/CD and deployment considerations

Decision records: [ADR-0001](../decisions/0001-docker-development-environment.md), [ADR-0002](../decisions/0002-environment-configuration-and-credentials.md), [ADR-0006](../decisions/0006-ci-with-composer-scripts-and-github-actions.md).

## 1. Our containers (`compose.yaml`)
| Service | Role | Notes |
|---|---|---|
| `php` | PHP-FPM, runs Composer/console/tests | runs as your host UID/GID (files you create stay yours); source is a **bind mount** |
| `nginx` | web server, only executes `index.php` | published on `127.0.0.1:8080` only |
| `db` | MySQL 8.4 | data in the named volume `db_data`; published on `127.0.0.1:3307` only |
| `worker` | `messenger:consume async` (payments) | same Dockerfile and code as `php`; `restart: unless-stopped`; `--time-limit` and `--memory-limit` so it recycles itself |
| `scheduler` | `messenger:consume scheduler_default` (recurring jobs) | same as the worker; exactly one instance |

Rules we follow (CLAUDE.md): separate containers for PHP-FPM, Nginx, MySQL; no PHP or MySQL needed on the host; persistent volume for the database; **no Docker socket mount, no privileged containers**; ports bound to `127.0.0.1` only.

Laravel comparison: this is the Sail idea (compose with php, nginx, mysql), but written explicitly; the `worker` service is the equivalent of running `php artisan queue:work` under Supervisor.

## 2. Health checks and start order
Each service has a `healthcheck`; `depends_on: condition: service_healthy` makes `db` → `php` → `nginx` start in order and `docker compose up -d --wait` blocks until everything is healthy. The `php` check talks FastCGI to `/ping`; the `db` check does an authenticated `mysqladmin ping`. The worker check proves only that the app can reach the database (use `messenger:stats` and logs for the rest).

## 3. Everyday commands
```bash
docker compose --env-file .env.docker up -d --wait          # start everything
docker compose --env-file .env.docker ps                    # state and health
docker compose --env-file .env.docker logs -f worker        # follow one service
docker compose --env-file .env.docker exec php composer ci  # run the whole quality gate
docker compose --env-file .env.docker exec php php bin/console about
docker compose --env-file .env.docker stop                  # stop, keep data
# DANGER, deletes the database volume (never run by the agent): docker compose ... down -v
```
`--env-file .env.docker` supplies host UID/GID and the (synthetic) database credentials; it is git-ignored, `.env.docker.example` documents the variables.

## 4. Configuration and secrets
Twelve-factor style: configuration through environment variables. Compose injects `DATABASE_URL`; `.env` has harmless defaults; `.env.local` (ignored) holds `APP_SECRET`. No secrets in git (CI uses none: it creates a throw-away MySQL service). A real deployment would use the platform's secret store and `APP_ENV=prod`, `APP_DEBUG=0`.

## 5. CI (GitHub Actions: `.github/workflows/ci.yml`)
Two required jobs on every pull request and push to `main`: **Static checks** (composer validate, audit, lint, code style, YAML/Twig/container lint, PHPStan level 8) and **Database and tests** (MySQL 8.4 service, migrations on a fresh database, schema validation, PHPUnit). They run the **same Composer scripts** as local `composer ci`, so "works on my machine" and CI agree. Actions are pinned by SHA, permissions are read-only. Branch protection on `main` requires a pull request and both checks (squash merge, linear history).

## 6. From here to production (what is NOT in the project, and what you would add)
- **Image**: a multi-stage production Dockerfile (Composer install `--no-dev --optimize-autoloader`, OPcache preload, no bind mounts, no dev tools), built in CI and pushed to a registry; PHP-FPM + Nginx behind HTTPS (TLS terminated at a load balancer).
- **Config**: secrets from a secret manager; `APP_ENV=prod`; `cache:warmup` at build time.
- **Database**: managed MySQL with backups; run `doctrine:migrations:migrate` as a deployment step, with backward-compatible (expand/contract) migrations so old and new code run side by side during a rolling deploy.
- **Workers**: separate deployment of the same image running `messenger:consume`; `messenger:stop-workers` on deploy so they pick up new code; monitor queue depth and the failure transport; scale replicas safely (row locks and unique keys).
- **Scheduler**: exactly one scheduler consumer, or a lock (`symfony/lock` with a shared store) so a recurring task does not run twice.
- **Observability**: structured logs (Monolog JSON to stdout), health endpoint, metrics/alerts (queue size, error rate), error tracking.
- **Security**: dependency audit in CI (we have `composer audit`), image scanning, least privilege, no `/api/doc` exposure without auth (ours needs a login), rate limiting.
- **CD**: deploy on merge to `main` after green CI, with a manual approval for production, rollbacks by redeploying the previous image. Not implemented here (ROADMAP backlog).

## 7. Common mistakes
- Running containers as root and creating root-owned files in the bind mount.
- Publishing the database port on all interfaces.
- Baking secrets into images or committing `.env.local`.
- `docker compose down -v` on a machine with data you want to keep.
- A worker that never restarts and keeps running old code (restart it after deploys).
- Migrations that break the previous release.

## 8. Interview questions
- **Why separate PHP-FPM and Nginx containers?** Each does one thing, scales and updates separately; FastCGI between them.
- **Bind mount vs volume?** Bind mount: host folder (source code in dev). Volume: managed by Docker (database data).
- **How does CI know the migrations are valid?** `composer db:migrate-check` runs them on an empty database and validates the schema against the mapping.
- **How do you deploy without downtime?** Rolling update, health checks, backward-compatible migrations, graceful worker shutdown.
- **Why `restart: unless-stopped` and `--time-limit` on the worker?** PHP leaks memory over time and keeps old code; recycle regularly and let the orchestrator restart it.
- **Where do secrets live?** Environment/secret store at runtime, never in git or the image.
