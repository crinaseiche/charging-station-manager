# Task 006 – Authentication and Authorization

- **Status:** Implemented and verified locally by the agent; part of the overnight pull request.
- **Branch / commit:** `feature/task-005-payments-security-scheduling`
- **Decisions:** [ADR-0011](../decisions/0011-authentication-and-authorization.md)

## Requirements
Secure authentication for the web interface (session) and the REST API (token); Symfony Security with firewalls, user provider, password hashing, roles, access control and voters; secure Swagger UI; synthetic development users and Postman instructions; automated tests. No external identity provider.

## Implementation summary
- `User`, `ApiToken` entities and migration `Version20261129234633`; `ApiTokenService` (issue, find, revoke; hashed storage; 1 h TTL, parameter `app.api_token.ttl_seconds`).
- `security.yaml`: `api` (stateless, `json_login` + `access_token`, throttling) and `main` (`form_login`, logout, throttling) firewalls, role hierarchy, `access_control`.
- API: `POST /api/v1/auth/token`, `POST /api/v1/auth/logout`, `GET /api/v1/auth/me`. Web: `/login`, `/logout`, friendly 403 page, role-aware buttons.
- `StationVoter` (`STATION_EDIT`, `STATION_DELETE`) used with `#[IsGranted]` in the web and API station controllers.
- `ApiProblemSecurityHandler`: 401/403/429 as problem+json. OpenAPI: `bearerAuth` scheme.
- `app:dev-users:create`: `viewer@`, `operator@`, `admin@example.test` (synthetic passwords in the README and the command output).

## Verification
Agent-verified locally in Docker (2026-11-30):
- `composer ci`: PHPStan level 8, **220 tests / 820 assertions** (170 before). New: `tests/Security/ApiSecurityTest.php` (token issue, hashed storage, generic errors, throttling 429, missing/invalid/expired/revoked token, role matrix for 12 operations, voter rule for maintenance, web cookie not accepted by the API, OpenAPI scheme), `WebSecurityTest.php` (redirects for anonymous visitors, login/logout, role matrix, buttons, Swagger UI), `CreateDevUsersCommandTest.php`.
- Live run through Nginx on the dev database (after the migration and `app:dev-users:create`): no token 401; wrong password 401 generic; viewer GET 200, viewer/operator POST station 403, admin POST 201; anonymous `/stations`, `/api/doc`, `/api/doc.json` redirect to `/login`; revoked token 401 afterwards. The synthetic test station was deleted again.
- Not verified: the pages and Swagger UI "Authorize" in a browser; Postman (instructions in [docs/learning/security.md](../learning/security.md)).

## Known limitations / follow-ups
- No password change, user management UI, or token list. No HTTPS in the dev stack (do not expose it publicly).
- Login timing is not constant (see ADR-0011). The logout was made a CSRF-protected POST in [011](011-ultrareview-fixes.md).
