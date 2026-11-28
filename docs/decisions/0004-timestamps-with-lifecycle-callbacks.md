# ADR-0004: Timestamps with lifecycle callbacks

- **Status:** Accepted
- **Date:** 2026-11-28
- **Task:** [002.1](../features/002.1-charging-station-persistence.md)

## Context
Creation and last-modification timestamps must be maintained automatically.

## Decision
- `createdAt` and `updatedAt` are `DateTimeImmutable`, both set in the entity constructor, so a new object is always complete.
- A `#[ORM\PreUpdate]` method refreshes `updatedAt` (entity marked `#[ORM\HasLifecycleCallbacks]`). No extra dependency.
- Values are stored as `DATETIME` (second precision) in the PHP default timezone, UTC (set in `docker/php/php.ini`).

## Consequences
- `PreUpdate` fires only when Doctrine detects a change, so a no-op flush keeps `updatedAt`.
- Bulk DQL/SQL updates bypass lifecycle callbacks and would not touch `updatedAt`.
- The logic is repeated per entity; extract a trait or listener when a second entity needs it.

## Alternatives considered
- DoctrineExtensions Timestampable: extra dependency for two fields.
- MySQL `ON UPDATE CURRENT_TIMESTAMP`: ties behaviour to the database and is invisible to Doctrine.
