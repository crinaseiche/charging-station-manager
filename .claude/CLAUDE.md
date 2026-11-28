
# Charging Station Manager

## Project Overview

A backend-focused e-mobility management application for managing
charging stations, operators, charging sessions and external integrations.

The project simulates a production-oriented enterprise application.
All business data must be synthetic.

## Technology Stack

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
6. Run relevant automated tests and validation commands.
7. Summarize changes, decisions and remaining issues.
8. Present the implementation for human review.
9. Do not commit or push without explicit approval.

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
