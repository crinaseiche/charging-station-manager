# ADR-0005: Ignore the Messenger table in schema diffs

- **Status:** Superseded by [ADR-0010](0010-asynchronous-payments-with-messenger.md)
- **Date:** 2026-11-28
- **Task:** [002.1](../features/002.1-charging-station-persistence.md)

## Context
The `webapp` pack configures the Messenger Doctrine transport (`auto_setup=0`), so `doctrine:migrations:diff` also wanted to create a `messenger_messages` table. Messenger is not used and is out of scope.

## Decision
`doctrine.dbal.schema_filter` in `config/packages/doctrine.yaml` excludes `messenger_messages`. The first migration contains only `charging_station`, and `doctrine:schema:validate` stays clean.

## Consequences
- **Remove the filter** when Messenger is introduced, then generate a migration for its table.
- Anyone adding a table literally named `messenger_messages` would be ignored by diffs (unlikely).

## Alternatives considered
- Keep the table in the first migration: rejected, unrelated to the task.
- Remove Messenger from the project: rejected, it is part of the `webapp` pack and planned for later.
