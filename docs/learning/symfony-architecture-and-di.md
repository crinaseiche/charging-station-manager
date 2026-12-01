# Symfony architecture, request lifecycle, service container and autowiring

## 1. The big picture
Symfony is a set of components glued by the **HttpKernel**. A request becomes a response through events. Everything else (routing, security, controllers, serializer, Doctrine) is a service in the **container**.

Laravel comparison: HttpKernel ≈ Laravel's HTTP kernel + middleware pipeline, but Symfony uses **kernel events** and listeners instead of a middleware stack; the container ≈ Laravel's service container, but Symfony compiles it ahead of time (fast, errors found at build time); `config/` YAML+attributes ≈ `config/*.php` + `routes/*.php`.

## 2. Request lifecycle in our app (follow one request)
`GET /api/v1/stations` with a token:
1. `public/index.php` (Nginx → PHP-FPM) boots `src/Kernel.php` (`MicroKernelTrait`: loads `config/packages/*.yaml`, `config/routes/*.yaml`, `config/services.yaml`) and creates a `Request`.
2. Event `kernel.request`, in this order: the **router** (priority 32) matches the path to a route and puts `_controller` in the request, then the **Security firewall** (`api`, priority 8) authenticates the bearer token.
3. `access_control` check, still inside the firewall.
4. **Controller resolution** and **argument resolvers**: `ChargingStation $station` is loaded from `{id}` (route-model binding via `MapEntity`).
5. Event `kernel.controller_arguments`, in this order: `#[IsGranted]` (priority 20), then `#[MapQueryString]` / `#[MapRequestPayload]` (priority 0) build and validate the DTO. So a user without permission gets 403 before the body is looked at.
6. The **controller** runs (`App\Controller\Api\V1\StationController::list`) and returns a `Response` (`$this->json(...)`).
7. Events `kernel.response` / `kernel.finish_request`; the response is sent; `kernel.terminate`; services tagged `kernel.reset` are reset (important for long-running workers).
8. Any exception becomes a `kernel.exception` event: Security first, then our `App\EventListener\ApiExceptionListener` (problem+json for `/api/*`), else Symfony's error pages (`templates/bundles/TwigBundle/Exception/error404.html.twig`, `error403.html.twig`).

Try: `docker compose --env-file .env.docker exec php php bin/console debug:router`, `debug:event-dispatcher kernel.request`, `debug:firewall`.

## 3. Configuration and environments
- `APP_ENV` = `dev`, `test`, `prod`. `config/packages/foo.yaml` applies everywhere; a `when@test:` block applies to one environment (see `messenger.yaml`: `in-memory://` transport in tests).
- `.env` (committed, safe defaults) → `.env.local` (ignored, real values like `APP_SECRET`) → real environment variables (Docker Compose injects `DATABASE_URL`). Details: [ADR-0002](../decisions/0002-environment-configuration-and-credentials.md).
- `%kernel.environment%`, `%app.tariff.price_cents_per_kwh%` are **parameters** (`config/services.yaml`). Inject them with `#[Autowire('%app.tariff.currency%')]`.

## 4. Service container, dependency injection, autowiring
- A **service** is an object the container builds once and reuses (shared). `config/services.yaml` says: every class in `src/` is a service (`App\: resource: '../src/'`), with `autowire: true` and `autoconfigure: true`.
- **Autowiring**: Symfony reads the constructor **type hints** and injects the matching service. Example `src/Service/SessionService.php` asks for `EntityManagerInterface`, `ChargingSessionRepository`, `CostCalculator`, `Transactions`, `PaymentService`, `ClockInterface`: all resolved by type. Scalars need `#[Autowire(...)]`.
- **Autoconfiguration**: implementing an interface or using an attribute tags the service automatically: `#[AsMessageHandler]` → Messenger handler, `#[AsEventListener]` → listener, `EventSubscriberInterface` → subscriber, `#[AsCommand]` → console command, `#[AsSchedule]` → schedule, `Voter` subclass → voter.
- **Interfaces and one implementation**: `PaymentProvider` has one class (`SimulatedPaymentProvider`), so autowiring picks it. With two you add an alias or `#[Autowire(service: ...)]`.
- The container is **compiled** into `var/cache/<env>/`: `php bin/console lint:container` (part of `composer ci`) checks every service can be built. `debug:container PaymentService` shows how a service is wired; `debug:autowiring Clock` lists autowireable types.
- **Controllers** are services too; actions can also receive services as arguments (`StationService $stations`), which keeps constructors small.
- Laravel comparison: Laravel resolves by type at runtime via reflection too, but registration is explicit in providers (or automatic for simple classes); Symfony's default is "everything in `src/` is a service".

## 5. Where logic lives in this project
Thin controllers (`src/Controller/*`: HTTP in, HTTP out) → services with business rules (`src/Service/*`) → repositories for queries (`src/Repository/*`) → entities (`src/Entity/*`). DTOs for the API contract (`src/Api/*`). Events/messages for side effects (`src/Event`, `src/Message`). See [ARCHITECTURE.md](../ARCHITECTURE.md).

## 6. Common mistakes
- Injecting the container (service locator) instead of the dependency.
- Logic in controllers (hard to test, duplicated between web and API: that is why `StationService` exists).
- Forgetting that services are shared: keep them **stateless** (workers reuse them for thousands of messages).
- Putting secrets in `.env` (committed); use `.env.local`/real env vars/Symfony secrets.
- Cache surprises: after changing config in prod you must clear/warm the cache (`cache:clear`).

## 7. Interview questions
- **What happens when a request hits Symfony?** (Section 2.)
- **What is the service container? What is autowiring?** Object factory + registry; autowiring resolves constructor arguments from type hints.
- **Event listener vs subscriber?** Listener: one method for one event, registered by attribute/config. Subscriber: a class that declares several events in `getSubscribedEvents()`.
- **Why compile the container?** Speed (no reflection at runtime) and early errors.
- **Dev vs prod differences?** Debug, profiler, cache warmup, error pages, logging.
- **How do you pass configuration to a service?** Parameters + `#[Autowire]`, or environment variables with `%env(...)%`.
- **Symfony vs Laravel?** Components and explicit architecture and events vs a full-stack framework with facades and conventions; both have DI containers, ORMs (Doctrine data-mapper vs Eloquent active-record), queues, and test helpers.
