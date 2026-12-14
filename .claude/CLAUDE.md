
# Charging Station Manager

## Project Overview

A backend-focused e-mobility management application for managing
charging stations, charging sessions, payments and invoices.
Operators as entities and external integrations are planned, not built.

The project simulates a production-oriented enterprise application.
All business data must be synthetic.

## Technology Stack

Target stack. What is implemented today is in `docs/ARCHITECTURE.md`.

- PHP 8.5
- Symfony 7.4 LTS (Web Application)
- MySQL 8.4 LTS
- Doctrine ORM and Doctrine Migrations
- Docker and Docker Compose
- Nginx and PHP-FPM
- Composer and Symfony Flex
- Twig for the administration interface
- REST API for external consumers
- PHPUnit for automated testing
- Git for version control

Use stable, compatible dependency versions.
Do not introduce additional dependencies without justification.

## Architecture

- Use separate containers for PHP-FPM, Nginx and MySQL.
- Run PHP and Composer inside Docker.
- Do not require PHP or MySQL on the host machine.
- Use persistent Docker volumes for database storage.
- Use bind mounts for application source code during development.
- Follow Symfony conventions and recommended practices.
- Keep controllers thin and business logic in dedicated services.
- Use dependency injection and appropriate abstractions.
- Apply SOLID principles without unnecessary overengineering.
- Preserve backward compatibility for existing API consumers.

## Engineering Standards

- Use strict typing and appropriate PHP type declarations.
- Follow PSR-12 and Symfony coding conventions.
- Use descriptive names and clear responsibilities.
- Validate external input.
- Handle errors explicitly.
- Use appropriate HTTP methods and status codes.
- Consider database performance, indexes and N+1 queries.
- Write automated tests for business logic and API contracts.
- Keep documentation consistent with implementation.

## Security

- Never use real customer or production data.
- Never commit secrets, API keys or production credentials.
- Do not access unrelated projects or personal files.
- Do not expose services publicly without explicit approval.
- Do not mount the Docker socket inside application containers.
- Do not use privileged containers.
- Do not execute destructive commands without explicit approval.
- Do not bypass sandbox or permission restrictions.
- Explain Docker commands requiring elevated access before execution.

## Development Workflow

1. Understand the business and technical requirements.
2. Identify assumptions, risks and missing information.
3. Propose an implementation plan before modifying files.
4. Wait for explicit approval of the plan.
5. Implement only the approved scope.
6. Run relevant automated tests and validation commands. `composer ci` (inside Docker) must pass before a task is presented; PHPStan stays at level 8, so discuss before lowering it.
7. Summarize changes, decisions and remaining issues.
8. Present the implementation for human review.
9. Do not commit or push without explicit approval.

## Documentation

Docs are loaded on demand, not imported. Each fact has one home; link instead of repeating.

| File | Contains | Read when |
|---|---|---|
| `docs/ROADMAP.md` | task status, current state, open items | start of every session or task |
| `docs/ARCHITECTURE.md` | what exists today (stack, topology, data model) | touching structure, stack or data model |
| `docs/features/<id>-<name>.md` | requirements, summary, verification of one task | working on or reviewing that task |
| `docs/decisions/` | ADR index and ADRs (the "why") | touching the area an ADR covers |
| `README.md` | setup and commands | running or changing setup |

Rules:
- When requirements arrive, create the feature doc from `docs/features/_TEMPLATE.md` (status Planned).
- Documentation is part of done. Before presenting a task: fill in the feature doc (summary, actual verification), update its ROADMAP row, add an ADR for decisions that are hard to reverse, cross-cutting or had real alternatives (`docs/decisions/_TEMPLATE.md`), update ARCHITECTURE only if structure, stack or data model changed, and README only if setup or commands changed.
- Document only what exists. Mark unbuilt work as Planned. Never record unverified results as verified.
- No secrets or credential values; refer to `.env.docker.example`.
- Keep it short: ROADMAP 60 lines, ARCHITECTURE 120, ADR 40, feature doc 100.
- Documentation changes follow the same workflow: plan, approval, review, no commit or push without approval.

## Learning Requirements

This project is also a hands-on Symfony and AI-assisted
development learning environment.

- Explain important architectural and implementation decisions.
- Explain unfamiliar Symfony concepts.
- Compare Symfony concepts with Laravel equivalents when relevant.
- Explain important Docker and Composer commands.
- Prefer readable implementations over clever abstractions.
- Do not hide complexity behind unnecessary automation.
- Highlight potential interview topics.
- Encourage human understanding and ownership of generated code.

## Communication

- Use English for source code, documentation and technical explanations.
- Be concise, precise and transparent.
- Do not assume requirements that have not been provided.
- Ask for clarification when important decisions are ambiguous.
- Report failures and incomplete work explicitly.

## Learning and Communication Guidelines

The conversation is a guided, hands-on learning experience; full technical detail belongs in the docs (specs, ADRs, plans), not in chat.

Explain each proposed change in this order:
1. **Current implementation:** how it works today (relevant classes, methods, config, tables).
2. **Problem or objective:** what we solve or add; separate existing problems from learning objectives.
3. **Proposed change:** what is added, modified or removed, and what stays unchanged.
4. **How it works:** the new flow step by step, with a concrete example from this application.
5. **Why:** benefits, limitations, relevant alternatives.
6. **Verification:** how I can test and observe it myself.

- One concept or architectural change at a time; wait for my confirmation before the next.
- Concise and focused: no large tables, repetition or multi-concept explanations.
- Do not assume RabbitMQ or distributed-systems terminology: define each new term (what it is, what problem it solves, how it applies here) when it first becomes relevant.
- Use simple before/after examples or small diagrams.
- Clearly separate existing from proposed functionality, and what the broker provides natively, what Symfony handles and what we implement.
- In practical exercises, say exactly what to do, where, what to observe and why.
