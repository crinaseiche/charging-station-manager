# DynamoDB: key design, access patterns and trade-offs (Task 020)

Everything here runs against **DynamoDB Local** in Docker: the same API as AWS, none of its infrastructure. Results: [Task 020](../features/020-dynamodb-telemetry-store.md). Decision: [ADR-0017](../decisions/0017-dynamodb-for-telemetry.md).

## Vocabulary (short)
- **Item**: one record (like a row), any attributes except the key. **Table**: a set of items; no fixed columns.
- **Partition key (PK)**: hashed to choose the *partition* (storage node) an item lives on. Every fast read needs it.
- **Sort key (SK)**: orders items with the same PK; allows ranges (`BETWEEN`, `begins_with`). PK + SK = **composite primary key**.
- **Item collection**: all items with the same PK. Here: one station's readings plus its `LATEST` item.
- **GSI (global secondary index)**: a copy of the items re-keyed by other attributes, maintained asynchronously.
- **Query**: reads one partition by key. **Scan**: reads the whole table. **RCU/WCU**: read/write capacity units (cost and throughput).
- **Condition expression**: the write happens only if a condition on the current item holds, atomically.

## Design: access patterns first
MySQL design starts from entities and normalises; DynamoDB design starts from the questions and shapes the keys so each question is one Query or GetItem.
```
AP1 station's readings in a range ─► Query  PK=STATION#7  SK BETWEEN READING#<from> AND READING#<to>#~
AP2 station's latest reading      ─► GetItem PK=STATION#7 SK=LATEST          (ConsistentRead optional)
AP3 all readings of one day       ─► Query  GSI1PK=DAY#2026-12-14#0 … #3     (4 write shards)
AP4 store once, latest forward    ─► PutItem attribute_not_exists(PK) + UpdateItem measuredAt < :new
```
Code: `src/Telemetry/DynamoDb/TelemetryTable.php` (keys), `DynamoMeterReadingStore.php` (writes), `TelemetryReadings.php` (reads), API in `src/Controller/Api/V1/TelemetryController.php`.

## Labs
Run from the project folder; each `app:dynamodb:lab` experiment uses its own `lab-*` table.
1. **Store through RabbitMQ.** `app:dynamodb:setup`, `app:telemetry:publish --count=200`, then `exec -e TELEMETRY_SINK=dynamodb php ... app:telemetry:consume-native --idle=3`. Observe "200 stored". The duplicate case (same reading twice → stored once) is shown by the test `testAReadingIsStoredOnceUnderItsCompositeKey` in `tests/Telemetry/DynamoMeterReadingStoreTest.php`.
2. **API pagination.** Create a station with id 1 (web UI), get a token, call `/api/v1/stations/1/readings?limit=5`, then pass `nextCursor` back (the cursor keeps the first page's time range). Send `?cursor=abc`: 400 (a changed character may still decode to a valid position of your own station, so not every edit is a 400). Observe there is no page number and no total. Offsets such as `+01:00` must be URL-encoded (`%2B01:00`); `Z` needs nothing.
3. **Query vs Scan.** `app:dynamodb:lab query-vs-scan --items=20000`: same 1000 results; Query read 1000 items (25 RCU), Scan read 20 000 (499.5 RCU, 4 pages).
4. **Concurrency.** `app:dynamodb:lab concurrency`: the naive read-modify-write lost 132 of 200 increments; optimistic locking (`version = :expected`) kept all 200 with 524 retries; `ADD` kept all 200 with no retries.
5. **Consistency.** `app:dynamodb:lab consistency`: strong read costs 1 RCU vs 0.5; a strong read on a GSI is refused.
6. **Hot partitions.** `app:dynamodb:lab hot-partition --items=10000`: share of the hottest key with 1, 4, 16 shards.
7. **TTL.** `app:dynamodb:lab ttl --wait=90`: expired items stay; the filter hides them.
8. **NoSQL Workbench (optional).** Connect to `127.0.0.1:8000`, open `csm-telemetry`, look at the item types side by side.

## Behaviour worth knowing (verified here)
- AsyncAws `getItems()` silently fetches *all* pages; `getItems(true)` is one page. Iterating a Query result yields items, not pages.
- A failed condition is a normal outcome (duplicate, out of order), not an error; AsyncAws logs it as an error unless the logger is removed.
- DynamoDB Local: one copy (eventual reads are never stale), no throttling, TTL deletion not observed within 90 s, more parallel writers were slower (45/s with 4 workers vs 106/s with 1).

## Interview questions (short answers)
**1. When would you choose DynamoDB over MySQL?** Known access patterns, very high or spiky volume, simple key lookups and range reads, no joins: telemetry here. Keep MySQL for transactional business data with relations and ad-hoc reporting (sessions, payments).

**2. How did you design the keys?** From the access patterns: `PK=STATION#id`, `SK=READING#<ISO time>#<id>` makes "a station's readings in a time range, newest first" one Query. The time goes first in the sort key so string order is time order.

**3. Why a GSI, and why sharded?** The daily cross-station export needs a different key (the day). One key per day would put every write of the day on one partition (about 1000 WCU/s limit on AWS); `DAY#date#0..3` spreads it, at the price of 4 Queries per export.

**4. Query vs Scan?** Query reads one item collection by key; Scan reads everything and filters afterwards, and you pay for everything read. Measured locally: 1000 vs 20 000 items read for the same result.

**5. How is idempotency achieved without an inbox table?** The key is deterministic (station, time, reading id), so a redelivered reading fails `attribute_not_exists(PK)`. The "latest" update has its own condition (`measuredAt < :new`), so repeats and late readings do nothing. Caveat: the same reading id re-sent with a *different* time is a second item here, while MySQL (unique `reading_id`) treats it as a duplicate; matching that would need a guard item `READINGID#<id>` written in the same transaction.

**6. Why no transaction for reading + latest?** `TransactWriteItems` doubles the cost and conflicts on the hot latest item. Both writes are idempotent instead, and the latest update is re-attempted on redelivery, so a crash in between heals.

**7. Optimistic locking in DynamoDB?** Keep a `version` attribute; write with `ConditionExpression version = :expected`; on `ConditionalCheckFailed` re-read and retry. For pure counters use `ADD`, which is atomic on the server. Measured: naive 68/200, optimistic 200/200 (524 retries), atomic 200/200.

**8. Eventually vs strongly consistent reads?** Eventual: half the cost, may miss writes from the last moment (replicas update asynchronously). Strong: sees all acknowledged writes, not available on GSIs (verified: refused) or across regions.

**9. How do you paginate?** `Limit` + `LastEvaluatedKey` → `ExclusiveStartKey`. No offset, no cheap total count. The API turns the sort key plus the first page's range into an opaque cursor: the partition key always comes from the URL, so a cursor cannot reach another station, and a moving default window cannot invalidate it. A filter (here: expired items) runs after `Limit`, so pages can be short.

**10. What is a hot partition and how do you avoid it?** A key receiving more traffic than one partition serves. Spread writes with high-cardinality keys or write sharding; avoid keys like "today" or a global counter. Our `LATEST` item per station is a deliberate hot item; at high frequency it would need sampling or a cache.

**11. How does TTL work?** An epoch attribute; AWS deletes expired items in the background, typically within days, for free. Reads still return them until then, so filter. DynamoDB Local did not delete them in our test.

**12. What could you not test locally?** Throttling, partition splits, adaptive capacity, on-demand scaling, replication lag, Streams, global tables, IAM and cost. The local numbers measure the emulator, not DynamoDB.

**13. How would you take this to production?** IAM role instead of keys, on-demand or provisioned capacity with alarms on throttling, batch writes in the consumers, time-bucketed partition keys for long-lived stations, Streams for downstream projections, point-in-time recovery.
