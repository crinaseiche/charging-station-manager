# Live charging session monitoring – design (Task 022)

Approved with the user on 2026-12-15 (brainstorming). Feature doc: [022](../../features/022-live-session-monitoring.md).

## Intent
Tasks 020/021 added DynamoDB and Redis, but meter readings had no business use: only a load generator produced them
and nothing in the application read them. Operators should be able to watch active charging sessions: energy
delivered so far, latest meter reading, a live chart and the reading history; after a stop, see how the final meter
value compares with the last reading. This gives telemetry a real purpose and a clear reason for each store.

## Goals / non-goals
- Goals: charger-facing ingestion; live overview of active sessions; live monitoring on the session page; read API
  for external consumers; stop-value comparison (informational); DynamoDB as the only telemetry store.
- Non-goals: OCPP/WebSocket, push updates, alerts, any change to billing, removing the report cache.
- Anti-goals: readings must never change or block billing; telemetry outages must never break sessions or payments.

## Approaches considered
- Ingestion: (A) load generator publishes straight to RabbitMQ – smallest, but nothing receives readings like a
  platform; (B) **charger-facing HTTP endpoint** that validates and publishes – chosen (realistic, demonstrable,
  gives the rate limiter a real job). HTTP stands in for OCPP.
- Storage: (a) **DynamoDB only** – chosen, one owner per kind of data; (b) keep MySQL and DynamoDB sinks – duplicate
  storage and more to explain.
- Live updates: **polling every 5 s** (chosen) vs Mercure/WebSockets (extra hub service; not needed at 5 s freshness).
- Chart: **Chart.js via importmap** (chosen) vs hand-drawn SVG (more code to own).

## Design
Flow: charger (simulator) → `POST /api/v1/sessions/{id}/meter-values` → 202 → RabbitMQ `telemetry` queue (capped,
reject-publish) → always-on `telemetry` consumer → DynamoDB → pages poll JSON → Chart.js.

- **Ingestion endpoint** (API firewall): role `ROLE_CHARGE_POINT` only (a "charge point gateway" account, outside the
  viewer/operator/admin ladder). Body `{readingId, meterWh, measuredAt}`. Session from MySQL by primary key: 404
  unknown, 409 not active, 422 `meterWh < meterStartWh`, `measuredAt` before the session start or > 60 s in the
  future, invalid reading id. Publishes `MeterReadingReported` with `sessionId`; broker refusal → 503.
- **Per-station limit (Redis):** limiter `meter_values`, token bucket per station (limit 20, 30 per minute), under a
  lock, 429 + Retry-After, fail open. The gateway role is exempt from the per-user `api_requests` limit.
- **DynamoDB, existing keys:** `PK=STATION#id`, `SK=READING#time#readingId`; items get `sessionId`; the `LATEST` item
  too. A station has at most one active session, so a session's readings = Query on the station between session
  start and end (or now), filtered on `sessionId`. Access patterns: session readings (chart/history, capped);
  latest reading (GetItem, valid if `sessionId` matches); overview (BatchGetItem of the `LATEST` items).
- **Read model `SessionMonitoring`:** energy so far = latest − `meterStartWh`; power from the last two readings;
  age of the last reading (warning after 2 min on active sessions); series; for completed sessions the final value vs
  the last reading, explained as informational. Served by `/sessions/live` (+ `.json`), the session page
  (`/sessions/{id}/monitoring.json`) and `GET /api/v1/sessions/{id}/monitoring`. DynamoDB unreachable → pages still
  render, monitoring says "telemetry unavailable" (JSON 503).
- **Simulator** `app:sim:charge`: for active sessions (or one), posts readings over HTTP through nginx with the
  gateway token, every `--interval` seconds for `--duration`, power profile per session, increasing meter.
- **Removal:** the MySQL telemetry path (`MeterReading`, `MeterReadingStore`, `ConfiguredMeterReadingSink`,
  `TELEMETRY_SINK`), with a migration dropping `meter_reading`. Load generator, native consumer and bench stay, on
  DynamoDB.

## Left to the builder
Names of DTOs/services, exact Stimulus wiring, page layout details, test split.
