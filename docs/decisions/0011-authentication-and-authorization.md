# ADR-0011: Authentication and authorization

- **Status:** Accepted
- **Date:** 2026-11-30
- **Task:** [006](../features/006-authentication-and-authorization.md)

## Context
The web interface, Swagger UI and the REST API were open. We need real sign-in for people using a browser and for API clients, three levels of access, and object-level rules, without an external identity provider.

## Decision
- **Two firewalls** (`config/packages/security.yaml`): `main` (web, Swagger UI) is session based with `form_login`, CSRF and login throttling; `api` (`^/api/v1`) is **stateless**: no session or cookie, one bearer token per request.
- **Opaque API tokens, not JWT.** `POST /api/v1/auth/token` (`json_login`) returns a random token (`csm_` + 64 hex characters, 1 hour). Only its SHA-256 hash is stored (`api_token`). Symfony's `access_token` authenticator and `ApiTokenHandler` check it on every request. Revocation (`POST /api/v1/auth/logout`) is immediate. JWT would save the database lookup but needs key management and cannot be revoked before it expires; the lookup is cheap here. No Keycloak: one application, three roles, no federation.
- **Users:** table `app_user` (e-mail, roles, password hash with the `auto` hasher), provider `entity` on `email`. Synthetic dev users come from `app:dev-users:create` (refuses `prod`).
- **Roles:** `ROLE_VIEWER < ROLE_OPERATOR < ROLE_ADMIN` through `role_hierarchy`. Viewers read; operators start/stop sessions and edit stations; admins also create and delete stations.
- **Two layers of authorization:** `access_control` (URL + method, first match wins) for the coarse rule, evaluated before the controller; `StationVoter` + `#[IsGranted]` for the object rule (operators cannot change a station in maintenance; only admins delete).
- **Swagger UI and `/api/doc.json`** need a web login (viewer or above); the OpenAPI document declares a `bearerAuth` scheme so "Authorize" works.
- **Errors:** one `ApiProblemSecurityHandler` returns 401, 403 and 429 as `application/problem+json`; messages are generic (never "unknown e-mail").
- **Brute force:** `login_throttling` (5 attempts per e-mail+IP per 5 minutes) on both firewalls; the API answers 429.

## Consequences
- This is a breaking change for the open API: every request needs a token (the API had been unauthenticated by design until this task). Existing tests were adapted to sign in.
- A stolen token is valid until it expires or is revoked; keep TTL short, use HTTPS in any real deployment.
- Roles are stored on the user; the token carries none, so a role change applies on the next request.
- `json_login` reacts to its `check_path` for every HTTP method, so logout is a separate `POST /api/v1/auth/logout`.
- The web logout is a POST with a CSRF token (`enable_csrf`); the header renders a form. It was a plain GET first; the cloud review showed that a foreign page could sign users out ([011](../features/011-ultrareview-fixes.md)). `/auth/token` answers 415 to non-JSON requests, `/auth/me` lists the roles of the hierarchy.

## Alternatives considered
- JWT (lexik/jwt-authentication-bundle): extra dependency and key management, no revocation.
- Keycloak / OAuth2 server: right for many apps and SSO, overkill for one app.
- HTTP Basic on every API call: sends the password each time.
