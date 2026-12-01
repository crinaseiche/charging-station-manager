# Doctrine ORM: entities, relationships, Unit of Work, repositories and migrations

## 1. The idea
Doctrine is a **data mapper**: entities are plain PHP objects that know nothing about the database; the `EntityManager` maps them to rows. Laravel's Eloquent is **active record**: the model itself saves and queries (`$station->save()`).

| | Doctrine (ours) | Eloquent |
|---|---|---|
| Entity | `src/Entity/ChargingStation.php` (plain class, attributes for mapping) | `Model` subclass |
| Save | `$em->persist($x); $em->flush();` | `$x->save()` |
| Query | repository / QueryBuilder / DQL | query builder / `Model::where()` |
| Relations | `#[ORM\ManyToOne]` ... | `belongsTo()` ... |
| Schema | migrations generated from entities (`doctrine:migrations:diff`) | hand-written migrations |

## 2. Entities and mapping (our code)
- `ChargingStation`: constructor takes the required fields (a valid object from the start), no setter for `serialNumber` (immutable by design), `#[ORM\HasLifecycleCallbacks]` + `#[ORM\PreUpdate]` keep `updatedAt` current ([ADR-0004](../decisions/0004-timestamps-with-lifecycle-callbacks.md)).
- Types: `Types::DATETIME_IMMUTABLE`, backed enums (`enumType: StationStatus::class`), `INTEGER` for money in cents (no floats for money), `JSON` for roles.
- Validation constraints live on the entity (`#[Assert\...]`, `#[UniqueEntity]`) and are the single source of business rules.

## 3. Relationships and foreign keys
| Relation | Our example | Notes |
|---|---|---|
| Many-to-one | `ChargingSession::$station` → `ChargingStation` (`#[ORM\ManyToOne]`, `JoinColumn(nullable: false, onDelete: 'RESTRICT')`) | the **owning side** holds the foreign key |
| One-to-one | `Payment::$session`, `Invoice::$payment` (unique FK) | one payment per session, one invoice per payment |
| Many-to-one | `ApiToken::$user` (`onDelete: 'CASCADE'`) | deleting a user deletes the tokens |

- We deliberately have **no inverse side** (`ChargingStation::$sessions`): a bidirectional mapping adds loading/ordering pitfalls and was not needed. You can query sessions through the repository.
- `onDelete: 'RESTRICT'` is a database-level rule: the database itself refuses to delete a station that has sessions (the application also checks first, see [transactions-and-locking.md](transactions-and-locking.md)). `CASCADE` deletes children; use it only for data that has no value without the parent (tokens), never for billing history.
- Doctrine auto-creates an index for each foreign key; an explicit composite index (`#[ORM\Index(columns: ['station_id','status'])]`) can make that one redundant; MySQL still works, it is a small waste (noted in the feature doc).

## 4. The Unit of Work (the key concept)
The `EntityManager` keeps an **identity map** (one object per row per request) and a **Unit of Work** that tracks changes.
- `find()` / queries return **managed** entities; changing a managed object marks it dirty.
- `persist($new)` schedules an INSERT; `remove($x)` schedules a DELETE.
- `flush()` computes all changes and executes the SQL **in one transaction**, in a safe order (inserts, updates, deletes).
- `clear()` detaches everything; `refresh($x)` reloads the row into the object (we use `refresh($session, LockMode::PESSIMISTIC_WRITE)` in `SessionService::stop`).
- Consequences we ran into: a second `find()` returns the **same object** (stale data in tests unless you `clear()`); a **failed `flush()` closes the EntityManager** (any further use throws "EntityManager is closed"); `wrapInTransaction()` closes it on any exception (so we wrote `src/Service/Transactions.php`).
- In a worker (long-running) the EntityManager lives across messages; Symfony's Doctrine Messenger middleware clears it after each message.

## 5. Repositories and queries
- `src/Repository/*Repository.php` extend `ServiceEntityRepository` (autowired). Simple lookups: `findOneBy(['station' => $s, 'status' => ...])`.
- **QueryBuilder** for dynamic queries: `ChargingStationRepository::search()` (filters, `LIKE` with escaped wildcards, whitelisted sort, `setFirstResult/setMaxResults`) and `ChargingSessionRepository::search()` (**fetch join**: `->join('s.station','st')->addSelect('st')` in its second step, after the ids of the page, loads stations together with the sessions, preventing N+1).
- **N+1** = one query for the list plus one query per row for a relation. Prevent with a fetch join, or select only what you need. We test it: `SessionApiTest::testTheListUsesTheSameNumberOfQueriesForOneAndForManySessions` compares query counts using the profiler.
- Prefer `COUNT` queries and `IDENTITY(s.station)` instead of joining when you only need the id.
- DQL/QueryBuilder vs raw SQL: use DBAL (`$connection->fetchAllAssociative`) for reports that do not map to entities (see the reporting feature).

## 6. Migrations
- Generated from the entity diff: `php bin/console doctrine:migrations:diff`, then **review and clean** the file (we remove the "auto-generated" comments and write a description). Apply with `doctrine:migrations:migrate`.
- `composer db:migrate-check` (part of CI) drops and recreates the **test** database (guarded: the name must end in `_test`), runs all migrations and validates that mapping and schema agree (`doctrine:schema:validate`).
- Never edit a migration that has run elsewhere; add a new one. Safe patterns (expand/contract): see [legacy-code-and-compatibility.md](legacy-code-and-compatibility.md).

## 7. Try it
```bash
docker compose --env-file .env.docker exec php php bin/console doctrine:mapping:info
docker compose --env-file .env.docker exec php php bin/console doctrine:schema:validate
docker compose --env-file .env.docker exec php php bin/console doctrine:migrations:status
docker compose --env-file .env.docker exec php php bin/console debug:container --parameter=kernel.environment
```
In the web debug toolbar (dev) the Doctrine panel lists every query of a page.

## 8. Common mistakes
- Using floats for money; storing local times without a zone.
- Forgetting `flush()` (nothing is saved) or flushing in a loop (slow).
- Lazy-loading a relation inside a loop (N+1).
- Cascading deletes on important data.
- Business rules only in the UI; entity constructors that allow invalid objects.
- Reusing the EntityManager after an exception.

## 9. Interview questions
- **Data mapper vs active record?** Mapper keeps entities free of persistence, easier to test and to evolve; active record is simpler and faster to write.
- **What does `flush()` do?** Computes the change set from the Unit of Work and runs INSERT/UPDATE/DELETE in one transaction.
- **Owning vs inverse side?** The owning side has the foreign key and is what Doctrine writes.
- **`persist` vs `merge`?** `persist` makes a new object managed; there is no `merge` in ORM 3 (use `find` and update).
- **How do you avoid N+1?** Fetch joins, `EXTRA_LAZY` collections, batch queries, DTO/array hydration for read models.
- **Lazy loading and proxies?** Relations are loaded on first access through generated proxies/ghost objects.
- **How do you handle schema changes with zero downtime?** Expand/contract migrations, nullable-first columns, backfill in batches, deploy code that works with both schemas.
