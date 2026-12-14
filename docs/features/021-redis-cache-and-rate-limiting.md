# Task 021 – Redis: cache-aside for reports and a shared rate limiter

- **Status:** In progress (design 2026-12-14; branch `feature/task-021-redis`, stacked on Task 020)
- **Branch / commit:** `feature/task-021-redis`
- **Decisions:** [ADR-0018](../decisions/0018-redis-cache-and-rate-limiter.md)

## Requirements
A focused, practical Redis task (local Docker only): cache-aside with invalidation and TTL; Symfony Rate Limiter state shared by several application instances; atomic operations and distributed locking; fast access to the latest telemetry only if appropriate. Compare Redis, DynamoDB and MySQL; compare Redis Pub/Sub, Redis Streams and RabbitMQ in docs only (no second messaging system). Priority: caching and distributed rate limiting. No overengineering.

## Analysis (which use cases fit)
| Candidate | Decision | Why |
|---|---|---|
| Session report (`/api/v1/reports/sessions`, web report) | **cache-aside** | Two aggregate queries per request, identical inputs repeat, minutes of staleness acceptable for a report |
| `POST /api/v1/auth/token` | **rate limit** per IP + e-mail | Password guessing target; today unlimited |
| Every authenticated API call | **rate limit** per user (token bucket) | Fair use; state must be shared by all `php` instances behind nginx |
| Counters, locks | **lab only** | Show `INCR` vs read-modify-write and `symfony/lock` across processes |
| Latest telemetry per station | **not built** | DynamoDB already answers it with one GetItem (Task 020); a Redis copy would be a second cache to invalidate for no measured need |

## Design
- `redis` service (`redis:8.6-alpine`, AOF `everysec`, `maxmemory 128mb`, `maxmemory-policy volatile-lru`: only keys with a TTL may be evicted; all our keys have one). Password from `REDIS_PASSWORD` (synthetic default). QA: `redis-qa` in memory; CI service.
- PHP `ext-redis` (phpredis, PECL) in the image. New Composer dependency: `symfony/lock` (the rate limiter needs a lock to be correct across instances).
- **Cache-aside:** pool `cache.reports` (Redis, tag-aware, default lifetime 300 s). `CachedSessionReports::reportFor()` resolves the period, then `$cache->get(key, compute)`: a miss computes from MySQL and stores, a hit returns the copy. Key = period + grouping. Invalidation: tag `session-report`, invalidated by a new handler on the analytics queue when `SessionCompleted` arrives (event-driven, about 1 s after the stop); the TTL bounds staleness for everything else (payment status, consumer down).
- **Rate limiting:** `framework.rate_limiter` with `cache_pool: cache.rate_limiter` on Redis and `lock_factory` on Redis. `api_login`: sliding window, 5 per minute per IP + e-mail → 429 with `Retry-After`. `api_requests`: token bucket 120 per minute per user, burst 120, checked by a request listener on `/api/v1` (after authentication) → 429 + `X-RateLimit-*` headers. Tests use array pools (fresh per test).
- **Lab** `app:redis:lab`: `cache` (miss vs hit timing, key TTL, invalidation), `rate-limit` (N processes as N instances: per-process memory vs shared Redis, with and without lock), `atomic` (GET+SET vs INCR vs lock).
- **Docs:** comparison MySQL / DynamoDB / Redis and Pub/Sub / Streams / RabbitMQ in the learning guide.

## Implementation summary
*Filled in after implementation.*

## Verification
*Actual results only.*

## Known limitations / follow-ups
*Filled in after implementation.*
