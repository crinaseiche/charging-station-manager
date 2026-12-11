# Legacy code, backward compatibility and safe change

Decision record: [ADR-0014](../decisions/0014-backward-compatibility-strategy.md). "Legacy code" here means code that already works, is used by someone, and must keep working while you change it: other teams' API clients, a database full of rows, a controller nobody dares to touch.

## 1. The rules we follow
1. **Never break a consumer silently.** Additive changes (new field, new endpoint, new optional parameter) are safe; removing/renaming/retyping a field, changing a status code or a meaning is breaking and needs a new version or a deprecation period.
2. **Expand, migrate, contract** for anything shared (API fields, DB columns): add the new thing next to the old one, move readers and writers, remove the old thing in a later release.
3. **Tests first, then change** (characterization tests for legacy behaviour; contract tests for public shapes).
4. **Small steps, each deployable**, each with a rollback.
5. **Say what changed**: ledger below, ADR, OpenAPI `deprecated`, PR description.

## 2. Compatibility ledger of this project (what existing consumers experienced)
| Task | Change | Compatible? | How it was handled |
|---|---|---|---|
| 003 | REST API `/api/v1` created | new | web UI untouched |
| 004 | New session endpoints, session tables | yes (additive) | stations API unchanged |
| 004 | `DELETE /stations/{id}` now **409** if the station has sessions | **behaviour change** | such a station could not exist before; documented in ADR-0009 and OpenAPI (409 response) |
| 005 | `GET /sessions/{id}/payment`, payment panel | yes (additive) | |
| 006 | **Every API call needs a bearer token** | **breaking** (was open) | requested security task; ADR-0011 records it; only the open API of a development stack was affected |
| 007 | `stale`, `staleFlaggedAt` in the session response, `stale` filter | yes (additive fields) | clients that ignore unknown fields are unaffected |
| 009 | `cost {amountCents, currency}` added to the session response; `costCents` kept and marked deprecated | yes (additive + deprecation) | contract test checks old and new agree |

Interview point: **additive JSON changes are only safe if clients ignore unknown fields** (the robustness principle). If a client uses a strict schema it can break; that is why OpenAPI and the contract tests exist and why removals need a version.

## 3. Practical example A: a backward-compatible API evolution (Task 009)
Problem: the session response had flat money fields `costCents` and `currency`. A clean model groups them: `cost: { amountCents, currency }`.
- **Wrong**: rename the fields (every client breaks).
- **Done**: add `cost` (new clients use it); keep `costCents` (old clients keep working) and mark it `deprecated: true` in OpenAPI (`SessionView`). `currency` is *not* deprecated: it is also the currency of `priceCentsPerKwh` and exists while the session is active, when `cost` is still null (a review caught that deprecating it would have left new clients with no currency for active sessions). They stay at least until all known consumers moved; removal would be `/api/v2` or a announced date.
- **Tests that protect it**: `tests/Api/V1/ContractTest.php` freezes the exact key sets of the station, session, payment and error shapes, and asserts that the deprecated fields still carry the same values as the new one. If someone renames a field the test fails and the PR needs a deliberate decision.
- Other things you may do safely: add optional query parameters (our `stale` filter), add enum values only if clients are told to expect them (risky!), add endpoints. Things that look safe but are not: making an optional input required, tightening validation, changing sort order, changing a default page size, changing error formats, changing a status code.

## 4. Practical example B: a safe database migration (expand, backfill, contract; Task 009)
Goal: store the delivered energy once (`charging_session.energy_wh`) instead of recomputing `stop - start` everywhere, on a table that already has rows and is written by running code.

| Step | Release | What | Why it is safe |
|---|---|---|---|
| 1. **Expand** | now | migration `ADD COLUMN energy_wh INT NULL` | nullable, no default: MySQL 8 does this online (`ALGORITHM=INSTANT`), no table rewrite, old code ignores the column |
| 2. **Dual write** | now | `ChargingSession::complete()` also sets `energyWh` | new rows are right from now on |
| 3. **Tolerant read** | now | `getEnergyWh()` uses the column if set, else `stop - start` | the API answer is identical before, during and after the backfill |
| 4. **Backfill** | now (run once) | `php bin/console app:sessions:backfill-energy` | keyset batches (`id > last ORDER BY id LIMIT n`, then `UPDATE ... WHERE id IN (...)`: linear work, short locks, no giant transaction), **idempotent** (`WHERE energy_wh IS NULL`), `--dry-run` shows what is left and warns about completed rows without a stop meter (they cannot be filled). Run it again when the last old instance of the code is gone (during a rolling deploy an old instance can still complete sessions without the column) |
| 5. **Verify** | now | the command prints how many rows remain; `SELECT COUNT(*) ... WHERE status='completed' AND energy_wh IS NULL` must be 0 | do not continue on hope |
| 6. **Migrate readers** | done ([Task 017](../features/017-report-reads-energy-wh.md)) | the report sums `COALESCE(energy_wh, stop - start)`; the covering index gained `energy_wh` (measured: without it the report was 5-8x slower) | the fallback keeps the numbers right even for a row the backfill missed: reading only the column would have counted those as 0 Wh, silently |
| 7. **Contract** | later release | `CHECK (status <> 'completed' OR energy_wh IS NOT NULL)`; remove the fallback | the old code is gone |

Rules behind it: never combine "add column + backfill + switch readers + add constraint" in one deploy; keep each step reversible; **applied migrations are never edited** (we replaced an index with a *new* migration, `Version20261130000310`, instead of changing `...235800`); migrations must work on the data you really have (we run them on an empty database in CI and on the dev data by hand); large backfills belong in a command or a Messenger job, not inside a migration.
MySQL notes: `ADD COLUMN` (nullable, at the end) INSTANT; `CREATE INDEX` online (`INPLACE`, no blocking writes but I/O); changing a column type or adding NOT NULL without a default may copy the table (check `ALGORITHM`); long metadata locks block behind long transactions; test on production-size data.

## 5. Practical example C: refactoring legacy-style code safely (a real one from this repo)
Starting point (Task 002.2, `src/Controller/StationController.php` at `b3c6792`): the controller itself persisted entities, caught the database exception for duplicate serial numbers and deleted stations. Fine for a first version, but when the REST API (Task 003) needed the same rules, the choice was copy-paste or extract.
1. **Characterization tests first**: `tests/Controller/StationControllerTest.php` (19 test cases) described what the pages do today (including the unique-constraint behaviour). They are the safety net; the refactoring did not change their assertions (only their set-up later, to clean more tables and to sign in).
2. **Extract the rule, not the framework**: `StationService::add()/delete()` own persistence and the duplicate-serial translation; the controller keeps HTTP concerns (form, flash, redirect).
3. **Introduce the seam**: the controller now depends on the service (constructor/action injection), the new API controller uses the same service.
4. **Run the old tests after every step**; commit small steps.
5. **Only then add behaviour** (Task 004 added the lock and the "has sessions" rule in one place; the web and API both got it).

Kata you can do (30 minutes), the typical "legacy controller":
```php
// before: one action does everything
public function stop(Request $r, EntityManagerInterface $em): Response {
    $s = $em->find(ChargingSession::class, $r->get('id'));
    $s->setMeterStop((int) $r->get('stop')); $s->setStatus('completed');
    $s->setCost(($s->getMeterStop() - $s->getMeterStart()) * 0.035);
    $em->flush();
    return new Response('ok');
}
```
Problems to find: no validation, floats for money, no authorization, no transaction or lock, no 404, status as a string, GET parameters, no tests. Refactor in this order: (1) write a test that pins today's behaviour for the happy path; (2) extract `CostCalculator` (pure, unit-tested; integer cents); (3) extract `SessionService::stop()` with the checks; (4) add the 404/409/422 behaviours **with tests, one by one**; (5) replace the entity setters with `complete()`. Compare with `src/Service/SessionService.php`.

## 6. A change checklist (use it in reviews and in the interview)
- Does any response field, status code, URL, header or error shape change? Is it covered by a contract test?
- Is the change additive? If not, is there a version, a deprecation period and a communication?
- Does the migration run on non-empty data, online, and can it be rolled back? Is the backfill batched and idempotent?
- Can old and new code run side by side during the deploy?
- Is there a feature flag or a way to disable it?
- Are old clients (mobile apps, partners) in the picture? How do you know who uses what (access logs, API keys)?

## 7. Interview questions
- **How do you change an API without breaking clients?** Additive changes, deprecate then remove, versioning, contract tests, communicate; Postel's law on the client side.
- **How do you rename a database column on a live system?** Add new column, dual write, backfill, switch reads, stop writing old, drop old (several releases).
- **How do you refactor code with no tests?** Characterization tests first, smallest safe steps, find seams, extract, keep the old behaviour until deliberately changed.
- **URL versioning vs header versioning?** URL is visible and easy; header keeps URLs stable; both need deprecation policies.
- **What is the strangler pattern?** Route functionality gradually to a new implementation while the old one still serves the rest.
- **How do you make a risky deploy safer?** Small steps, backward-compatible migrations, feature flags, canary, monitoring and a rollback path.
