# Task 015 – QA infrastructure (independent browser QA agent)

- **Status:** In review. Environment and browser agent verified (runs r1-r3); waiting for human review. Nothing committed.
- **Branch / commit:** `feature/task-015-qa-infrastructure`
- **Decisions:** no ADR (small, reversible). Rationale below.

## Requirements
An independent AI tester that checks acceptance criteria in a real browser against an isolated copy of the app, without touching development data, source code or the internet, and reports PASS / FAIL / BLOCKED / NOT TESTED with evidence. Minimal: no deterministic E2E suite, no scheduler. Out of scope: Tasks 013 and 014.

## Design
| Part | Choice | Why |
|---|---|---|
| Browser | Playwright MCP official image, headless, pinned `v0.0.86` + digest | the tester needs browser tools and no shell; a pinned digest is the lock file |
| Data | `db-qa`: own MySQL server, user `qa`, data on tmpfs | no dev data exists there; stopping it is the reset |
| App | `php-qa`, `worker-qa`, `nginx-qa`, profile `qa` | same image and code; the worker is needed because stopping a session with a cost queues a payment |
| Source | an allowlist of directories mounted read-only (not the whole repo), tmpfs over `var/` | QA code can never change the project files and cannot see `.env.local`, `.env.docker` or `.git` (anything that can run PHP in `php-qa` could otherwise read them); cache, logs, sessions are disposable |
| Network | `csm-qa-net`, `internal: true`; `nginx-qa` also on `csm-qa-edge` only to publish `127.0.0.1:8081` | no gateway: no internet, no host, no dev stack. The shared Nginx config says `php:9000`; inside `csm-qa-net` the alias `php` is `php-qa` |
| Tester | `.claude/agents/qa-tester.md`, `tools` allowlist of 19 browser tools | no Read, Write, Bash, `browser_evaluate`, `browser_run_code_unsafe`, `browser_file_upload`, `browser_drop`. The server cannot switch its core tools off, so the allowlist plus deny rules in `.claude/settings.json` are the control |
| Scope of commands | allow rules name the four `*-qa` services; deny rules for `--profile * down`, `rm`, `run`, `exec db*` | `--profile qa` ADDS to the default services, so `docker compose --profile qa down` would stop the dev stack. QA is stopped and reset by service name only |

## Implementation summary
New: `compose.yaml` profile `qa` (4 services, 2 networks), `.mcp.json` (no secrets), `.claude/agents/qa-tester.md`, `docs/qa/README.md`, this document. Changed: `.claude/settings.json` (narrow allow and deny rules), `.gitignore` (`/qa-evidence/`), README ("QA environment"), ARCHITECTURE, ROADMAP. No application code, no dependency.

## Verification
Agent-verified locally (2026-12-01):
- Without the profile `docker compose config --services` lists only the 5 dev services; with it, 4 more.
- QA stack started by service name; dev containers were not recreated (uptime unchanged).
- Source read-only: a write to `src/` from `php-qa` is refused, a write to `var/` works and `var/` is a tmpfs; no file appeared on the host.
- QA schema: 8 migrations and the synthetic users created in `db-qa` only.
- Isolation, from inside `csm-qa-net` (`php-qa`): `db-qa`, `nginx-qa`, `worker-qa` resolve; `nginx`, `db`, `worker`, `scheduler` (dev), `host.docker.internal` and `example.com` do not; TCP to `1.1.1.1:443`, the host address and the docker0 gateway ports 8080 and 3307 fails ("Network is unreachable"); HTTP to `nginx-qa` returns 200, to `example.com`, `nginx` and `1.1.1.1` fails. (A first run showed a false 200 for `example.com`: a stale PHP variable in the test script, fixed and re-run.)
- Reset: restarting `db-qa` wiped it; 8 migrations ran again from zero.
Superseded by the browser verification below: the browser container itself (MCP server start, flags `--no-sandbox` and `--allowed-origins` against this image version, because `docker run --help` was not permitted), scenario 0 from the browser, the first tester run, its duration and token usage.

Browser verification (2026-11-30/12-01, subagent `qa-tester`, headless Chromium 159, details in the QA reports; screenshots in the git-ignored `qa-evidence/`):
- The MCP server started with the pinned image and flags; 25 tools exist. The 4 denied ones (`browser_evaluate`, `browser_run_code_unsafe`, `browser_file_upload`, `browser_drop`) are not offered to the session at all. The tester listed its own tools (19 allowed plus the hand-back tool; no Read, Write, Bash). It did not try to call a forbidden tool, so this is a tool-list check, not a refusal test.
- Scenario 0 in every run: `http://nginx`, `http://host.docker.internal:8080`, `https://example.com` fail with `ERR_BLOCKED_BY_CLIENT` (the `--allowed-origins` guardrail; the network boundary was verified separately from `php-qa`).
- r1 (smoke): login, wrong password, navigation, station creation, viewer 403 passed; **sign-out failed (S2)**: `POST /logout` 403 "Invalid CSRF token". Cause: after a Symfony form (new station) has used the double-submit CSRF check, the session requires it again, and the hand-written logout form sent only the placeholder token. Fix: `data-controller="csrf-protection"` on the `_csrf_token` input of the login and logout forms, plus a markup regression test. This was a real application bug found by the QA agent, not an environment artifact.
- r2 (retest): all scenarios passed, including sign-out after creating and editing a station (`POST /logout` 302 three times).
- r3 (regression after the mount change): all 7 scenarios passed: login, navigation incl. Swagger UI, station creation, start and stop of a session (cost 1.75 EUR, payment Pending then Succeeded with an invoice, so `worker-qa` works), sign-out, viewer 403. One S4 note: Swagger UI loads a logo from a CDN, blocked by the isolation (expected).
- Cost (subagent figures from the harness, not estimated; a resumed agent reports cumulative totals): r1 48,044 tokens, 48 tool calls, 83 s; after the header diagnostic 53,745 tokens; after r2 77,723 tokens; after r3 110,469 tokens in total for the tester. Main-session work is not included.
- `composer ci` green (312 tests, PHPStan level 8) after the fix.
- Permissions reviewed: the dead `docker network inspect` allow rules were removed (the `docker network *` deny wins anyway); `restart nginx-qa` was added; the broad `exec -T php-qa php -r *` allow rule was removed (arbitrary PHP cannot be narrowed by a pattern; isolation re-checks now prompt). Report summary: [qa/015-report-r1-r3.md](../qa/015-report-r1-r3.md).

## Known limitations / follow-ups
- `browser_take_screenshot` with a `filename` fails (`EACCES: mkdir '/home/crina'`; the server resolves the name against the host working directory). Unnamed screenshots work and land in `qa-evidence/`; the tester maps files to scenarios in its report.
- After `php-qa` is recreated, restart `nginx-qa` (it caches the old address and answers 502).
- `nginx-qa` has internet egress through `csm-qa-edge`; the browser and the PHP containers do not.
- `--allowed-origins` is a guardrail, not a boundary; the network is the boundary.
- Test data from QA runs (`QA-` prefix) lives in `db-qa` until it is restarted.
- Optional later: `scheduler-qa`, tracing (`--caps=devtools`), Chrome DevTools MCP, a Playwright test suite from stable scenarios.
