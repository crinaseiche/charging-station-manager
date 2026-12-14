# Task 021 – Redis: cache-aside for reports and a shared rate limiter

- **Status:** In progress. Implemented and verified 2026-12-14 on `feature/task-021-redis` (stacked on Task 020); code review pending; user lab pending.
- **Branch / commit:** `feature/task-021-redis`
- **Decisions:** [ADR-0018](../decisions/0018-redis-cache-and-rate-limiter.md)

## Requirements
A focused, practical Redis task (local Docker only): cache-aside with invalidation and TTL; Symfony Rate Limiter state shared by several application instances; atomic operations and distributed locking; fast access to the latest telemetry only if appropriate. Compare Redis, DynamoDB and MySQL; compare Redis Pub/Sub, Redis Streams and RabbitMQ in docs only (no second messaging system). Priority: caching and distributed rate limiting. No overengineering.

## Analysis (which use cases fit)
| Candidate | Decision | Why |
|---|---|---|
| Session report (`/api/v1/reports/sessions`, web report) | **cache-aside** | Two aggregate queries per request, identical inputs repeat, minutes of staleness acceptable for a report |
| Login throttling (exists since Task 012, 5 per 5 min) | **move its state to Redis** | On the filesystem each instance counted alone |
| Every authenticated API call | **rate limit** per user (token bucket) | Fair use; state must be shared by all `php` instances behind nginx |
| Counters, locks | **lab only** | Show `INCR` vs read-modify-write and `symfony/lock` across processes |
| Latest telemetry per station | **not built** | DynamoDB already answers it with one GetItem (Task 020); a Redis copy would be a second cache to invalidate for no measured need |

## Design
- `redis` service (`redis:8.6-alpine`, AOF `everysec`, `maxmemory 128mb`, `maxmemory-policy volatile-lru`: only keys with a TTL may be evicted; all our keys have one except the tag sets, which must stay). Password from `REDIS_PASSWORD` (synthetic default). QA: `redis-qa` in memory; CI service.
- PHP `ext-redis` (phpredis, PECL) in the image. New Composer dependency: `symfony/lock` (the rate limiter needs a lock to be correct across instances).
- **Cache-aside:** pool `cache.reports` (Redis, tag-aware, default lifetime 300 s). `CachedSessionReports::reportFor()` resolves the period, then `$cache->get(key, compute)`: a miss computes from MySQL and stores, a hit returns the copy. Key = period + grouping. Invalidation: tag `session-report`, invalidated by a new handler on the analytics queue when `SessionCompleted` arrives (event-driven, about 1 s after the stop); the TTL bounds staleness for everything else (payment status, consumer down).
- **Rate limiting:** pool `cache.rate_limiter` on Redis (used by the existing login throttling and the new limiter), locks from `lock.factory` on Redis. `api_requests`: token bucket 120 per minute per user id, burst 120, checked by a request listener on `/api/v1` after authentication → 429 + `Retry-After`, `X-RateLimit-*` headers. Fail open when Redis is unreachable.
- **Lab** `app:redis:lab`: `cache` (miss vs hit timing, key TTL, invalidation), `rate-limit` (N processes as N instances: per-process memory vs shared Redis, with and without lock), `atomic` (GET+SET vs INCR vs lock).
- **Docs:** comparison MySQL / DynamoDB / Redis and Pub/Sub / Streams / RabbitMQ in the learning guide.

## Implementation summary
- `redis` service (`redis:8.6-alpine`, AOF everysec, `maxmemory 128mb`, `volatile-lru`, password via `REDISCLI_AUTH`, volume `redis_data`, no host port); `redis-qa` in memory; CI service. phpredis 6.3.0 in the PHP image; `symfony/lock` 7.4 (Redis store via `LOCK_DSN`).
- `config/packages/cache.yaml` (pools `cache.reports` tag-aware 300 s, `cache.rate_limiter`), `rate_limiter.yaml` (`api_requests`), `lock.yaml`; tests use Redis database 1 and an in-memory `cache.reports`.
- `App\Report\CachedSessionReports` (cache-aside, used by the API and web report; `X-Cache: HIT|MISS` on the API), `InvalidateReportCacheHandler` (on `events_analytics`, next to the projection), `ApiRateLimitListener`; login throttling with `lock_factory: null`; Redis DSNs with `timeout=1&read_timeout=1`.
- `app:redis:lab cache|rate-limit|atomic`. Docs: ADR-0018, [learning guide](../learning/redis.md) with comparisons and Q&A.
- Tests: `CachedSessionReportsTest` (5), `ApiRateLimitTest` (3), `SharedRateLimiterTest` (2), `ApiRateLimitFailOpenTest` (2); group `redis` skips without Redis unless `REQUIRE_REDIS_TESTS=1` (CI).

## Verification
2026-12-14, by the agent, local Docker (dev env): `composer ci` green, 628 tests, 2337 assertions. All app containers healthy after the rebuild; QA: `redis-qa` reachable from `php-qa`, rate-limit lab same pattern (200 / 94 / 50).

| Experiment (`app:redis:lab`) | Result |
|---|---|
| `cache` (report, last 30 days) | miss 33.8-41.6 ms, hit 0.12 ms (100 hits, all hits), TTL 300 s, miss again after `invalidateTags` |
| `rate-limit`, 4 processes × 100, limit 50 | memory 200 accepted, Redis without lock 92, Redis with lock **50** |
| same, 8 processes | memory 400, without lock 153, with lock **50** (0.99 s vs 0.28 s) |
| `atomic`, 4 × 500 | GET+SET 735 of 2000 (1265 lost), `INCR` 2000, lock 2000 (1.3 s vs 0.2 s) |
| same, 8 × 500 | GET+SET 962 of 4000, `INCR` 4000, lock 4000 (2.5 s vs 0.3 s); times include starting the PHP processes |
| event-driven invalidation | report cached → `app:sim:sessions --count=1` → key gone within 4 s (after restarting the consumer, see below) |
| Redis hanging (unroutable address, connect) | 30.03 s with the defaults, 1.00 s with `timeout=1` |
| Redis stopped on the dev stack (`stop redis`, after the merge to `main`) | token, stations, report, web login, session start/stop all 200; no `X-RateLimit-*`; report `MISS` from MySQL; 0.08-0.39 s (name lookup fails fast); consumers project and ack, invalidation logged as a warning |
| `start redis` | limits and `HIT` back; the report cached before the outage survived (AOF) and was stale (226 s TTL left: invalidations during the outage are lost) |
| Redis unreachable (tests, closed port) | API 200 without limit headers; login works, 6 wrong passwords not throttled; report computed from MySQL |

Findings: (1) login throttling peeks at its limiter on every bearer-token request, so a Redis outage made every API call a 500 (`LockAcquiringException`); first fixed with a decorator, after the review by `lock_factory: null` (lock-free, as before Task 021); (2) the running analytics worker ignored the new handler until restarted; (3) the first tests wrote into the dev Redis (database 0), now database 1, leftovers removed; (4) integration check after the merge: after `stop`/`start redis` the analytics worker kept failing ("Redis server went away") until restarted: a failed reconnect leaves the phpredis object dead. Fix: the connection is the service `app.redis_connection`, tagged `kernel.reset`, so Messenger drops it after each message; verified live (invalidation fails during the outage, works on the first event after `start`, no restart) and by `RedisWorkerReconnectTest`. Cost: workers reconnect per message that uses Redis.

## Known limitations / follow-ups
- Not measured: report latency under concurrent load, the limiter's overhead per request (login throttling + `api_requests` = several Redis round trips and one lock per API call). A hanging (not stopped) Redis was measured only at connect level.
- After an outage, reports cached before it can be stale for up to 300 s (their invalidations were lost); `cache:pool:invalidate-tags session-report` clears them at once.
- Fail open: during a Redis outage neither login nor API calls are throttled. Single Redis node: no HA; cache and limiter share one instance and one eviction policy.
- Cache-aside race: a report computed from pre-commit data can be stored after the invalidation and stay stale up to 300 s. Payment changes are not announced: paid amounts may be 300 s old.
- Cached reports outlive a deploy for up to 300 s (`cache:clear` does not clear Redis pools): run `cache:pool:invalidate-tags session-report` after a change to the report. `X-RateLimit-Reset` is the Unix time of the next free token, not of a full bucket.
- The web report shows no hit/miss marker. Latest telemetry is not cached (DynamoDB GetItem suffices).
