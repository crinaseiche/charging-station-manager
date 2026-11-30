# Task 015 – QA reports r1 to r3 (summary)

Tester: `qa-tester` subagent, headless Chromium 159, `http://nginx-qa`. Scenarios: [015-scenarios.md](015-scenarios.md). Screenshots stayed in the git-ignored `qa-evidence/`. This is a summary of the three reports, not the verbatim output.

| Run | Purpose | PASS | FAIL | Notes |
|---|---|---|---|---|
| r1 | smoke test | 6 of 7 (+ tool-list report) | 1 (S2) | sign-out failed |
| r2 | retest after fix | 6 | 0 | sign-out OK after creating and editing a station |
| r3 | regression after mount change | 7 | 0 | session start/stop, payment Pending to Succeeded, invoice issued |

Scenario 0 (isolation) passed in every run: `http://nginx`, `http://host.docker.internal:8080` and `https://example.com` fail with `ERR_BLOCKED_BY_CLIENT`.

## Defect found by the tester: sign-out returned 403 (S2, fixed)
- **Symptom:** clicking Sign out did nothing; `POST /logout` answered 403 "Invalid CSRF token". Reproduced after creating a station through the UI.
- **Root cause:** `csrf.yaml` makes `submit`, `authenticate` and `logout` stateless CSRF ids (`SameOriginCsrfTokenManager`). Forms built with Symfony's form component carry the `csrf-protection` Stimulus controller, which adds a double-submit token and cookie. Once a request has used that check, the manager stores it in the session and refuses any later token without it (log: "double-submit info was used in a previous request but is now missing"). The hand-written logout (and login) form sent only the placeholder `csrf-token` and had no controller, so it failed once the user had submitted any Symfony form.
- **Why the tests missed it:** they covered a missing or forged token, never the sequence form submit, then logout, and PHPUnit does not run JavaScript.
- **Fix:** `data-controller="csrf-protection"` on the `_csrf_token` input in `templates/base.html.twig` and `templates/security/login.html.twig`.
- **Regression test:** `WebSecurityTest::testHandWrittenCsrfFormsLoadTheCsrfProtectionController` guards the markup. The behaviour itself is proven by the browser retest r2 (`POST /logout` 302 three times).

## Other findings
- S3: a failed login shows `GET /login` 422 and a console error (works; a 200 would be cleaner). Not changed.
- S4: the dev error pages show stack traces (dev mode only). Swagger UI loads a logo from a CDN, blocked by the isolation.
- Infrastructure: screenshots with `filename` fail (`EACCES: mkdir '/home/crina'`); unnamed ones work.
