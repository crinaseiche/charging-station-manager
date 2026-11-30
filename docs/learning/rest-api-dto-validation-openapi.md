# REST API: DTOs, validation, serialization, errors and OpenAPI

Decision record: [ADR-0008](../decisions/0008-rest-api-conventions.md) (plus [ADR-0009](../decisions/0009-charging-sessions.md), [ADR-0011](../decisions/0011-authentication-and-authorization.md)).

## 1. The contract in one table (version 1)
| Method and path | Role | Success | Typical errors |
|---|---|---|---|
| `POST /api/v1/auth/token` | public | 200 token | 401, 429 |
| `GET /api/v1/stations` (page, limit, status, q, sort) | viewer | 200 `{data, meta}` | 401, 422 |
| `GET /api/v1/stations/{id}` | viewer | 200 | 404 |
| `POST /api/v1/stations` | admin | 201 + `Location` | 403, 409, 422 |
| `PUT` / `PATCH /api/v1/stations/{id}` | operator (voter) | 200 | 403, 404, 422 |
| `DELETE /api/v1/stations/{id}` | admin | 204 | 404, 409 (has sessions) |
| `POST /api/v1/stations/{id}/sessions` | operator | 201 + `Location` | 404, 409, 422 |
| `POST /api/v1/sessions/{id}/stop` | operator | 200 | 404, 409, 422 |
| `GET /api/v1/sessions`, `/{id}`, `/{id}/payment` | viewer | 200 | 404 |

Live documentation: sign in at `/login`, open <http://localhost:8080/api/doc> (Swagger UI) or `/api/doc.json`.

## 2. Request flow for `POST /api/v1/stations`
Controller `src/Controller/Api/V1/StationController.php` is thin:
1. Argument resolver `#[MapRequestPayload]` reads the JSON body and **denormalizes** it into the DTO `App\Api\StationInput` (the serializer). Wrong types or unknown fields produce errors here (extra fields are rejected on purpose: `ALLOW_EXTRA_ATTRIBUTES => false`).
2. The same resolver **validates** the DTO (`Symfony\Component\Validator`). Violations become `422`.
3. The controller calls `StationService::create($input)`, which builds the entity and validates the **entity** constraints (`#[Assert\...]` and `#[UniqueEntity]` on `ChargingStation`). The rules live in one place, the entity.
4. The response is a `StationView` DTO (explicit public contract), serialized by `$this->json()`.

Why DTOs: the API contract does not change when the entity does; no accidental exposure of fields; no mass-assignment; the input DTO has uninitialized typed properties so "field missing" differs from "explicit null" (needed for PATCH).

Laravel comparison: `MapRequestPayload` + DTO ≈ `FormRequest` validation; the DTO plays the role of `$request->validated()`; `StationView` ≈ an API Resource.

## 3. PUT vs PATCH
PUT replaces the editable fields (all required; the serial number may be sent only with its current value); PATCH changes only the sent fields. Both are idempotent. `{}` PATCH is a no-op 200. The serial number is immutable by design ([ADR-0003](../decisions/0003-charging-station-data-model.md)).

## 4. Status codes we use (and why)
- `200`, `201` + `Location`, `204` (no body).
- `400` malformed JSON; `415` wrong content type.
- `401` not authenticated; `403` authenticated but not allowed.
- `404` unknown resource (also unknown station on start session).
- `409` **conflict with the current state** (station not active, active session exists, session already completed, station has sessions, duplicate serial in a race).
- `422` **valid JSON but invalid data** (validation failures, unknown fields, bad query parameters).
- `429` too many login attempts; `500` never leaks internals.

400 vs 422: 400 = the request could not be parsed; 422 = parsed but semantically invalid. 409 = the data is fine but the current state forbids it.

## 5. Errors: RFC 9457 problem details
`App\EventListener\ApiExceptionListener` turns every exception under `/api/` into `application/problem+json`:
```json
{"type":"about:blank","title":"Unprocessable Content","status":422,
 "detail":"The request data is invalid.",
 "violations":[{"field":"maxPowerKw","message":"This value should be positive."}]}
```
Security errors use the same shape (`ApiProblemSecurityHandler`). Clients can rely on one format.

## 6. Pagination, filtering, sorting
Offset pagination `page`/`limit` (max 100, page capped to avoid integer overflow) in `{data, meta:{page,limit,total,pages}}`. Filters are validated by `StationListQuery`/`SessionListQuery` (`#[MapQueryString]`). Sorting is a **whitelist** (`name`, `-maxPowerKw`, ...): never put a user-supplied string into `ORDER BY`. `q` escapes `%` and `_` for `LIKE`. Offset pagination is simple but gets slow on huge offsets and can skip rows when data changes; cursor (keyset) pagination fixes that.

## 7. Money and numbers
Money is **integer cents** + currency; JSON numbers are exact for integers. Meter readings and prices have **ranges** (see `ChargingSession::MAX_*`) so computations cannot overflow. Floats are used only for `maxPowerKw`.

## 8. OpenAPI (NelmioApiDocBundle)
The spec is generated from code: route + `#[OA\Get(...)]` attributes on controller methods, DTO classes (`#[OA\Property]`), argument resolvers (`MapRequestPayload`, `MapQueryString`) and `new Model(type: ...)`. Config: `config/packages/nelmio_api_doc.yaml` (areas, bearer scheme). `tests/Api/OpenApiDocTest.php` asserts that every operation appears, so the doc cannot drift silently. Known issue: swagger-php 7 deprecates `OpenApi\Attributes` but Nelmio 5.14 cannot use the replacement yet (ROADMAP open items).

The two controllers show both routing styles: `StationController` uses `#[Route]` attributes, `SessionController` uses `config/routes/api_sessions.yaml`. Same result; YAML keeps routes in one reviewable file and the controller free of routing metadata, attributes keep the route next to the code.

## 9. Try it
```bash
docker compose --env-file .env.docker exec php php bin/console debug:router --show-controllers | grep api_v1
docker compose --env-file .env.docker exec php php bin/console nelmio:apidoc:dump --format=yaml
docker compose --env-file .env.docker exec php php bin/phpunit tests/Api
```
Manual calls: see [security.md](security.md) (Postman, curl).

## 10. Common mistakes
- Returning entities directly (leaks fields, ties clients to your schema).
- Duplicating validation rules in DTO and entity.
- 200 with an error body; 500 for client mistakes; 404 vs 403 confusion (hiding existence is a choice).
- Unbounded lists, free-form sort fields, unescaped `LIKE`.
- Changing field names or meanings inside a version ([legacy-code-and-compatibility.md](legacy-code-and-compatibility.md)).

## 11. Interview questions
- **PUT vs PATCH vs POST?** Replace (idempotent), partial update (idempotent in practice), create/action (not idempotent).
- **Is DELETE idempotent?** The state after is the same; the status of the second call may differ (404).
- **How do you version an API?** URL (`/v1`) here; header/media type are alternatives; additive changes need no new version.
- **How do you validate input?** Type (serializer), shape (DTO), rules (validator constraints on the entity), state (service, 409).
- **How do you document it?** Generate OpenAPI from code, test that it is complete.
- **How do you make POST safe to retry?** Idempotency keys; our payment does it internally, a client-facing `Idempotency-Key` header would be the next step.
- **What is HATEOAS?** Links in responses; we only use `Location`.
- **Rate limiting?** Login throttling exists; a general API rate limiter (Symfony RateLimiter) is a possible next step.
