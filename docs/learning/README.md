# Learning guides

Short guides tied to **this** project's code (real files, real commands, real measurements). Each one has: a simple explanation, where to look in the code, Laravel comparisons, commands you can run, trade-offs and common mistakes, and interview questions with short answers. Read them with the code open.

| # | Guide | Topics |
|---|---|---|
| 1 | [symfony-architecture-and-di.md](symfony-architecture-and-di.md) | request lifecycle, kernel events, service container, autowiring, environments |
| 2 | [doctrine-orm.md](doctrine-orm.md) | data mapper, entities, relationships and foreign keys, Unit of Work, repositories, migrations |
| 3 | [transactions-and-locking.md](transactions-and-locking.md) | ACID, `SELECT ... FOR UPDATE`, optimistic version column, our concurrency rules |
| 4 | [rest-api-dto-validation-openapi.md](rest-api-dto-validation-openapi.md) | DTOs, validation, serialization, status codes, problem+json, pagination, OpenAPI |
| 5 | [messenger-and-payments.md](messenger-and-payments.md) | messages, handlers, transports, worker, retries, failure transport, idempotency, operations |
| 6 | [events-listeners-subscribers.md](events-listeners-subscribers.md) | EventDispatcher, listener vs subscriber, events vs messages |
| 7 | [security.md](security.md) | firewalls, authenticators, tokens, roles, voters, Swagger UI, Postman |
| 8 | [console-and-scheduler.md](console-and-scheduler.md) | console commands, Scheduler, worker operation |
| 9 | [mysql-performance.md](mysql-performance.md) | indexes, EXPLAIN / EXPLAIN ANALYZE (measured), GROUP BY, N+1 |
| 10 | [docker-ci-deployment.md](docker-ci-deployment.md) | compose services, health checks, CI, from here to production |
| 11 | [legacy-code-and-compatibility.md](legacy-code-and-compatibility.md) | API evolution, expand/backfill/contract migration, safe refactoring |
| 12 | [secure-ai-assisted-development.md](secure-ai-assisted-development.md) | sandbox, permissions, independent review, threats and controls |
| 13 | [pagination-and-search.md](pagination-and-search.md) | offset vs cursor, deterministic sorting, COUNT cost, filesort, leading-wildcard LIKE, sharing the repository and DTO between web and API |
| 14 | [rabbitmq-and-event-driven.md](rabbitmq-and-event-driven.md) | broker vocabulary, exchanges and bindings, dual write, outbox and relay, confirms vs acks, idempotent consumers; prefetch, competing consumers, backpressure; hands-on labs (Tasks 018, 019) |
| 15 | [rabbitmq-interview-questions.md](rabbitmq-interview-questions.md) | 17 interview questions with short answers from what Tasks 018 and 019 built and measured |
| 16 | [dynamodb.md](dynamodb.md) | DynamoDB key design from access patterns, GSI and write sharding, Query vs Scan, conditional writes, optimistic locking, consistency, pagination, TTL; labs and 13 interview Q&A (Task 020) |
| 17 | [redis.md](redis.md) | Redis cache-aside with event-driven invalidation, shared rate limiting and locks, atomic commands, MySQL vs DynamoDB vs Redis, Pub/Sub vs Streams vs RabbitMQ; labs and 12 interview Q&A (Task 021) |
| 18 | [session-monitoring.md](session-monitoring.md) | Live session monitoring end to end: charger endpoint, RabbitMQ, DynamoDB session reads, Redis per-station limit, five-minute demo, trade-offs and questions (Task 022) |

Decisions and the "why": [../decisions/README.md](../decisions/README.md). What exists and what was verified: [../features/](../features/) and [../ROADMAP.md](../ROADMAP.md).

## Suggested study order for the interview (highest value first)
1. **Transactions and locking** (3) and **Messenger and idempotency** (5): the most "senior" topics here; be able to explain *why* the station row is locked, *why* the payment message is written in the same transaction, and what happens on a duplicate delivery.
2. **REST API** (4) and **Security** (7): every Symfony interview asks about validation, status codes (400/401/403/404/409/422), firewalls and voters. Run the Postman steps once yourself.
3. **Doctrine** (2) and **MySQL performance** (9): relationships, N+1, Unit of Work, and the "optimizer ignored my index" story with numbers.
4. **Architecture/DI** (1), **events** (6), **console/scheduler** (8): quick wins; know the vocabulary.
5. **Legacy and compatibility** (11) and **Docker/CI** (10): prepare two concrete stories (the additive `cost` field with a contract test; expand/backfill/contract for `energy_wh`).
6. **AI-assisted development** (12): five minutes on controls, review, and what the AI got wrong.

## A 10-minute demo you can give (all commands in the README)
1. `docker compose --env-file .env.docker up -d --wait worker scheduler` and `app:dev-users:create`.
2. Postman: token as `admin@example.test`; create a station with serial `ST-PAY-FLAKY-001`; start a session; stop it; poll `GET /sessions/{id}/payment` (pending, then succeeded after 3 attempts, with an invoice).
3. `docker compose logs worker`: show the retry delays. Create a `PAY-DOWN` station: show `messenger:stats`, `failed:show`, `failed:retry`.
4. As viewer: try `POST /stations` (403); as operator: start a session but not delete a station.
5. `app:report:explain --env=test --analyze` after `app:perf:seed --env=test`: show the covering index.
6. `composer ci`: PHPStan level 8, all tests (563 on 2026-12-01), migrations on a clean database.

## Questions to ask yourself before Friday (answers are in the guides)
- Why 409 and not 400 for "station already has an active session"?
- Why does the delete lock the station row?
- What if the worker crashes after charging the provider but before committing?
- Why opaque tokens instead of JWT, and when would you switch?
- How does `access_control` differ from a voter, and why both?
- What would break if two schedulers ran?
- Why did MySQL ignore the first index, and what did you measure?
- How do you rename a field in a public API?
- What is wrong with `wrapInTransaction` here?
