# Task 011 – Fixes from the independent cloud review (ultrareview)

- **Status:** Done (PR #6 merged, `63a7de9` on `main`)
- **Branch / commit:** `feature/task-005-payments-security-scheduling`
- **Decisions:** [ADR-0011](../decisions/0011-authentication-and-authorization.md) (logout), [ADR-0010](../decisions/0010-asynchronous-payments-with-messenger.md) (provider)

## Requirements
The owner started `/ultrareview` (a multi-agent review in the cloud) on the pull request. It reported 8 findings. Each one was checked against the code (all 8 were real) and fixed, with a regression test where the bug is in the application. Out of scope: unrelated refactoring.

## Implementation summary
| # | Finding | Before | After |
|---|---|---|---|
| 1 | Simulated provider broke `prod` | The constructor threw in `prod`. `SessionService` depends on `PaymentService`, which depends on the provider, so **every** session endpoint (also read-only ones) failed with 500 in `prod`. | The constructor never throws. `charge()` refuses in `prod`, so reading works everywhere and a simulated payment can never be decided in `prod`. |
| 2 | Allow rules bypassed the deny list | `python3 *`, `cat/sed/find/cp/mv *` and `docker compose … exec *` were allowed: a denied action (force push, database drop, rewriting the settings) could be wrapped in an allowed command. `autoAllowBashIfSandboxed` approved every sandboxed command. | Those rules are removed (they ask again). `exec` is limited to `php bin/console`, `composer ci/test/stan/audit/install/require`, `phpunit`, `phpstan`, `php-cs-fixer`. `doctrine:query:sql` and `composer config` are denied anywhere in a command. `autoAllowBashIfSandboxed` is `false`. The sandbox stays on. |
| 3 | Bare `git push` allowed | On `main` (or any branch tracking `origin/main`) a bare push passed the rule `git push * main*`, which only matches when "main" is typed. | Only `git push origin feature/*` and `git push -u origin feature/*` are auto-allowed. |
| 4 | `POST /auth/token` without JSON gave 500 | Form data reached the placeholder controller, which threw `LogicException`. | 415 `application/problem+json` and a hint to send JSON. No token is issued. |
| 5 | Logout CSRF | `GET /logout` signed anyone out (`<img src="/logout">`). | POST only, `enable_csrf: true`, the header has a small form with the token. A GET gives 405, a POST without a valid token 403; the session survives both. |
| 6 | `/auth/me` showed incomplete roles | An admin got `[ROLE_ADMIN, ROLE_VIEWER]` (no `ROLE_OPERATOR`) although the docs say a role includes the roles below it. | `RoleHierarchyInterface::getReachableRoleNames()`: admin gets all three. |
| 7 | Wrong "flagged" count | The command printed the number of **selected** sessions; the real number of changed rows was only logged. | `StaleSessionDetector` returns `StaleFlagResult(candidates, flagged)`. The command prints `1 of 2 selected session(s) flagged` when a race happened. |
| 8 | Clock used inconsistently | `Payment`, `Invoice` and `markFailed` called `new \DateTimeImmutable()`, the rest of the code uses the injected clock. | The entities take `now` from the caller (like `ChargingSession::complete()`); `PaymentService` and `CreateInvoiceListener` use `ClockInterface`. Tests control all timestamps. |

Also in this commit (not a finding): the `app_home` route moved from an attribute to PHP route config, `config/routes/home.php`, as a learning example of the third routing style (same name, path, method; `debug:router` output identical).

Side effects to know: the header "Sign out" is now a `<form>`, so one station test selects `main form`. The ADR/guide text that listed "logout is a GET" as a known limitation was removed.

## Verification
Agent-verified locally in Docker (2026-11-30): `composer ci` passes, PHPStan level 8, **311 tests / 1198 assertions** (299 before). New regression tests:
- provider: builds in `prod`, refuses to charge in `prod`, charges in `dev`/`test` (`PaymentServiceTest`);
- clock: payment, invoice and `markFailed` timestamps follow a mocked clock (`PaymentServiceTest`);
- 415 for form data and for no content type (`ApiSecurityTest`);
- inherited roles for admin, operator and viewer (`ApiSecurityTest`);
- logout: POST with the page's own token works, GET gives 405, POST with a missing or forged token gives 403 and keeps the session (`WebSecurityTest`);
- stale count: a stubbed repository simulates a lost race, the result and the command report 1 of 2 (`StaleSessionDetectorTest`).
The permission changes cannot be tested by PHPUnit; they take effect in the next Claude Code session (JSON syntax checked). Not verified: a browser click on the new Sign out button; the tests submit that form.

## Known limitations / follow-ups
- Fewer commands run without a prompt now (for example `cat`, `sed`, `python3`, `cp`, `mv`): expect approvals during normal development; the `Read` and `Edit` tools are unaffected.
- Login timing is still not constant (ADR-0011).
