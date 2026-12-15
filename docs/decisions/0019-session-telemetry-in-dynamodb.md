# ADR-0019: Session telemetry: charger ingestion endpoint, DynamoDB only, per-station limit

- **Status:** Accepted
- **Date:** 2026-12-15
- **Task:** [022](../features/022-live-session-monitoring.md)

## Context
Since Tasks 019/020 meter readings could go to MySQL or DynamoDB (`TELEMETRY_SINK`), but only a load generator produced them and nothing read them. Task 022 gives them a business use: live monitoring of charging sessions. That needs a way for chargers to report readings, a link from a reading to its session, and one place to read them from.

## Decision
- Chargers report through `POST /api/v1/sessions/{id}/meter-values` with a dedicated role `ROLE_CHARGE_POINT` (a machine account that can do nothing else). The session is checked in MySQL; the reading is published to the existing RabbitMQ telemetry queue and answered with 202.
- DynamoDB is the only telemetry store; the MySQL path (`meter_reading`, the sink switch) is removed. Readings carry `sessionId`; the keys of ADR-0017 are kept: a station has at most one active session, so a session's readings are a Query on the station's partition between start and end, filtered on `sessionId`.
- Readings are monitoring data only. Billing keeps using the stop reading; the stop-vs-last-reading comparison is informational.
- A per-station Redis token bucket (20 burst, 30/min) protects the queue and DynamoDB from one misbehaving charger; it fails open, like the API limit (ADR-0018).
- The UI polls JSON every 5 s (Stimulus, Chart.js through the importmap).

## Consequences
- Telemetry has a reader with a purpose; DynamoDB's role is clear (session readings, latest per station), MySQL keeps everything transactional.
- A filtered Query reads the whole time window of the station; that is the session itself, so the extra cost is only readings without a session (load tests).
- Readings are not checked against earlier readings (no read on the write path); a faulty charger can show a decreasing meter on the monitoring page.
- When DynamoDB is down longer than the retry window, readings wait in `telemetry_failed` and need a manual retry.

## Alternatives considered
- Readings straight from the simulator into the queue (no endpoint): no authentication, no session check, nothing a real charger could use.
- Keep both stores (sink switch): two sources of truth for the monitoring; rejected by the owner (decision 1 = DynamoDB only).
- New key `PK=SESSION#id`: simpler session query, but a second write per reading or a new GSI, and the station history and daily export of ADR-0017 would need it too.
- Server push (Mercure/WebSocket): live without polling, but a new service; 5 s polling is enough for an operator page.
- OCPP over WebSocket: the real charger protocol; out of scope for this project.
