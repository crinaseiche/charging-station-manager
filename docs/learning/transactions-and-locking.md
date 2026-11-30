# Transactions, pessimistic and optimistic locking

Decision records: [ADR-0009](../decisions/0009-charging-sessions.md) (sessions) and [ADR-0010](../decisions/0010-asynchronous-payments-with-messenger.md) (payments).

## 1. Why this matters
Two requests can touch the same data at the same time. Without a rule you get lost updates, duplicates, or deleted rows that someone is still using. Our concrete problems:
1. Two operators start a session on the **same station** at once → only one may win.
2. A station is **deleted** while a session is being created on it.
3. Two requests **stop the same session** → one cost, one payment, one clean error for the loser.
4. A payment message is delivered twice → one charge, one invoice.

## 2. Transactions (ACID in one paragraph)
A transaction groups statements so they all succeed or none do (atomic), keep the data valid (consistent), do not see each other half-done (isolated), and survive a crash after commit (durable). MySQL InnoDB default isolation is REPEATABLE READ.
- `EntityManager::flush()` already wraps its SQL in a transaction.
- For several steps (session update + payment insert + queue message) we use an explicit one: `src/Service/Transactions.php` (`beginTransaction`, callback, `flush`, `commit`, `rollBack` on any throwable).
- **Why not `EntityManager::wrapInTransaction()`?** It closes the EntityManager when the callback throws. Our business conflicts (409) are exceptions too, and a closed manager breaks the rest of the request and the worker. `Transactions::run()` only rolls back.
- Laravel comparison: `DB::transaction(fn () => ...)`, which also rolls back and rethrows.

## 3. Pessimistic locking ("take the lock first")
`SELECT ... FOR UPDATE` locks the rows it reads until the transaction ends; other transactions that want the same rows **wait**.
- **Starting a session** (`SessionService::start`): `find(ChargingStation::class, $id, LockMode::PESSIMISTIC_WRITE)` inside a transaction. Two starts for one station run one after the other: the second sees the first one's active session and gets 409. MySQL has no partial unique index ("unique only where status = active"), so the lock is the clean way to enforce "one active session per station".
- **Deleting a station** (`StationService::delete`) takes the **same lock** and then checks for sessions. Delete and start cannot interleave; if a start wins, the delete sees a session and answers 409; if the delete wins, the start finds no station (404). The foreign key `ON DELETE RESTRICT` is the last safety net.
- **Stopping a session** (`SessionService::stop`): `refresh($session, PESSIMISTIC_WRITE)` reloads the row under a lock so a concurrent stop waits, then sees `completed` and answers 409 (instead of racing to the unique payment insert).
- **Processing a payment** (`PaymentService::process`): lock the payment row, skip it if final.
- Costs: waiting (a lock wait timeout of 50 s by default), deadlocks if different code locks rows in different orders (always lock in the same order), long transactions block others (do not call slow external services while holding a lock; our simulated provider call is the known exception, see ADR-0010).
- Tests: `tests/Service/SessionServiceTest.php` holds the station row on a **second connection** and asserts that `start()` and `delete()` time out (`LockWaitTimeoutException`): proof that both really take the lock.

## 4. Optimistic locking ("check at the end")
No lock while thinking; detect a change when writing. `ChargingSession` has `#[ORM\Version] int $version`; Doctrine adds `WHERE id = ? AND version = ?` to every UPDATE and increments the version; if no row matches it throws `OptimisticLockException`. `SessionService::stop` also compares the version it read at the start of the request with the one it sees after taking the row lock, and reports "changed by another request" (409).
- Good when conflicts are rare and holding a lock during user think-time would be wrong (a user edits a form for minutes).
- Bad when conflicts are frequent (many retries).
- A failed flush closes the EntityManager; the request must end there.
- Test: `testStopFailsWhenTheSessionWasChangedByAnotherRequest` bumps `version` in the database between load and stop.

## 5. Which one when?
| Situation | Choice | Why |
|---|---|---|
| Insert a new row that must be unique per parent | pessimistic lock on the parent (or a unique index) | there is no row to version yet |
| Short critical section on existing rows | pessimistic | simple, guaranteed |
| Long user edits, rare conflicts | optimistic | no lock held |
| Duplicate prevention for retries | unique constraint + idempotency key | works across processes and crashes |

## 6. Related patterns we use
- **Unique constraints** are the strongest guard: `payment.session_id`, `payment.idempotency_key`, `invoice.payment_id`, `charging_station.serial_number`. Catch the violation and translate it (`DuplicateSerialNumberException` → 409).
- **Transactional outbox**: write the business data and the Messenger message in one transaction ([messenger-and-payments.md](messenger-and-payments.md)).
- **Idempotency**: repeating an operation gives the same result; required with at-least-once delivery.

## 7. Try it
```bash
docker compose --env-file .env.docker exec php php bin/phpunit tests/Service/SessionServiceTest.php
```
Manual two-terminal experiment (dev database, synthetic station id `N`): in terminal A open a MySQL session (DBeaver or `mysql`), `BEGIN; SELECT id FROM charging_station WHERE id = N FOR UPDATE;` and keep it open; in terminal B `POST /api/v1/stations/N/sessions` hangs until A runs `ROLLBACK;` (or fails with a lock timeout after 50 s). Do this only on throw-away data.

## 8. Common mistakes
- Check-then-insert without a lock or unique key (two requests both pass the check).
- Locking after the check instead of before.
- Locking rows in different orders in different code paths (deadlock).
- Calling slow APIs inside a transaction.
- Catching an exception and continuing to use a closed EntityManager.
- Believing a transaction alone prevents duplicates (under REPEATABLE READ two transactions can both read "no active session").

## 9. Interview questions
- **How do you guarantee one active session per station?** Lock the station row (`FOR UPDATE`), check, insert, commit; a unique key on a generated "active" column is an alternative.
- **Pessimistic vs optimistic?** Wait first vs detect at the end; choose by conflict rate and lock duration.
- **What is a deadlock and how do you avoid it?** Two transactions waiting for each other's locks; lock in a consistent order, keep transactions short, retry on deadlock.
- **What isolation levels exist?** READ UNCOMMITTED, READ COMMITTED, REPEATABLE READ (MySQL default), SERIALIZABLE; they trade consistency for concurrency.
- **Why can a transaction not replace a unique constraint?** Concurrent transactions can each see a consistent snapshot without the other's insert.
- **What does `SELECT ... FOR UPDATE` do under InnoDB?** Row locks (and gap locks depending on the index/isolation) held until commit/rollback.
