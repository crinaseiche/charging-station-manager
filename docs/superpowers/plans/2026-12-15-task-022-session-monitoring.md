# Live Session Monitoring Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Operators watch active charging sessions live (energy so far, latest reading, chart, history) from readings that chargers post, stored only in DynamoDB.

**Architecture:** Charger → `POST /api/v1/sessions/{id}/meter-values` (validates against the MySQL session, Redis per-station limit) → RabbitMQ `telemetry` → consumer → DynamoDB (existing keys + `sessionId`). A `SessionMonitoring` read model combines the MySQL session with DynamoDB readings for web pages (polled every 5 s, Chart.js) and the API.

**Tech Stack:** Symfony 7.4, PHP 8.5, Messenger + AMQP, async-aws DynamoDB, symfony/rate-limiter on Redis, Stimulus + AssetMapper, Chart.js.

**Spec:** `docs/superpowers/specs/2026-12-15-session-monitoring-design.md`

## Global Constraints
- MySQL stays the source of truth; readings never change billing or block a stop.
- PHPStan level 8, `composer ci` in Docker green; strict types; API errors as problem+json (existing handlers).
- No new PHP dependency; one JS dependency (chart.js via `importmap:require`).
- Per-station limit `meter_values`: token bucket, limit 20, rate 30 per minute, Redis, lock, fail open, 429 + Retry-After.
- Stale warning after 120 s without a reading on an active session; reading may be at most 60 s in the future.
- Chart series capped at the newest 500 readings of the session.

## Review Focus
1. Reading for a completed session (late delivery after stop) → 409 at ingestion; a reading already queued is still stored but only shown for its own session (sessionId filter).
2. Station whose `LATEST` belongs to a previous session → overview/monitoring must not show it for the new session.
3. DynamoDB down while viewing a session page → page renders, monitoring JSON 503, UI shows "Telemetry unavailable".
4. Session with no readings yet → energy so far `null`, chart empty, no division by zero for power.
5. Viewer/operator token posting meter values → 403; gateway token on any other API route → 403.

---

### Task 1: Remove the MySQL telemetry path
**Files:** delete `src/Entity/MeterReading.php`, `src/Telemetry/MeterReadingStore.php`, `src/Telemetry/ConfiguredMeterReadingSink.php`, `tests/Telemetry/ConfiguredMeterReadingSinkTest.php`; create migration dropping `meter_reading` (down recreates it as in `Version20261214112619`); modify `DynamoMeterReadingStore` (`#[AsAlias(MeterReadingSink::class)]`, honours `TELEMETRY_SKIP_STORE`), `BenchTelemetryCommand` (drop `--sink`; progress from DynamoDB count or queue drain), `MeasureEventsCommand` (remove `telemetry` stage or read DynamoDB), `MeterReadingSink`/`MeterReadingRules` docblocks, `.env` (remove `TELEMETRY_SINK`), `tests/Support/CleansDatabase.php`, `tests/Messaging/TelemetryTest.php` (assert via DynamoDB store, group `dynamodb`).
- [ ] Update tests first, run, see failures; implement; `composer ci` green; commit.

### Task 2: Session-aware readings in DynamoDB
**Interfaces (produces):**
- `MeterReadingReported(string $readingId, int $stationId, int $meterWh, string $measuredAt, ?int $sessionId = null)`.
- Items and the `LATEST` item store `sessionId` (N) when present.
- `TelemetryReadings::forSession(int $stationId, int $sessionId, \DateTimeImmutable $from, \DateTimeImmutable $to, int $limit = 500): list<array{readingId,meterWh,measuredAt}>` oldest first (Query newest-first with Limit, FilterExpression on `sessionId`, follow pages until `$limit` items, reverse).
- `TelemetryReadings::latestForStations(list<int> $stationIds): array<int, array{readingId,meterWh,measuredAt,sessionId:?int}>` via BatchGetItem (chunks of 100, retry UnprocessedKeys).
- [ ] Tests in `DynamoMeterReadingStoreTest`/new `SessionReadingsTest` (group dynamodb): sessionId stored; forSession excludes other sessions and readings outside the window; returns oldest first and caps; latestForStations returns sessionId and omits stations without readings. Implement; commit.

### Task 3: Ingestion endpoint, gateway role, per-station limit
**Files:** create `src/Api/MeterValueInput.php` (readingId `/^[A-Za-z0-9-]{1,36}$/`, meterWh int ≥ 0, measuredAt ATOM), `src/Telemetry/MeterValueIngestion.php` (`accept(ChargingSession $s, MeterValueInput $in): void`, throws ConflictException / ValidationFailedException, dispatches; TransportException → ServiceUnavailableHttpException), `src/Controller/Api/V1/MeterValueController.php` (`POST /api/v1/sessions/{id<\d+>}/meter-values`, 202, OpenAPI), `src/EventListener/MeterValueRateLimitListener.php` (or inside controller: limiter `meter_values` keyed `station-<id>`); modify `config/packages/rate_limiter.yaml`, `config/packages/security.yaml` (`ROLE_CHARGE_POINT` rule before the generic `/api/v1` rule; generic rules must not let the gateway read anything: add `- { path: ^/api/v1, roles: ROLE_VIEWER }` stays, gateway lacks ROLE_VIEWER), `ApiRateLimitListener` (skip users with ROLE_CHARGE_POINT), `CreateDevUsersCommand` (`gateway@example.test` / `gateway-dev-password`, ROLE_CHARGE_POINT).
- [ ] Tests `tests/Api/V1/MeterValueApiTest.php`: 202 + one message on in-memory `telemetry` with sessionId; 404 unknown; 409 completed; 422 below meterStart, before start, > 60 s future, bad readingId, extra field; 401 anonymous; 403 operator; gateway 403 on `GET /api/v1/stations`; 429 after the per-station limit (test limit 3) with Retry-After. Implement; commit.

### Task 4: SessionMonitoring read model + API
**Interfaces:** `App\Monitoring\SessionMonitoring::forSession(ChargingSession $s): SessionMonitor`, `::activeOverview(): list<LiveSessionRow>`; throws `TelemetryUnavailableException` on reachability errors (same classification as `TelemetryController::unavailable`). `SessionMonitor` (readonly): sessionId, status, meterStartWh, latestMeterWh?, latestAt?, energySoFarWh?, powerKw? (last two readings), secondsSinceLastReading?, stale (active && > 120 s, or active && no reading after 120 s from start), series list<{t, kWh}>, readings (newest first, max 50), comparison? {meterStopWh, lastReadingWh, differenceWh} for completed sessions with readings. API `GET /api/v1/sessions/{id}/monitoring` (viewer+), 503 problem when unavailable.
- [ ] Unit tests with a fake reader (interface `SessionReadings` implemented by TelemetryReadings) for energy, power, stale, no readings, comparison, previous-session LATEST ignored; API test (group dynamodb) end to end. Implement; commit.

### Task 5: Web UI
**Files:** `src/Controller/LiveSessionController.php` (`/sessions/live`, `/sessions/live.json`, `/sessions/{id}/monitoring.json`, ROLE_VIEWER), templates `session/live.html.twig`, `session/_monitoring.html.twig` included in `show.html.twig`, nav link "Live", `assets/controllers/session_monitor_controller.js` and `live_sessions_controller.js` (poll 5 s, stop polling when session completed, show "Telemetry unavailable" on 503), Chart.js via `importmap:require chart.js`, CSS.
- [ ] Web tests (`tests/Controller/LiveSessionControllerTest.php`): pages render for viewer, JSON shapes, 503 JSON when DynamoDB down (override endpoint), anonymous redirected. Implement; commit.

### Task 6: Charger simulator
**Files:** `src/Command/SimulateChargingCommand.php` `app:sim:charge [--session=] [--interval=5] [--duration=300] [--base-url=http://nginx] [--email/--password gateway]` — logs in via `POST /api/v1/auth/token`, finds active sessions (MySQL), per session power kW from station `maxPowerKw` (cap 50, DC-like taper above 80 % of duration), posts readings over HTTP, prints status per post, handles 429/409 (stops that session).
- [ ] Test with MockHttpClient: meter increases monotonically from meterStartWh, payload shape, stops a session on 409. Implement; commit.

### Task 7: Infrastructure
**Files:** `compose.yaml`: `telemetry` service (event-worker anchor; setup `app:dynamodb:setup` and `messenger:setup-transports telemetry` in the wait loop, then `messenger:consume telemetry`), `telemetry-qa` likewise; DynamoDB env for workers; `php` depends on rabbitmq (publishes now); README commands.
- [ ] `docker compose config --quiet`; up; logs show consuming; commit.

### Task 8: Verification and docs
- [ ] `composer ci` with REQUIRE_* flags; rebuild, migrate dev+QA; E2E: start session, `app:sim:charge`, overview/chart update, stop → comparison, billing unchanged; DynamoDB stopped → degraded; flood → 429.
- [ ] Independent code review; fix.
- [ ] Browser QA via `qa-tester` on QA; screenshots.
- [ ] Docs: feature 022, ADR-0019, ADR-0017 note, ARCHITECTURE, ROADMAP, README, `docs/learning/session-monitoring.md` (demo + study guide).
- [ ] Push, PR (no merge).
