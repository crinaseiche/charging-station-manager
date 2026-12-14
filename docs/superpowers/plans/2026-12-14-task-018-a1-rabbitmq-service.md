# Task 018 slice A1 – RabbitMQ service in Docker: Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Run a RabbitMQ broker with its Management UI in the development Docker stack, so the user can learn exchanges, queues, bindings and routing keys by hand before any application code uses it.

**Architecture:** One new Compose service `rabbitmq` on `app-network`, with data in a named volume and the Management UI published on `127.0.0.1` only. The application does not connect to it yet: no PHP, Messenger, QA or CI change in this slice.

**Tech Stack:** Docker Compose, `rabbitmq:4.4-management-alpine` (RabbitMQ 4.4, in community support until 2027-07-31; latest patch 4.4.1 on 2026-12-14).

**Spec:** [docs/features/018-rabbitmq-event-workflow.md](../../features/018-rabbitmq-event-workflow.md), [ADR-0015](../../decisions/0015-rabbitmq-with-outbox-relay.md).

## Global Constraints
- Ports on `127.0.0.1` only. The UI is `RABBITMQ_MANAGEMENT_PORT` (default 15672). AMQP 5672 is **not** published: only containers on `app-network` reach it.
- Synthetic credentials only. Real values live in `.env.docker` (git-ignored, never read or edited by the agent); `.env.docker.example` gets placeholders.
- No privileged containers, no Docker socket mounts.
- `composer ci` must stay green. No `docker compose down`, `rm` or `-v`.
- Docker Compose commands are run alone (no pipes or chaining; see the README).

## Scope change vs the design (recorded in the feature doc)
`ext-amqp`, `symfony/amqp-messenger`, the QA broker and the CI changes move from A1 to **A2**, the first slice that uses them. A1 adds only what the hands-on UI lab needs (YAGNI).

## Review Focus
1. **Lost broker data after recreation.** RabbitMQ stores its data under its node name, which comes from the hostname. Without a fixed `hostname`, a recreated container gets a new random hostname and the definitions in the volume become invisible. Pin `hostname: rabbitmq`; verify in Task 1, Step 5.
2. **Missing variables in an existing `.env.docker`.** The user's file predates these variables. `${VAR:?message}` must make `up` fail with a clear message instead of starting with defaults.
3. **The `guest` user.** By default RabbitMQ only allows `guest` from localhost *inside* the container, so a UI login through the published port fails. Credentials are set via `RABBITMQ_DEFAULT_USER` / `RABBITMQ_DEFAULT_PASS`.
4. **Port collision.** If 15672 is in use on the host, `RABBITMQ_MANAGEMENT_PORT` overrides it.
5. **`docker compose up -d` starting the QA profile.** It must not: `rabbitmq` has no profile and the QA services keep theirs.

---

### Task 1: `rabbitmq` Compose service

**Files:**
- Modify: `compose.yaml` (new service after `db`, new volume `rabbitmq_data`)
- Modify: `.env.docker.example` (new block)

**Interfaces:**
- Produces (used by A2): host `rabbitmq`, AMQP port `5672` on `app-network`, vhost `/`, credentials `${RABBITMQ_DEFAULT_USER}` / `${RABBITMQ_DEFAULT_PASS}`.

- [ ] **Step 1: Add the variables to `.env.docker.example`**
```
# RabbitMQ (Task 018). Management UI on 127.0.0.1 only; AMQP (5672) is reachable only inside the Docker network.
RABBITMQ_MANAGEMENT_PORT=15672
RABBITMQ_DEFAULT_USER=app
RABBITMQ_DEFAULT_PASS=rabbit_dev_password
```

- [ ] **Step 2: Add the service to `compose.yaml`** with a comment block in the file's style (what it is, the commands to follow it).
  - `image: rabbitmq:4.4-management-alpine`, `hostname: rabbitmq`
  - `environment`: `RABBITMQ_DEFAULT_USER: ${RABBITMQ_DEFAULT_USER:?Set RABBITMQ_DEFAULT_USER in .env.docker}`, same for `_PASS`
  - `ports: "127.0.0.1:${RABBITMQ_MANAGEMENT_PORT:-15672}:15672"`
  - `volumes: rabbitmq_data:/var/lib/rabbitmq`, `networks: [app-network]`
  - `healthcheck: ["CMD", "rabbitmq-diagnostics", "-q", "ping"]`, interval 10s, timeout 5s, retries 10, start_period 30s
  - No `depends_on` from other services yet (A2 adds them).

- [ ] **Step 3: User adds the variables to `.env.docker`** (the agent cannot read or edit it). Copy the block from Step 1.

- [ ] **Step 4: Start and check health**
  - Run: `docker compose --env-file .env.docker up -d rabbitmq`
  - Run: `docker compose --env-file .env.docker ps rabbitmq`
  - Expected: `healthy` within about 30 s.

- [ ] **Step 5: Check that the node name and data survive recreation**
  - Run: `docker compose --env-file .env.docker exec rabbitmq rabbitmq-diagnostics status`
  - Expected: node `rabbit@rabbitmq`.
  - In the UI, create a durable queue `a1.persist-check`.
  - Run `docker compose --env-file .env.docker up -d --force-recreate rabbitmq`.
  - Expected: the queue still exists.
  - The user deletes it afterwards in the UI.

- [ ] **Step 6: Check that other services are unaffected**
  - Run: `docker compose --env-file .env.docker exec php composer ci`
  - Expected: green, same test count as `main` (565).

### Task 2: Documentation and lab guide

**Files:**
- Modify: `README.md` (section "RabbitMQ": start, UI URL, credentials from `.env.docker`, logs, no `down -v`)
- Modify: `docs/ARCHITECTURE.md` (topology line, service row "not used by the application yet (Task 018 A2)", volume)
- Create: `docs/learning/rabbitmq-and-event-driven.md` (concepts covered in the conversation, condensed; the A1 lab; placeholders for A2–A4 marked Planned)
- Modify: `docs/learning/README.md` (link), `docs/features/018-rabbitmq-event-workflow.md` (status In progress, A1 summary, scope change, actual verification), `docs/ROADMAP.md` (row status)

- [ ] **Step 1:** Write the A1 lab in the learning guide, one exercise per heading. Each exercise has: what to do, where, what to observe, and why.
  1. Log in to the UI and read the Overview (node, ports, default exchanges).
  2. Create a queue and publish/get through the default exchange.
  3. Topic exchange, two queues, bindings: one publish gives two copies.
  4. Unroutable routing key: silently dropped.
  5. Wildcard binding `session.*`.
  6. Durable vs transient queue, persistent vs non-persistent message: restart the broker and see what survives.
  7. Clean up.
- [ ] **Step 2:** Update README, ARCHITECTURE, the learning index, the feature doc and ROADMAP. Check the line limits (ROADMAP 60, ARCHITECTURE 120, feature doc 100).
- [ ] **Step 3:** Run `composer ci` again to confirm nothing else broke, and record the actual results in the feature doc.
- [ ] **Step 4:** Present for review. The user runs the lab exercises one at a time. No commit or push without approval.
