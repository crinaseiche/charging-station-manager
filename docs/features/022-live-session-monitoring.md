# Task 022 – Live charging session monitoring

- **Status:** In progress (implemented and verified on the branch; pull request #23 open, awaiting review and merge by the owner)
- **Branch / commit:** `feature/task-022-session-monitoring`
- **Decisions:** [ADR-0019](../decisions/0019-session-telemetry-in-dynamodb.md) (amends [ADR-0017](../decisions/0017-dynamodb-for-telemetry.md)); design: [spec](../superpowers/specs/2026-12-15-session-monitoring-design.md), [plan](../superpowers/plans/2026-12-15-task-022-session-monitoring.md)

## Requirements
Tasks 020/021 stored meter readings that only a load generator produced and nothing read. Give telemetry a real use:
- Operators watch active charging sessions live: energy so far, latest reading, power, a chart and the reading history.
- Chargers report meter values through a charger-facing endpoint; a simulator plays the charger over HTTP.
- After the stop, show the final meter value next to the last reading, **informational only**: a difference is not an error and billing is unchanged.
- MySQL stays the source of truth for sessions, payments and billing; DynamoDB becomes the only telemetry store (the MySQL readings path is removed safely).
- Out of scope: OCPP/WebSocket, push updates (Mercure), alerts, billing changes, removing the Redis report cache.

## Implementation summary
- **Ingestion** `POST /api/v1/sessions/{id}/meter-values` (`MeterValueController`, rules in `Telemetry\MeterValueIngestion`): only `ROLE_CHARGE_POINT` (a machine account with no viewer role: it cannot read the API or sign in to the web UI; dev account `gateway@example.test`). Body `{readingId, meterWh, measuredAt}`; 404 unknown session, 409 session not active, 422 below the start reading, before the session start, more than 60 s in the future, bad reading id or extra field, 429 per-station limit, 503 queue refused. Accepted readings are published with their `sessionId` to the existing telemetry queue → **202**.
- **Per-station limit** `meter_values` (Redis token bucket, 20 burst, 1 token per 2 s = 30/min, fails open); the gateway is exempt from the per-user `api_requests` limit.
- **Consumer**: Compose services `telemetry` and `telemetry-qa` create the DynamoDB table and the queue, then run `messenger:consume telemetry`.
- **DynamoDB**: items and the station's `LATEST` item carry `sessionId`. New reads in `TelemetryReadings`: `forSession` (Query on the station between session start and end, filtered on `sessionId`, newest 500, oldest first) and `latestForStations` (BatchGetItem per 100 stations, retries unprocessed keys).
- **Read model** `Monitoring\SessionMonitoring`: energy so far, power from the last two readings (active sessions only), age, stale after 120 s (also without any reading 120 s after the start), chart series, newest 50 readings, comparison for completed sessions. The overview ignores a `LATEST` item of an earlier session on the same station. Store unreachable → `TelemetryUnavailableException`.
- **Web**: `/sessions/live` (nav "Live") and a "Live monitoring" section on `/sessions/{id}`; Stimulus controllers poll `/sessions/live.json` and `/sessions/{id}/monitoring.json` every 5 s; Chart.js 4.6.3 via the importmap. Without DynamoDB the pages still render and say "Telemetry unavailable" (session JSON 503, overview JSON 200 with `telemetryAvailable: false`).
- **API**: `GET /api/v1/sessions/{id}/monitoring` (viewer and up; 503 problem when the store is unavailable).
- **Simulator** `app:sim:charge [--session] [--interval=5] [--duration=300] [--base-url=http://nginx]`: signs in as the gateway, posts increasing values (station power, max 50 kW; stations above 22 kW taper over the last 20 %), stops a session on 409, reports 429; continues from the session's latest reading; runs at most 1 hour (token lifetime).
- **Removed**: `MeterReading` entity, `MeterReadingStore`, `ConfiguredMeterReadingSink`, `TELEMETRY_SINK`, the MySQL parts of `app:telemetry:bench` and `app:events:measure`; migration `Version20261215090000` drops `meter_reading` (synthetic benchmark data; `down()` recreates the empty table). `app:telemetry:publish`, the native consumer and the bench stay, on DynamoDB.

## Verification
- `composer ci` in Docker with DynamoDB, RabbitMQ and Redis tests required: OK, 665 tests after the review fixes (PHPStan level 8, code style, lints, schema in sync). New tests: `SessionReadingsTest` (DynamoDB Local), `MeterValueApiTest`, `SessionMonitoringTest`, `SessionMonitoringApiTest`, `LiveSessionControllerTest`, `SimulateChargingCommandTest`.
- Dev stack, live (2026-12-15): session started → `app:sim:charge` 8 readings 202 → monitoring API showed them (energy 219 Wh, power 6.48 kW). Flood of 30 readings: 12 × 202, 18 × 429. Stop at 100230 Wh: energy 230 Wh, cost 8 cents (from the stop value only); comparison shown. DynamoDB stopped: monitoring 503 problem, starting a session still 201, readings 202 then `telemetry_failed` after 3 retries; DynamoDB started and `messenger:failed:retry` → readings visible.
- The live check found the limiter refilled only per whole minute (Symfony refills per whole interval): changed to 1 token per 2 s and re-checked live (drained bucket, 6 accepted after ~11 s).
- QA stack, browser (2026-12-15): session page updates every 5 s (energy, power, age, history, chart) with no console errors; Live overview lists sessions with and without readings.
- Independent code review (fresh reviewer, whole branch): 0 critical, 3 important, fixed with tests first: the Live overview answered 500 on a non-transient DynamoDB error (now "telemetry unavailable" and logged); a second simulator run restarted the meter from the start value (now continues from the latest reading); the simulator could outlive its 1-hour token (duration capped). Minor findings are listed under limitations.
- Independent browser QA (qa-tester on the QA copy, run r1): 6 of 6 acceptance scenarios passed (overview, session page, no readings, completed comparison, stop by an operator with billing from the stop value, access when signed out); isolation check only partly run (two navigations refused by the permission check, none loaded). Three findings fixed and re-checked in the browser: keyboard focus lost on every Live refresh, Live table widening the page at 390 px, chart axis labels repeating or meaningless without enough readings.

## Known limitations / follow-ups
- Readings are checked against the session (MySQL), not against earlier readings: a faulty charger can show a meter going backwards on the monitoring page (never in billing). Checking would add a DynamoDB read to every POST.
- Readings that fail to store (DynamoDB down longer than the ~3.5 s retry window) wait in `telemetry_failed` until `messenger:failed:retry --transport=telemetry_failed`.
- Polling every 5 s, not push; each poll re-reads up to 500 readings. Fine for an operator page and DynamoDB Local; on real DynamoDB add a `since` parameter.
- A charger clock up to 60 s ahead can keep the previous session's `LATEST` item for up to 60 s, so the overview shows "No reading yet" for the new session meanwhile (its own page is correct).
- Not covered by tests: ingestion 503 on a broker refusal; 403 for viewer and operator on meter values (covered by the role hierarchy, admin is tested).
- Open QA observations: a 404 on the JSON endpoints shows the HTML debug page in the QA copy; a completed session shows its last reading as a growing age.
- QA: `php-qa` mounts `importmap.php` as a single file; after `importmap:require` recreate the QA PHP containers (see [docs/qa](../qa/README.md)).
