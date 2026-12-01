# ADR-0007: Web UI conventions for CRUD

- **Status:** Accepted
- **Date:** 2026-11-28
- **Task:** [002.2](../features/002.2-station-management.md)

## Context
The operator interface for charging stations needs list, create, show, edit and delete pages. The entity has a required constructor and no serial-number setter ([ADR-0003](0003-charging-station-data-model.md)), and the serial number must not be editable.

## Decision
- **Thin controller, no service layer** for plain CRUD: `StationController` reads through `ChargingStationRepository` and writes through the entity manager. A service is introduced when real business rules appear.
- **404 by route-model binding:** actions take `ChargingStation $station`; a missing `{id}` throws `NotFoundHttpException`. Routes restrict `{id}` to digits. A friendly `error404.html.twig` replaces the default error page when debug is off.
- **One form type for create and edit** on the entity itself, so the entity constraints stay the only validation rules (no DTO). Create builds the entity in `empty_data` and reads the serial number from an **unmapped** field; the edit form has no serial field at all, so an extra submitted `serialNumber` is rejected as an extra field.
- **Blank fields:** the entity setters reject `null`, so each field has a `setter` callback that turns a blank value into one that fails validation (`''`, `0.0`), and the status field has a `NotBlank` constraint. Users see validation messages instead of a 500 error.
- **Invalid forms answer HTTP 422** (Symfony convention, needed by Turbo); success is Post/Redirect/Get with a flash message.
- **Delete uses a confirmation page and a POST** with a CSRF token (`delete-station-<id>`). A GET never deletes.
- A unique-constraint violation at flush time (a concurrent request with the same serial number) is caught and shown as a form error.

## Consequences
- Business rules added later (for example status transitions) should move into a service instead of growing the controller.
- Form CSRF is Symfony's stateless variant: tests must send a same-origin `Origin` header, which a real browser does.
- Deleting a station will need a rule once other data references it.
- The race-condition path (concurrent duplicate serial) is handled but has no automated test.

## Update (2026-12-01, implementation evolved)
- "No service layer" no longer holds: writes go through `StationService` since the API needed the same rules ([ADR-0008](0008-rest-api-conventions.md)).
- Deleting a station now has the rule foreseen above: refused when it has sessions ([ADR-0009](0009-charging-sessions.md)).

## Alternatives considered
- DTO with duplicated constraints: rejected, a second set of rules to keep in sync.
- Serial number setter on the entity: rejected, it would weaken the identity rule for one form.
- JavaScript `confirm()`/Turbo confirm for delete: rejected, not testable here and useless without JavaScript.
