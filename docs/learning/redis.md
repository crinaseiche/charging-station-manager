# Redis: cache-aside, shared rate limiting, atomic operations (Task 021)

Everything runs on one local Redis 8.6 in Docker. Results: [Task 021](../features/021-redis-cache-and-rate-limiting.md). Decision: [ADR-0018](../decisions/0018-redis-cache-and-rate-limiter.md).

## Vocabulary (short)
- **Redis**: an in-memory key-value server. Values are strings, hashes, lists, sets, sorted sets, streams. One thread executes commands one at a time, so **each command is atomic**.
- **TTL**: a key's time to live; Redis deletes it when it expires. `TTL key` shows the seconds left (-1 = no expiry).
- **Eviction**: when `maxmemory` is reached, Redis removes keys by a policy. `volatile-lru` = only keys with a TTL, least recently used first.
- **Persistence**: RDB snapshots and/or AOF (append-only log of writes). `appendfsync everysec` = at most ~1 s of writes lost in a crash.
- **Cache-aside**: the application reads the cache; on a miss it loads from the database and writes the cache. The cache never talks to the database itself.
- **Token bucket**: a limiter that holds up to N tokens (the burst) and refills at a steady rate; each request takes one.

## What was built
```
GET /api/v1/reports/sessions ─► CachedSessionReports ─► Redis GET  ──hit──► response (X-Cache: HIT)
                                        └──miss──► SessionReportService (2 SQL aggregates) ─► Redis SET EX 300 + tag
POST stop ─► outbox ─► relay ─► RabbitMQ ─► events-analytics: InvalidateReportCacheHandler ─► invalidateTags(session-report)
every authenticated /api/v1 call ─► ApiRateLimitListener ─► token bucket "user-<id>" in Redis, under a Redis lock ─► 429 + Retry-After
login throttling (existing, Task 012) ─► same Redis pool, now shared by every instance; lock-free (`lock_factory: null`), fails open
```
Who does what: **Redis** stores keys with TTL and executes commands atomically. **Symfony** provides the cache pools (`RedisTagAwareAdapter`, tags), the RateLimiter component (policies, storage, lock) and the Lock component (`RedisStore`). **We** chose what to cache, the key, the invalidation event, the limits and the failure behaviour.

## Labs
1. **Cache-aside.** `docker compose --env-file .env.docker exec php php bin/console app:redis:lab cache`. Observe miss vs hit time, the TTL (300 s) and that invalidation forces a miss. (It also clears the real dev report cache: harmless.) Then call the report API twice and compare the `X-Cache` header.
2. **Event-driven invalidation.** Run the lab once (a report stays cached), check `exec redis redis-cli --scan --pattern "*session-report.*"`, run `app:sim:sessions --count=1`, wait 2-4 s, scan again: the key is gone.
3. **Shared limit.** `app:redis:lab rate-limit --workers=8`: 8 processes = 8 app instances, limit 50.
4. **Atomicity.** `app:redis:lab atomic --workers=8`: GET+SET vs `INCR` vs a lock.
5. **Inspect.** `exec redis redis-cli` then `INFO keyspace`, `TTL <key>`, `CONFIG GET maxmemory-policy`, `MONITOR` (shows every command; stop with Ctrl-C).
6. **Outage.** `stop redis`, call the report API with a token: it should still answer (fail open; the report comes from MySQL), with no `X-RateLimit-*` headers. `start redis`. Verified by the agent on the dev stack (feature doc, Verification): all calls 200 during the outage, limits back afterwards. Observe in `logs events-analytics`: a warning per event during the outage, a clean invalidation on the first event after `start`. Then `redis-cli --scan --pattern "*session-report.*"`: a report cached before the outage may survive it, stale until its TTL.

## Behaviour worth knowing (verified here)
- Symfony's login throttling peeks at its limiter on **every** authentication of the firewall, bearer tokens included. With a lock (the default once symfony/lock is installed), a Redis outage made every API call a 500 (found by a test); `lock_factory: null` keeps it lock-free, as before.
- Default phpredis timeouts are 30 s (connect) and 60 s (read): a hanging Redis held a request 30.03 s, with `?timeout=1&read_timeout=1` 1.00 s. Fail-open is only as fast as the timeout.
- A long-running worker that lost Redis during an outage kept failing ("went away") after Redis came back: a failed reconnect leaves the phpredis object dead. The connection service is reset after each message (`kernel.reset`), so the next message reconnects.
- Long-running workers keep the code they started with: the new invalidation handler ran only after `restart events-analytics`. Deploys must restart workers (`messenger:stop-workers`).
- Tag sets of `RedisTagAwareAdapter` have no TTL: the eviction policy must be `noeviction` or `volatile-*` (an `allkeys-*` policy could evict a tag set and break invalidation).
- Tests use Redis database 1 so they never touch development data (database 0).

## Comparison: MySQL, DynamoDB, Redis (as used here)
| | MySQL (InnoDB) | DynamoDB | Redis |
|---|---|---|---|
| Data model | tables, joins, SQL | items by partition + sort key | keys with typed values |
| Persistence | durable (redo log, fsync on commit) | durable, replicated (AWS) | in memory; RDB/AOF optional, may lose ~1 s |
| Consistency | ACID transactions | per item; strong or eventual reads | single node: each command atomic; replicas async |
| Latency here | report miss ~34-42 ms (2 aggregates) | ~ms per call (emulator) | cache hit ~0.12 ms |
| Scaling | vertical + read replicas | partitions, managed | memory-bound; cluster shards keys |
| Concurrency tool | row locks, versions | condition expressions | atomic commands, `SET NX` locks, Lua |
| Used for | business data, reports | telemetry readings | cache, limiter state, locks |

## Redis Pub/Sub vs Redis Streams vs RabbitMQ (documented only, not built)
- **Pub/Sub**: fire-and-forget fan-out. A subscriber that is offline misses the message; no acks, no retries. Fits live notifications, not business events.
- **Streams** (`XADD`, consumer groups, `XREADGROUP`, `XACK`, `XPENDING`/`XCLAIM`): a persisted log with acknowledgements and redelivery of pending messages; bounded with `MAXLEN`. Comparable to a Kafka-like log; no routing, no dead-letter exchange, retries are yours to code.
- **RabbitMQ** (Task 018): exchanges and bindings (routing), per-consumer queues, publisher confirms, quorum queues, dead-lettering, Messenger retries. Kept for events because it already provides what Streams would need code for. Symfony Messenger also has a Redis transport (on Streams) if that trade-off ever fits.

## Interview questions (short answers)
**1. Why cache the report and not everything?** It is two aggregate queries per request with repeated inputs, and a few minutes of staleness is acceptable for a report. Entities that change on every request would only add invalidation work.

**2. How does cache-aside work and what can go wrong?** Read cache → miss → load DB → write cache with TTL. Races: a reader computes from old data while a writer invalidates, then stores the old result: stale until the TTL. Stampede: many misses at once all hit the DB (Symfony's `get()` recomputes probabilistically before expiry and serialises computation with local `flock` files: per server, not across instances).

**3. How do you invalidate?** Event-driven: the `SessionCompleted` event (already on RabbitMQ) triggers `invalidateTags`. Tags remove every period/grouping at once. The TTL is the safety net for changes no event announces (a payment succeeding later) and for missed events.

**4. Why must rate-limit state be shared?** Measured: 8 processes with per-process memory accepted 400 requests for a limit of 50. With Redis they share one count.

**5. Why a lock as well?** Shared state alone accepted 153 for a limit of 50: two processes read the same count and both write it back. Under a Redis lock exactly 50, at about 3x the time.

**6. What is atomic in Redis?** Every single command (`INCR`, `SET NX EX`, `HINCRBY`). Read-modify-write across two commands is not: 8 processes lost 3038 of 4000 increments with GET+SET, none with `INCR`. Multi-step logic: Lua scripts or `MULTI`/`WATCH`.

**7. How do you build a distributed lock?** `SET key token NX PX ttl`; release only if the value is still your token (Lua). The TTL frees it when the holder dies. Symfony Lock's `RedisStore` does this. Caveat: a single Redis node is a single point of failure; a lock is safe only within its TTL.

**8. What happens when Redis is down?** Here: fail open. Reports come from MySQL (the adapter logs and computes), the API limiter and login throttling allow requests after at most the 1 s timeout. Trade-off: no throttling, including password guessing, during the outage; failing closed only for password logins would be the stricter option. The alternative, fail closed, takes the API down with the cache.

**9. Persistence and eviction choices?** AOF `everysec`: limiter state survives a restart, at most ~1 s lost. `volatile-lru` with `maxmemory 128mb`: only keys with TTL are evicted; all our keys have one except the tag sets, which must not be evicted.

**10. Redis vs DynamoDB for "latest reading per station"?** DynamoDB already answers it with one GetItem by key; a Redis copy would add a second store to keep in sync. Redis would fit if the read rate were far higher than DynamoDB's cost or latency allows.

**11. Redis Streams instead of RabbitMQ?** Possible for simple queues (consumer groups, acks, pending lists), but routing, dead-lettering and retry delays would be our code. RabbitMQ gives them natively and Messenger supports both.

**12. What would production need?** A managed or replicated Redis (Sentinel or cluster) with TLS and ACL users instead of one password, memory and eviction alarms, separate instances or databases for cache and limiter (different eviction needs), and worker restarts in the deploy pipeline.
