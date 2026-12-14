# ADR-0018: Redis for the report cache and the shared rate limiter

- **Status:** Accepted (2026-12-14)
- **Date:** 2026-12-14
- **Task:** [021](../features/021-redis-cache-and-rate-limiting.md)

## Context
The session report runs two aggregate queries on every request, with the same inputs repeating. Login throttling (Task 012) existed but kept its state per server (filesystem); ordinary API calls were not limited at all. Symfony's default pools are per-server (filesystem/APCu): with several `php` instances behind a load balancer, each would count requests separately and keep its own cache.

## Decision
- One Redis server (`redis:8.6-alpine`) for two jobs: the report cache (cache-aside, tag-aware pool, TTL 300 s) and the rate limiter state plus its locks.
- Report cache invalidated by tag when the analytics consumer receives `SessionCompleted` (event-driven); the TTL bounds every other staleness.
- Limits: the existing login throttling (5 per 5 minutes) moves to the shared Redis state; new `api_requests` token bucket 120/min per user id. 429 with `Retry-After`.
- `maxmemory-policy volatile-lru`: only keys with a TTL are evictable; every key we write has one except the cache's tag sets, which must never be evicted. AOF `everysec` so limiter state survives a restart (at most ~1 s lost).
- phpredis extension (`ext-redis`) rather than Predis; `symfony/lock` added for the limiter's lock.

## Consequences
- A Redis outage must not take the API down: the cache falls back to MySQL, both limiters fail open (logged). Login throttling stays lock-free (`lock_factory: null`, as before): Symfony checks it on every bearer-token request, and with a lock a Redis outage made every API call a 500 (found by a test). Connect and read timeouts of 1 s make fail-open fast. Availability over strict limiting.
- Workers: the shared connection (`app.redis_connection`) is reset after every message, so a worker recovers from an outage without a restart (a dead phpredis connection never recovers by itself; found on the dev stack after the merge).
- Reports may be up to 5 minutes stale for payment status changes, about 1 s for new sessions while the consumers run.
- One more stateful service to operate; a single Redis node is a single point of failure for limiting (not for correctness).
- Latest telemetry stays in DynamoDB: no second copy to invalidate.

## Alternatives considered
- DynamoDB or MySQL as limiter storage: possible, but every request would cost a write with higher latency; Redis keeps it in memory.
- Redis Pub/Sub or Streams instead of RabbitMQ: no; RabbitMQ already provides routing, retries and dead letters (comparison in the learning guide).
- HTTP caching (reverse proxy) for the report: needs per-user authorisation handling; cache-aside keeps the logic in the application.
- Predis (pure PHP): no extension build, but slower and one more Composer package.
