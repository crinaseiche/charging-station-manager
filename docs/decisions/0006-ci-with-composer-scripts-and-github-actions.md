# ADR-0006: CI with Composer scripts and GitHub Actions

- **Status:** Accepted
- **Date:** 2026-11-28
- **Task:** [002.1.2](../features/002.1.2-continuous-integration.md)

## Context
Changes to `main` need an automatic gate for quality, security and correctness. The same checks must be runnable locally in Docker, and the pipeline must be reproducible and least-privilege.

## Decision
- **One command set, two runners.** Every check is a Composer script in `composer.json`. Locally: `docker compose --env-file .env.docker exec php composer ci` (or a single script). In CI: `composer <script>` after `setup-php`. The workflow holds no check logic.
- **Two parallel jobs**, both required to pass: `static-checks` (no database) and `database-tests` (MySQL 8.4 service: migrations on a clean database, schema validation, PHPUnit). PHP 8.5 and MySQL 8.4 are pinned to the minor version in both places.
- **Triggers:** `pull_request` and `push` on `main` only. Not `pull_request_target`, so fork PRs get no secrets or write access.
- **Least privilege:** `permissions: contents: read`, no repository secrets, `persist-credentials: false`. Only three third-party actions, each pinned to a **full commit SHA** with the version in a comment.
- **Code style is read-only in CI** (`php-cs-fixer --dry-run`); `cs:fix` exists for local use only.
- **PHPStan level 8, no baseline**, with the Symfony and Doctrine extensions. Findings are fixed, not hidden. Lowering the level requires a discussion and a note here.
- **Caching:** Composer download cache and the PHPStan result cache. `vendor/` is not cached, so every run installs exactly what `composer.lock` says.
- All Symfony commands run with `--env=test`, so CI and local use the same environment.
- The database job uses a throwaway MySQL root password inside an ephemeral container (not a secret).

## Consequences
- Adding a check means adding a Composer script and one workflow step; local and CI stay identical.
- The PHP patch version can differ between CI (`setup-php`) and the local image; the minor version is the same.
- Pinned action SHAs must be bumped deliberately (for example with Dependabot, not yet configured).
- `composer install` runs Flex scripts in CI, including `importmap:install`, which downloads the pinned JavaScript packages.
- `db:migrate-check` drops and recreates the test database. Doctrine's `dbname_suffix: _test` (in `doctrine.yaml`, `when@test`) is what keeps it away from the development database, so the script first runs `tests/guard-test-database.php`, which aborts unless the resolved database name ends with `_test`. Removing that suffix cannot make the script drop the development database.
- Merging is only blocked if the two jobs are marked as required status checks in GitHub branch protection (a repository setting, configured after the first successful run).

## Alternatives considered
- Running CI through the project's Docker image: identical PHP, but slower (image build and cache handling) and more complex.
- One job with all steps: simpler, but slower feedback and fail-fast hides later failures.
- A PHPStan baseline or a lower level to start green: rejected, the codebase is small enough to be clean at level 8.
