# Live session monitoring: demo and learning guide (Task 022)

What it is, how to show it in five minutes, and how to explain the design. Reference: [Task 022](../features/022-live-session-monitoring.md), [ADR-0019](../decisions/0019-session-telemetry-in-dynamodb.md).

## The idea in one paragraph
While a car charges, the charger reports its meter value every few seconds. Operators want to see that a session is really delivering energy: how much so far, at what power, and whether the charger has gone silent. Billing must not depend on these readings: it uses the meter value entered when the session stops. So MySQL keeps the session, payment and invoice (transactions), and the readings, many small writes that are only ever read by station and time, go to DynamoDB. RabbitMQ sits between the HTTP request and DynamoDB, so a slow or unavailable store never slows down the charger's request.

## How a reading travels
1. **Charger → API.** `POST /api/v1/sessions/{id}/meter-values` with `{readingId, meterWh, measuredAt}`, signed in as the gateway (`ROLE_CHARGE_POINT`, a machine account that can do nothing else).
2. **Checks (MySQL).** Session exists (404), is active (409), the value is not below the start value and the time is not before the start or more than 60 s ahead (422). Redis limits one station to 20 at once, then 30 per minute (429 with `Retry-After`).
3. **Queue.** The reading, now with its `sessionId`, is published to RabbitMQ (publisher confirms; a full queue refuses → 503). The API answers **202 Accepted**: stored a moment later, not yet.
4. **Consumer → DynamoDB.** The `telemetry` service writes the reading item and moves the station's `LATEST` item forward (conditional writes: a resend is stored once, an older reading never overwrites a newer one).
5. **Read.** The session page asks `SessionMonitoring`: the session from MySQL, its readings with one DynamoDB Query (`PK=STATION#id`, sort key between session start and end, filtered on `sessionId`). The Live page reads the `LATEST` item of every busy station with one BatchGetItem and ignores a `LATEST` that belongs to an earlier session.
6. **Browser.** Stimulus polls the JSON every 5 s and redraws the numbers, the Chart.js line and the table.

## Five-minute demo (dev stack)
```bash
docker compose --env-file .env.docker up -d --wait telemetry
docker compose --env-file .env.docker exec php php bin/console app:dev-users:create
```
1. Browser `http://127.0.0.1:8080`, sign in as `operator@example.test` / `operator-dev-password`. Start a session on a station (e.g. start value 100000).
2. Start the simulated charger: `docker compose --env-file .env.docker exec php php bin/console app:sim:charge --interval=5 --duration=300`
3. Open **Live**: the session appears with energy so far and "N s ago", updating by itself. Open the session: numbers, chart and table grow every 5 s.
4. Show the path: `docker compose --env-file .env.docker logs -f telemetry` (received → stored), RabbitMQ UI `http://127.0.0.1:15672` (queue `telemetry.meter-readings` stays near 0).
5. Stop the session with a value a little above the last reading: Energy and Cost come from your value; the "Final meter value and last reading" block shows the difference, for information only.
6. Resilience (optional): `docker compose --env-file .env.docker stop dynamodb`, reload the session page: "Telemetry unavailable", the rest of the page works. Start it again; readings that failed meanwhile are in `telemetry_failed`: `messenger:failed:retry --transport=telemetry_failed --force`.

## What to say about each technology
- **MySQL**: sessions, payments, invoices: rows that change together in one transaction, with locks. The source of truth; readings never change it.
- **RabbitMQ**: decouples the charger's request from storage; absorbs bursts (capped queue, reject-publish → 503 is backpressure the charger can act on); retries and a failure queue.
- **DynamoDB**: append-only, keyed access ("readings of station X between t1 and t2", "latest per station"), TTL of 30 days, idempotent conditional writes. No joins needed. Locally it is DynamoDB Local: it shows the API and key design, not AWS performance.
- **Redis**: shared counter for the per-station limit (all PHP instances see the same bucket), and the report cache from Task 021.

## Trade-offs I would mention
- Readings are checked against the session, not against earlier readings (that would cost a DynamoDB read per POST). A faulty charger could show a meter going backwards on the page, never in billing.
- 5 s polling instead of push (Mercure/WebSocket): simple and enough for an operator page.
- DynamoDB down for more than the ~3.5 s retry window: readings wait in `telemetry_failed` and need a manual retry. A longer back-off is the next improvement.
- A real charger speaks OCPP over WebSocket; the endpoint stands in for a gateway that translates it.

## Questions to expect
- *Why not store readings in MySQL?* It works at this size. The access pattern (high-rate inserts, reads by key and time, expiry) fits a key-value store, and MySQL stays free for transactions. Honest note: in this project the volume is synthetic.
- *Why 202 and not 201?* The reading is queued, not stored yet.
- *What if the same reading is sent twice?* Same `readingId` → same key → the conditional write stores it once.
- *What if the last reading differs from the stop value?* Expected: readings come at intervals. Billing uses the stop value; the difference is shown, not acted on.
- *How do you know a charger is offline?* No reading for 120 s on an active session → warning on both pages.
