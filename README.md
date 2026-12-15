# Charging Station Manager

Backend application for managing charging stations, charging sessions, payments and invoices
(learning project; the payment provider is simulated). All data is synthetic.

**Stack:** PHP 8.5 (PHP-FPM) · Symfony 7.4 LTS (webapp) · MySQL 8.4 LTS · Nginx 1.30 · Docker Compose

## Prerequisites

- Windows with WSL2 and an Ubuntu distribution.
- **Docker Engine installed directly inside WSL2 Ubuntu** (not Docker Desktop) with the Compose plugin.
  Your WSL user must be allowed to use the daemon: `sudo usermod -aG docker $USER`, then restart the WSL session.
  Check with `docker compose version`.
- Keep the project inside the WSL filesystem (e.g. `~/Developer/...`), not under `/mnt/c`.
  This gives correct file permissions and much faster bind mounts.
- No PHP, Composer or MySQL is needed on the host.

## Architecture

| Service | Image | Host access |
|---------|-------|-------------|
| `nginx` | `nginx:1.30-alpine` | `http://localhost:8080` (bound to 127.0.0.1) |
| `php`   | built from `docker/php/Dockerfile` (`php:8.5-fpm` + Composer) | none (FastCGI on port 9000, internal) |
| `db`    | `mysql:8.4` | `127.0.0.1:3307` (bound to 127.0.0.1) |
| `worker` | same Dockerfile as `php`, runs `messenger:consume async` | none |
| `scheduler` | same Dockerfile as `php`, runs `messenger:consume scheduler_default` | none |
| `rabbitmq` | `rabbitmq:4.4-management-alpine` | Management UI `http://localhost:15672` (bound to 127.0.0.1); AMQP 5672 internal only |
| `relay` | same Dockerfile as `php`, runs `messenger:consume outbox` (publishes events to RabbitMQ) | none |
| `events-analytics`, `events-notifications` | same Dockerfile as `php`, consume one RabbitMQ queue each | none |
| `redis` | `redis:8.6-alpine` (report cache, rate limiter, locks) | none: `exec redis redis-cli` |
| `dynamodb` | `amazon/dynamodb-local:3.3.2` (DynamoDB emulator, no AWS account) | `http://127.0.0.1:8000` for NoSQL Workbench / AWS CLI |

All services share the `app-network` Docker network and reach each other by service name (`php`, `db`, `rabbitmq`).
Source code is bind-mounted into the `php` container, so edits in VS Code apply immediately.
Database files live in the named volume `db_data`, RabbitMQ's in `rabbitmq_data`, DynamoDB Local's in `dynamodb_data`, Redis's in `redis_data`; all survive container recreation.
All services except `scheduler` have a health check, and startup order is enforced: `db` → `php` → `nginx`; `worker` and `scheduler` wait for `db`.

## Configuration

| File | Committed | Purpose |
|------|-----------|---------|
| `.env.docker.example` | yes | Template of Docker Compose variables (synthetic values) |
| `.env.docker` | **no** | Your local copy: host UID/GID, ports, database credentials |
| `.env` | yes | Symfony defaults (only a placeholder `DATABASE_URL`) |
| `.env.local` | **no** | Local Symfony overrides (`APP_SECRET`) |

The real `DATABASE_URL` is built in `compose.yaml` from the `MYSQL_*` variables in `.env.docker` and passed to the
`php` container as an environment variable. Symfony gives real environment variables priority over `.env` files,
so the credentials are defined in exactly one place.

**Always pass `--env-file .env.docker` to `docker compose`.**

## First-time setup

```bash
# 1. Create your local Docker config and fill in your host UID/GID
cp .env.docker.example .env.docker
sed -i "s/^HOST_UID=.*/HOST_UID=$(id -u)/; s/^HOST_GID=.*/HOST_GID=$(id -g)/" .env.docker

# 2. Create a local Symfony secret
echo "APP_SECRET=$(openssl rand -hex 16)" > .env.local

# 3. Build the PHP image and install dependencies
docker compose --env-file .env.docker build
docker compose --env-file .env.docker run --rm --no-deps php composer install

# 4. Start everything and wait until all health checks pass
docker compose --env-file .env.docker up -d --wait
```

`HOST_UID`/`HOST_GID` make the `php` container run as your WSL user, so files it creates
(`vendor/`, `var/`, generated code) are owned by you and editable without `sudo`.

Run the migrations and create the development users ("Common commands" and "Sign in" below), then open
<http://localhost:8080> in your Windows browser: it redirects to the sign-in page.

## Start, stop, status

```bash
docker compose --env-file .env.docker up -d --wait     # start
docker compose --env-file .env.docker ps               # status and health
docker compose --env-file .env.docker logs -f nginx php db
docker compose --env-file .env.docker stop             # stop, keep containers
docker compose --env-file .env.docker down             # remove containers, KEEP database data
docker compose --env-file .env.docker down -v          # DANGER: also deletes the database volume
```

## Database access (DBeaver on Windows)

Create a MySQL connection with:

| Setting | Value |
|---------|-------|
| Host | `127.0.0.1` |
| Port | `3307` (`MYSQL_PORT` in `.env.docker`) |
| Database | `charging_station_manager` |
| User / password | `app` / `app_dev_password` (root: `root` / `root_dev_password`) |

MySQL keeps its default `caching_sha2_password` authentication. On the first connection DBeaver may report
"Public Key Retrieval is not allowed". Set the driver property `allowPublicKeyRetrieval=true` (local development only).

Command-line client inside the container:

```bash
docker compose --env-file .env.docker exec db mysql -uapp -papp_dev_password charging_station_manager
```

## Common commands

Everything runs inside the containers. Tip: `alias dc='docker compose --env-file .env.docker'`.

```bash
# Symfony console
docker compose --env-file .env.docker exec php php bin/console about
docker compose --env-file .env.docker exec php php bin/console cache:clear
docker compose --env-file .env.docker exec php php bin/console dbal:run-sql "SELECT VERSION()"

# Composer
docker compose --env-file .env.docker exec php composer require <package>
docker compose --env-file .env.docker exec php composer install

# Doctrine migrations (schema is generated from the entities, then reviewed)
docker compose --env-file .env.docker exec php php bin/console doctrine:migrations:diff
docker compose --env-file .env.docker exec php php bin/console doctrine:migrations:migrate
docker compose --env-file .env.docker exec php php bin/console doctrine:schema:validate

# Tests (need the test database, see below)
docker compose --env-file .env.docker exec php php bin/phpunit

# Shell inside the PHP container
docker compose --env-file .env.docker exec php bash

# Rebuild the PHP image after changing docker/php/*
docker compose --env-file .env.docker build php
docker compose --env-file .env.docker up -d --wait
```

If the stack is not running, use `run --rm --no-deps php` instead of `exec php` for commands that do not need the database.

## Test database

Tests run against a separate database, `charging_station_manager_test` (Doctrine appends `_test` in the `test` environment).
The `app` user is not allowed to create it, so do this once per fresh database volume (as MySQL root; names come from the container's own environment):

```bash
docker compose --env-file .env.docker exec db sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "CREATE DATABASE IF NOT EXISTS \`${MYSQL_DATABASE}_test\`; GRANT ALL ON \`${MYSQL_DATABASE}_test\`.* TO \"$MYSQL_USER\"@\"%\";"'
docker compose --env-file .env.docker exec php php bin/console doctrine:migrations:migrate -n --env=test
```

Run the migrate command again after adding new migrations, before running the tests.

## Web interface

With the stack running, open <http://localhost:8080> (redirects to the station list):

| URL | Page |
|---|---|
| `/stations` | list of charging stations |
| `/stations/new` | create a station |
| `/stations/{id}` | details; links to edit and delete |
| `/stations/{id}/edit` | edit (the serial number cannot be changed) |
| `/stations/{id}/delete` | confirmation page, then delete (refused if the station has sessions) |
| `/sessions` | list of charging sessions |
| `/sessions/{id}` | session details; stop form for an active session (the start form is on the station page) |

Everything needs a login (see "Sign in" below). In development, `/_error/404` previews the custom "not found" page. Operators and admins also have `/reports` (sessions, energy and revenue).

## Sign in (web and API)

Create the synthetic development users once (idempotent; the command only runs in the `dev` and `test` environments):

```bash
docker compose --env-file .env.docker exec php php bin/console app:dev-users:create
```

| E-mail | Password | Can |
|---|---|---|
| `viewer@example.test` | `viewer-dev-password` | read everything except reports |
| `operator@example.test` | `operator-dev-password` | + start/stop sessions, edit stations that are not in maintenance, reports |
| `admin@example.test` | `admin-dev-password` | + create/delete stations, edit any station |

These passwords are public and for local development only. **Web:** open <http://localhost:8080/login>. **Swagger UI:** sign in on the web first, then open <http://localhost:8080/api/doc> and use **Authorize** with an API token. **API / Postman / curl:** see [docs/learning/security.md](docs/learning/security.md) (section 7).

## REST API

Versioned JSON API for external consumers. Interactive documentation: <http://localhost:8080/api/doc> (needs a web login); the OpenAPI document is at `/api/doc.json`. Every call needs `Authorization: Bearer <token>`:

```bash
# 1. get a token (valid 1 hour); the answer contains "token"
curl -s -X POST http://localhost:8080/api/v1/auth/token -H 'Content-Type: application/json' \
  -d '{"email":"admin@example.test","password":"admin-dev-password"}'
TOKEN=...   # paste the token

# 2. use it
curl -s 'http://localhost:8080/api/v1/stations?status=active&q=central&sort=-maxPowerKw&page=1&limit=10' -H "Authorization: Bearer $TOKEN"
curl -s 'http://localhost:8080/api/v1/stations?occupancy=charging' -H "Authorization: Bearer $TOKEN"
curl -s -X POST http://localhost:8080/api/v1/stations -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"name":"Demo","serialNumber":"SN-DEMO-1","address":"1 Example Street","maxPowerKw":22,"status":"active"}'
curl -s -X PATCH http://localhost:8080/api/v1/stations/1 -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' -d '{"status":"maintenance"}'

# charging sessions (meter readings in Wh; money in integer cents)
curl -s -X POST http://localhost:8080/api/v1/stations/1/sessions -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' -d '{"meterStartWh":120000}'
curl -s -X POST http://localhost:8080/api/v1/sessions/1/stop -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' -d '{"meterStopWh":145500}'
curl -s http://localhost:8080/api/v1/sessions/1/payment -H "Authorization: Bearer $TOKEN"        # pending, then succeeded + invoice
curl -s 'http://localhost:8080/api/v1/sessions?stationId=1&status=completed' -H "Authorization: Bearer $TOKEN"
curl -s 'http://localhost:8080/api/v1/reports/sessions?from=2026-11-01&to=2026-11-30&groupBy=day' -H "Authorization: Bearer $TOKEN"   # operators and admins

# sign out (revokes the token)
curl -s -X POST http://localhost:8080/api/v1/auth/logout -H "Authorization: Bearer $TOKEN"
```

Errors are `application/problem+json` with a `violations` list for 422. See [ADR-0008](docs/decisions/0008-rest-api-conventions.md) and [docs/learning/rest-api-dto-validation-openapi.md](docs/learning/rest-api-dto-validation-openapi.md).

## Worker, scheduler and payments

Stopping a session creates a payment that the **worker** processes asynchronously (Symfony Messenger, MySQL queue); the **scheduler** runs the recurring jobs (flag sessions that stay active too long, purge expired API tokens). Both are Compose services next to `php`, `nginx` and `db`:

```bash
docker compose --env-file .env.docker up -d worker scheduler     # start (restarts itself after an hour or at 128 MB)
docker compose --env-file .env.docker logs -f worker             # follow payments
docker compose --env-file .env.docker logs -f scheduler          # follow recurring jobs
docker compose --env-file .env.docker restart worker scheduler   # after changing PHP code
docker compose --env-file .env.docker stop worker                # messages wait in MySQL while it is stopped
docker compose --env-file .env.docker exec php php bin/console messenger:stats            # queue sizes
docker compose --env-file .env.docker exec php php bin/console messenger:failed:show      # messages that gave up
docker compose --env-file .env.docker exec php php bin/console messenger:failed:retry --force
docker compose --env-file .env.docker exec php php bin/console debug:scheduler            # jobs and next runs
docker compose --env-file .env.docker exec php php bin/console app:sessions:flag-stale --dry-run
```

Simulated payment outcomes depend on the station's **serial number**: a serial containing `PAY-FLAKY` fails twice then succeeds, `PAY-DECLINE` is declined, `PAY-DOWN` exhausts the retries and lands in the failure transport (replay it with `messenger:failed:retry`); every other serial succeeds. Details, real log excerpts and recovery steps: [docs/learning/messenger-and-payments.md](docs/learning/messenger-and-payments.md) and [docs/learning/console-and-scheduler.md](docs/learning/console-and-scheduler.md). After a deployment or `cache:clear`, restart the worker and the scheduler (a long-running process can crash when the compiled container it loaded is replaced; Docker restarts it automatically).

## RabbitMQ (Task 018)

Stopping a session also writes a `SessionCompleted` event to the MySQL **outbox**; the **relay** publishes it to RabbitMQ, and two consumers update the analytics projection and a (simulated) notification log. How it works, failure behaviour and the hands-on lab: [docs/learning/rabbitmq-and-event-driven.md](docs/learning/rabbitmq-and-event-driven.md). It needs `RABBITMQ_DEFAULT_USER` and `RABBITMQ_DEFAULT_PASS` in `.env.docker` (see `.env.docker.example`); without them **every** `docker compose` command fails, because Compose checks the whole file.

```bash
docker compose --env-file .env.docker up -d --wait rabbitmq                                 # start
# Management UI: http://localhost:15672 (log in with RABBITMQ_DEFAULT_USER / RABBITMQ_DEFAULT_PASS)
docker compose --env-file .env.docker logs -f rabbitmq                                     # broker log
docker compose --env-file .env.docker exec rabbitmq rabbitmq-diagnostics status            # node, version, listeners
docker compose --env-file .env.docker exec rabbitmq rabbitmqctl list_queues name messages  # queues and depth
docker compose --env-file .env.docker restart rabbitmq                                     # broker restart (lab)

docker compose --env-file .env.docker up -d --wait relay events-analytics events-notifications   # event workers
docker compose --env-file .env.docker up -d --scale events-analytics=3 events-analytics          # competing consumers
docker compose --env-file .env.docker exec php php bin/console app:events:status                 # outbox, inbox, projection
docker compose --env-file .env.docker exec php php bin/console app:sim:sessions --count=20       # synthetic load
docker compose --env-file .env.docker exec php php bin/console app:events:measure relay --count=2000
docker compose --env-file .env.docker exec php php bin/console messenger:failed:show --transport=events_failed
docker compose --env-file .env.docker exec php php bin/console messenger:failed:retry <id> --transport=events_failed --force
```

Telemetry experiment (Task 019, run with `--env=prod` so dev logging does not distort numbers; stop the `telemetry` service first (`docker compose --env-file .env.docker stop telemetry`), or the bench finds a competing consumer; failed readings: `messenger:failed:show --transport=telemetry_failed`):

```bash
docker compose --env-file .env.docker exec php php bin/console app:telemetry:bench --mechanism=messenger --workers=4 --env=prod
docker compose --env-file .env.docker exec php php bin/console app:telemetry:bench --mechanism=native --prefetch=50 --skip-store --env=prod
docker compose --env-file .env.docker exec php php bin/console app:telemetry:publish --count=12000 --env=prod   # overload: nacks, exit code 1
docker compose --env-file .env.docker exec rabbitmq rabbitmqctl purge_queue telemetry.meter-readings            # clear the backlog
```

Notification outcomes depend on the station serial: `NOTIFY-FLAKY` fails twice then succeeds, `NOTIFY-DOWN` ends in `events_failed`, `NOTIFY-SLOW` takes 20 s. Run only **one** `relay`. Existing installs: after pulling Task 018, run the migrations. If you created `charging.events` during A2 step 1 (without the alternate exchange), delete that exchange once in the UI before starting the relay, or RabbitMQ refuses the new declaration (`PRECONDITION_FAILED`). After rebuilding or recreating `php` (Task 018 adds ext-amqp), also `docker compose --env-file .env.docker restart nginx`: nginx resolves `php` once at start-up and otherwise answers 502.

The login user is created only on the first start, with an empty `rabbitmq_data` volume; changing the variables later does not change it (change the user in the UI instead). Do not remove the volume (`down -v`): it holds the broker's definitions and messages.

## Live session monitoring (Task 022)

Chargers report meter values of active sessions (`POST /api/v1/sessions/{id}/meter-values`, gateway account `gateway@example.test` from `app:dev-users:create`). The `telemetry` service stores them in DynamoDB; the **Live** page and the session page show them, refreshed every 5 s. Billing is unchanged: it uses the meter value entered at the stop. Details: [Task 022](docs/features/022-live-session-monitoring.md), [ADR-0019](docs/decisions/0019-session-telemetry-in-dynamodb.md), [demo guide](docs/learning/session-monitoring.md).

```bash
docker compose --env-file .env.docker up -d --wait telemetry      # consumer: telemetry queue -> DynamoDB (creates the table)
# Start a session in the UI, then let a simulated charger report for it (every 5 s for 5 minutes, at most 1 hour;
# a second run continues from the latest reading):
docker compose --env-file .env.docker exec php php bin/console app:sim:charge --interval=5 --duration=300
docker compose --env-file .env.docker logs -f telemetry
```

## DynamoDB Local (Task 020)

Meter readings are stored in DynamoDB only (since Task 022); business data stays in MySQL. Everything is local: the keys in `.env` are dummies that DynamoDB Local accepts, nothing talks to AWS. Design and results: [Task 020](docs/features/020-dynamodb-telemetry-store.md), [ADR-0017](docs/decisions/0017-dynamodb-for-telemetry.md).

```bash
docker compose --env-file .env.docker up -d --wait dynamodb
docker compose --env-file .env.docker exec php php bin/console app:dynamodb:setup            # create the table (idempotent)
# Load test: publish synthetic readings (no session); the telemetry service consumes them. To try the native consumer
# instead, stop that service first (both would compete for the same queue).
docker compose --env-file .env.docker stop telemetry
docker compose --env-file .env.docker exec php php bin/console app:telemetry:publish --count=200
docker compose --env-file .env.docker exec php php bin/console app:telemetry:consume-native --idle=3
docker compose --env-file .env.docker start telemetry
# Read them (API, needs a token): GET /api/v1/stations/{id}/readings?limit=20 and .../readings/latest?consistent=true
# Experiments (each on its own lab-* table): query-vs-scan, batch, consistency, concurrency, hot-partition, ttl, pagination
docker compose --env-file .env.docker exec php php bin/console app:dynamodb:lab query-vs-scan
```

With the AWS CLI on Windows (optional): `aws dynamodb scan --table-name csm-telemetry --endpoint-url http://127.0.0.1:8000 --region eu-central-1` with any dummy keys. The readings API needs stations that exist in MySQL; the publisher spreads readings over station ids 1–10.

## Redis (Task 021)

Caches the session report (cache-aside, cleared when a session completes, at most 5 minutes old) and holds the rate limiter state shared by every app instance: login throttling and 120 API calls per minute per user (429 with `Retry-After` beyond that). If Redis is down the API keeps working without limits. Details: [Task 021](docs/features/021-redis-cache-and-rate-limiting.md), [ADR-0018](docs/decisions/0018-redis-cache-and-rate-limiter.md), [guide](docs/learning/redis.md).

```bash
docker compose --env-file .env.docker exec redis redis-cli                 # REDISCLI_AUTH supplies the password; try INFO keyspace
docker compose --env-file .env.docker exec php php bin/console app:redis:lab cache        # also: rate-limit, atomic
docker compose --env-file .env.docker exec php php bin/console cache:pool:invalidate-tags session-report --pool=cache.reports
```

The password is `REDIS_PASSWORD` from `.env.docker` (synthetic default in `compose.yaml`). Tests use Redis database 1. After deploying handler changes, restart the consumers (`restart events-analytics`): running workers keep their old code.

## QA environment (optional, Task 015)

A disposable second copy of the application for the browser QA agent ([docs/qa/README.md](docs/qa/README.md)). It shares nothing with development except the source code (an allowlist of directories, mounted read-only) and never starts with a plain `up`. Every command names the QA services; **never use `down`, `rm` or `-v` with `--profile qa`**, because the profile adds to the default services and would stop the development stack too.

```bash
# Start (builds the PHP image for QA on first use). QA app: http://localhost:8081
docker compose --env-file .env.docker --profile qa up -d --build db-qa php-qa worker-qa nginx-qa
docker compose --env-file .env.docker --profile qa exec php-qa php bin/console doctrine:migrations:migrate -n
docker compose --env-file .env.docker --profile qa exec php-qa php bin/console app:dev-users:create
# Event workflow in QA (in-memory RabbitMQ, after the migrations)
docker compose --env-file .env.docker --profile qa up -d --wait rabbitmq-qa relay-qa events-qa
# Redis in QA (in memory)
docker compose --env-file .env.docker --profile qa up -d --wait redis-qa
# DynamoDB in QA (in memory: create the table again after each start)
docker compose --env-file .env.docker --profile qa up -d --wait dynamodb-qa
docker compose --env-file .env.docker --profile qa exec php-qa php bin/console app:dynamodb:setup
# Live session monitoring in QA (Task 022): the telemetry consumer creates the table itself; restart it with dynamodb-qa
docker compose --env-file .env.docker --profile qa up -d --wait telemetry-qa

# Reset to an empty database: db-qa keeps its data in memory, so restarting it wipes it. Then migrate and create users again.
docker compose --env-file .env.docker --profile qa restart db-qa
# After php-qa was recreated, also restart nginx-qa (it caches the old address and answers 502):
docker compose --env-file .env.docker --profile qa restart nginx-qa

# Stop (nothing is deleted except the in-memory data)
docker compose --env-file .env.docker --profile qa stop db-qa php-qa worker-qa nginx-qa rabbitmq-qa relay-qa events-qa telemetry-qa dynamodb-qa redis-qa
```

- `--profile qa` switches the QA services on; naming them makes sure only they are touched.
- `db-qa` has its own MySQL server and user (synthetic credentials in `compose.yaml`); it has no development data.
- The QA containers sit on the internal network `csm-qa-net`: no internet, no host, no development services. `nginx-qa` is additionally on `csm-qa-edge` only so that port 8081 can be published on `127.0.0.1`.
- The browser agent: `.mcp.json` starts the pinned Playwright MCP image on `csm-qa-net`; the `qa-tester` agent may use 19 browser tools and nothing else. Screenshots go to the git-ignored `qa-evidence/`.

## Quality checks

The same checks run in GitHub Actions (pull requests to `main`, pushes to `main`) and locally in Docker, through Composer scripts:

```bash
docker compose --env-file .env.docker exec php composer ci   # everything, in order (PHPUnit alone takes about 30 seconds)
```

Single checks (`docker compose --env-file .env.docker exec php composer <script>`):

| Script | Check |
|---|---|
| `validate:composer` / `audit:security` | `composer validate --strict` / known vulnerabilities in locked packages |
| `lint:php` | PHP syntax |
| `cs:check` | code style (PHP CS Fixer, read-only); `cs:fix` applies fixes locally |
| `lint:yaml` / `lint:twig` / `lint:container` | YAML, Twig, Symfony service container |
| `stan` | PHPStan level 8 (Symfony and Doctrine extensions) |
| `db:migrate-check` | drops and recreates the **test** database, runs migrations, validates the schema |
| `test` | PHPUnit |

These need the test database setup from the section "Test database" above. `db:migrate-check` only ever drops the test database: a guard script aborts unless the resolved database name ends with `_test`.

## Documentation

- [`docs/ROADMAP.md`](docs/ROADMAP.md): task status and next steps
- [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md): what is implemented today
- [`docs/features/`](docs/features/): requirements, summary and verification per task
- [`docs/decisions/`](docs/decisions/README.md): architecture decision records
- [`docs/learning/`](docs/learning/README.md): interview-oriented guides tied to this code (architecture, Doctrine, locking, REST, Messenger, security, scheduler, MySQL performance, compatibility, AI-assisted development)
- [`.claude/CLAUDE.md`](.claude/CLAUDE.md): permanent instructions for AI agents

## Version control

`composer.lock` and `symfony.lock` are committed so every machine installs identical dependency versions.
Ignored: `vendor/`, `var/`, `.env.docker`, `.env.local`, `.idea/`, `.vscode/`.

## Troubleshooting

- **`permission denied ... docker.sock`**: your user is not in the `docker` group (see Prerequisites).
- **`Set HOST_UID in .env.docker`**: complete step 1 of the setup and pass `--env-file .env.docker`.
- **Port already in use**: change `NGINX_PORT` or `MYSQL_PORT` in `.env.docker`, then run `up -d` again.
- **Files owned by root**: `HOST_UID`/`HOST_GID` were empty or wrong when the container was created. Fix `.env.docker` and recreate.
- **php container unhealthy**: `docker compose --env-file .env.docker logs php`.

## Security notes

All credentials are synthetic and for local development only. Ports are published on `127.0.0.1` only,
containers are unprivileged, and the Docker socket is never mounted into a container.
