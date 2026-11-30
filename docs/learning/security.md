# Authentication, authorization, firewalls, tokens, roles and voters

Decision record: [ADR-0011](../decisions/0011-authentication-and-authorization.md). Configuration: `config/packages/security.yaml`.

## 1. Two questions, two mechanisms
- **Authentication** = *who are you?* (login form, token). Result: a **user** in a **token** (Symfony's security token object, not the API token) stored in the `TokenStorage` for the request.
- **Authorization** = *what may you do?* Result: access granted or denied (403 if you are known but not allowed, 401/redirect to login if you are not known).

Laravel comparison: firewall + authenticator ≈ guard (`web` session guard, `sanctum`/`api` token guard); `access_control` ≈ route middleware (`auth`, `can:`); voter ≈ Gate/Policy; `#[IsGranted]` ≈ `$this->authorize()` / `can` middleware; `UserProvider` ≈ Eloquent user provider; `role_hierarchy` has no direct equivalent (Gates are code).

## 2. The request flow (security part)
1. The `Firewall` picks the **first firewall whose `pattern` matches the path**: `dev` (profiler, no security), `api` (`^/api/v1`), `main` (everything else).
2. The firewall's **authenticators** look at the request. Each decides `supports()`; if yes it builds a **passport** (user badge + credentials), checks it, and on success the user becomes the token.
3. `access_control` rules run (first match wins) and check roles/`PUBLIC_ACCESS`. No user and a protected URL: the **entry point** answers (login redirect for `main`, 401 JSON for `api`).
4. The controller runs; `#[IsGranted]` and voters can still say no (403).

Our firewalls:

| Firewall | Pattern | Style | Authenticators | Not logged in |
|---|---|---|---|---|
| `api` | `^/api/v1` | `stateless: true` (no session, no cookie) | `json_login` on `POST /api/v1/auth/token`, `access_token` (Bearer) | 401 problem+json (`ApiProblemSecurityHandler`) |
| `main` | everything else (web, Swagger UI) | session cookie | `form_login` on `/login`, logout on `/logout` (POST with a CSRF token) | redirect to `/login` |

## 3. Passwords
`User::getPassword()` holds a **hash** made by the `auto` hasher (bcrypt/argon2, with a salt inside the hash). `UserPasswordHasherInterface::hashPassword()` creates it, the authenticator verifies it. We never store or log a plain password. In tests the cost is lowered (`when@test` in `security.yaml`). Files: `src/Entity/User.php`, `src/Command/CreateDevUsersCommand.php`.

## 4. API tokens (and why not JWT)
- `POST /api/v1/auth/token` with `{"email","password"}` → `{"tokenType":"Bearer","token":"csm_...","expiresAt":"..."}` (`ApiTokenSuccessHandler`, `ApiTokenService::issue`).
- Every other API request sends `Authorization: Bearer <token>`. Symfony's `access_token` authenticator extracts it and calls `ApiTokenHandler` which asks `ApiTokenService` to find the token by **hash** (`sha256`). Only the hash is stored (`api_token.token_hash`), so a database leak does not leak usable tokens (same idea as password hashing, but a fast hash is fine for high-entropy random tokens).
- Expiry (1 hour) and revocation (`POST /api/v1/auth/logout` deletes the row) are immediate.
- **Opaque token vs JWT**: opaque = random string + database lookup, instantly revocable, no key to rotate, nothing to leak in the payload. JWT = signed self-contained token, no lookup (scales without a shared store, good for many services), but cannot be revoked before expiry unless you add a deny list (which brings the lookup back), and the signing key must be managed. For one application with one database, opaque is simpler and safer. In an interview: "I chose opaque tokens; with microservices I would consider JWT or OAuth2/OIDC with short TTL and refresh tokens."

## 5. Roles, access_control and voters
- Roles on the user: `ROLE_VIEWER`, `ROLE_OPERATOR`, `ROLE_ADMIN`; `role_hierarchy` makes admin ⊃ operator ⊃ viewer. `User::getRoles()` always adds `ROLE_VIEWER`.
- **`access_control`** (coarse, by URL and HTTP method, before the controller): creating stations needs admin; changing stations and starting/stopping sessions needs operator; everything else needs viewer. Order matters, first match wins. The regexes must match the real routes (see the YAML-routed session endpoints).
- **Voter** (fine, one object): `src/Security/Voter/StationVoter.php`. `STATION_EDIT`: admins always, operators only if the station is not in maintenance. `STATION_DELETE`: admins only. Used as `#[IsGranted(StationVoter::EDIT, subject: 'station')]` on the controller method and `is_granted('STATION_EDIT', station)` in Twig. A voter has `supports()` ("is this my attribute and subject?") and `voteOnAttribute()` (grant or deny); the default strategy is *affirmative* (one "yes" is enough).
- Why two layers: `access_control` runs before payload parsing and the database, so a viewer gets 403 immediately; the voter needs the loaded object.

## 6. Securing Swagger UI
`/api/doc` and `/api/doc.json` are on the `main` firewall (session): you must sign in at `/login` first (viewer or above). The OpenAPI document declares a `bearerAuth` scheme (`nelmio_api_doc.yaml`), so the **Authorize** button in Swagger UI accepts the API token for "Try it out". The sign-in operation itself says `security: []` (no token needed).

## 7. Try it yourself
```bash
# 1. Create the synthetic development users (idempotent, refuses APP_ENV=prod)
docker compose --env-file .env.docker exec php php bin/console app:dev-users:create
```
| E-mail | Password | Role |
|---|---|---|
| `viewer@example.test` | `viewer-dev-password` | read only |
| `operator@example.test` | `operator-dev-password` | + start/stop sessions, edit stations that are not in maintenance |
| `admin@example.test` | `admin-dev-password` | + create/delete stations, edit any |

These passwords are public and only for local development.

**Browser:** open <http://localhost:8080> → you are redirected to `/login`. After sign-in open <http://localhost:8080/api/doc>, click **Authorize**, paste a token (from the steps below), try an endpoint.

**Postman:**
1. New request `POST http://localhost:8080/api/v1/auth/token`, Body → raw → JSON: `{"email":"operator@example.test","password":"operator-dev-password"}` → Send. Copy `token` from the response.
2. Easier for repeated use: in the same request's **Tests** tab add `pm.collectionVariables.set("token", pm.response.json().token);`.
3. On the collection (or each request): Authorization tab → Type **Bearer Token** → Token `{{token}}`.
4. `GET http://localhost:8080/api/v1/auth/me` → your e-mail and roles. `GET /api/v1/stations` → 200. `POST /api/v1/stations` as operator → 403 problem+json; as admin → 201.
5. `POST /api/v1/auth/logout` revokes the token; the next call gives 401.

**curl:**
```bash
TOKEN=$(curl -s -X POST localhost:8080/api/v1/auth/token -H 'Content-Type: application/json' \
  -d '{"email":"viewer@example.test","password":"viewer-dev-password"}' | php -r 'echo json_decode(stream_get_contents(STDIN))->token;')
curl -s localhost:8080/api/v1/auth/me -H "Authorization: Bearer $TOKEN"
```
Throttling: five wrong passwords for the same e-mail within 5 minutes give HTTP 429 (also for the correct password until the window passes).

## 8. Where to look in the code
`config/packages/security.yaml`, `src/Entity/User.php`, `src/Entity/ApiToken.php`, `src/Security/ApiTokenService.php`, `ApiTokenHandler.php`, `ApiTokenSuccessHandler.php`, `ApiProblemSecurityHandler.php`, `src/Security/Voter/StationVoter.php`, `src/Controller/SecurityController.php`, `src/Controller/Api/V1/AuthController.php`, `templates/security/login.html.twig`, tests in `tests/Security/` and the helper `tests/Support/Authentication.php`.

## 9. Common mistakes
- Putting a catch-all `access_control` rule first (it hides the specific ones below it).
- Forgetting `stateless: true` on an API firewall (sessions and cookies leak into the API; CSRF questions appear).
- Authorizing only in the UI (hidden buttons) and not on the server.
- Telling the attacker too much ("unknown e-mail" vs "wrong password").
- Storing API tokens in clear text; long-lived tokens without revocation.
- Role checks scattered in controllers instead of `access_control` + voters.
- **Logout is a CSRF target.** A GET `/logout` link lets any page sign the user out (`<img src="/logout">`). Ours is a POST with a token (`enable_csrf: true`; the header renders the form); a GET is 405, a forged token 403. Found by the cloud review ([011](../features/011-ultrareview-fixes.md)).
- **`/auth/me` returns the reachable roles** (`RoleHierarchyInterface`): an admin sees ROLE_ADMIN, ROLE_OPERATOR and ROLE_VIEWER, so a client can test for `ROLE_OPERATOR`. `getRoles()` alone returns only the stored ones.
- **Credentials must be JSON.** `json_login` ignores form data; the placeholder controller then answers 415 problem+json, not a 500.
- `json_login` reacts to the `check_path` for every HTTP method: a DELETE with a JSON content type there is treated as a login attempt (we hit this; logout is `POST /api/v1/auth/logout`).
- Testing with `loginUser()` and assuming it proves the real firewall behaviour (it injects a token directly). Our tests also use the real login form and real tokens.

## 10. Interview questions
- **Authentication vs authorization?** Who you are vs what you may do. 401 vs 403.
- **What is a firewall in Symfony?** A request matcher plus a set of authenticators and policies (stateless or session, entry point). The first match wins; it is not a network firewall.
- **What happens on a request with a bearer token?** The firewall matches, `access_token` extracts the token, our handler maps it to a `UserBadge`, the user provider loads the user, the token is stored, `access_control` and voters run.
- **Voter vs access_control vs `#[IsGranted]`?** access_control: URL/method/role. `#[IsGranted]`: declarative check on a controller. Voter: the logic for an object-level decision, called by both and by `is_granted` in Twig.
- **Session vs token authentication?** Session: server stores state, browser sends a cookie, needs CSRF protection. Token: client sends it each time, no server session, fits APIs.
- **How do you protect against brute force?** `login_throttling` (rate limiter keyed by e-mail + IP), generic error messages, strong password hashing.
- **How would you add OAuth2/SSO?** A dedicated authenticator or a bundle (OIDC with Keycloak/Entra ID); the firewall/voter model stays the same.
- **CSRF in an API?** Not relevant for bearer tokens sent in a header (the browser does not add it automatically); relevant for cookie sessions (our web forms use Symfony's CSRF tokens).
- **Where do roles come from for a token?** From the user loaded for that token on every request, so a role change applies immediately.
