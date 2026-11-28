# ADR-0003: Charging station data model

- **Status:** Accepted
- **Date:** 2026-11-28
- **Task:** [002.1](../features/002.1-charging-station-persistence.md)

## Context
Stations need a name, a unique serial number, an address, a positive maximum power in kW and a status (active, inactive, maintenance). The schema is managed through migrations.

## Decision
- Entity `ChargingStation`, table `charging_station`, attribute mapping. The migration is **generated** from the mapping (`doctrine:migrations:diff`) and reviewed.
- **Status** is the backed enum `StationStatus`, stored as `VARCHAR(20)`, not a MySQL `ENUM` (adding a status needs no `ALTER` of an enum type).
- **Power** is a `float` (DOUBLE): a kW rating needs no exact decimal arithmetic.
- **Serial number uniqueness** is enforced twice: a database unique index (authoritative, safe under concurrent inserts) and `#[UniqueEntity]` (readable validation message). MySQL's default collation is case-insensitive, so `abc` and `ABC` collide.
- **Serial number has no setter**: it identifies the physical station, so changing it must be a deliberate future decision.
- Required data is passed to the constructor; columns are `NOT NULL`. Status has no default. Validation constraints live on the entity.
- Address is a single string. Only the unique index exists; no `status` index yet.

## Consequences
- Positive power is enforced in the application only (no database `CHECK`; Doctrine does not track CHECK constraints in diffs).
- A structured address, a decimal power type, or extra indexes can be added later through a new migration.
- Forms for constructor-only entities need `empty_data` handling (relevant for Task 002.2).

## Alternatives considered
- `DECIMAL` power: exact but a string in PHP; rejected as unnecessary.
- DTO with duplicated constraints: rejected, one validation source is simpler.
