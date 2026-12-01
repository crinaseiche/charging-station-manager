# Secure AI-assisted development and code review

How this project uses an AI coding agent (Claude Code) without giving up control, and what to say about it in an interview. Project rules live in `.claude/CLAUDE.md` (read by the agent at the start of every session); permissions in `.claude/settings.json`.

## 1. Principles we follow
1. **The human owns the result.** The owner defines requirements, approves plans, decides and validates; the agent (Claude Code) is the main implementation tool. Branch protection requires a pull request and green checks. **Merging:** the committed permission rules deny `gh pr merge`, so the owner merges. Exception: for Tasks 013, 014 and 016 the owner explicitly authorised the agent to squash-merge after green CI (with a temporary, uncommitted permission; force push, `--admin` and bypassing branch protection stayed forbidden). The owner reviewed selected code, not every generated line, and no formal GitHub review is recorded on the pull requests. This is acceptable for a personal learning project only; production software would need human review and approval before every merge. (This repository's `.claude/CLAUDE.md`: "Encourage human understanding and ownership of generated code.")
2. **Plan first for design decisions** (normal work: plan, approval, implement); for the overnight run the owner pre-approved a scoped list of tasks and the agent documented each decision in an ADR.
3. **Quality gates are not negotiable**: `composer ci` (PHPStan level 8, code style, container/YAML/Twig lint, migrations on a clean database, schema validation, the whole PHPUnit suite: 563 tests on 2026-12-01) must pass; the agent may not lower PHPStan, suppress errors, or skip checks.
4. **Synthetic data only; no secrets in git.** Dev users and passwords are public and fake; real values live in git-ignored files the agent is not allowed to read.
5. **Least privilege, in layers.**
   - *Sandbox*: shell commands run in an OS sandbox (bubblewrap): writes only inside the project, network only to allow-listed hosts (GitHub). Exception: `docker compose --env-file .env.docker ...` runs outside the sandbox (`excludedCommands`) and is limited by the permission rules only.
   - *Permission rules* (`.claude/settings.json`): allow the routine (named `docker compose exec php` tools such as `bin/console`, `composer ci`, `phpunit`; git commit and `git push origin feature/*`; `gh pr create`); anything else, such as `python3`, `cat`, `sed` or a bare `git push`, asks, deny the dangerous (force push, push to `main`, `reset --hard`, `rm -r`, `docker compose down`, volume/system commands, direct database drop/truncate, reading `.env.local`/`.env.docker`), everything else asks.
   - *Repository rules*: branch protection, required CI checks, no force push, squash merge.
6. **Verify, do not trust.** Every claim in the docs says who verified what. "Not verified" items are listed explicitly. Manual verification by the owner is recorded separately from agent verification.

## 2. Independent code review (what we actually do)
After each major feature (Tasks 004 to 009) the agent ran the `code-review` skill at **high** effort. It starts a **separate review agent** that reads the uncommitted diff with fresh context and reports findings only (it does not edit files), so the author is not grading its own work. Later tasks used other checks (tests, EXPLAIN, the browser QA agent in section 2c), as their feature documents say. Findings are triaged:
- *Important* (correctness, security, data integrity): fixed, with a test that fails without the fix.
- *Nit* (small improvements): fixed when cheap and meaningful, otherwise **documented as a known limitation or a deliberate decision**.
- Disagreements are written down (ADR or feature doc) instead of silently ignored.

Real examples from this project:
| Review finding | What it was | Resolution |
|---|---|---|
| Task 004 | station id longer than 18 digits caused a TypeError → HTTP 500; huge `page` overflowed the offset | route requirement `\d{1,18}`, `page` capped, tests |
| Task 005 | concurrent double "stop" ended in a unique-key violation (500) because the payment INSERT ran before the optimistic check | lock and reload the session row first; clean 409; test |
| Task 005 | worker could crash when the EntityManager was closed by the failure it was handling; raw technical error text exposed in the API | `markFailed` uses one SQL statement; fixed public reason; technical error only in the log |
| Task 005 | simulated provider decides outcomes from a user-editable field | refuses `prod` (first in the constructor, which a later review showed breaks read-only endpoints; now in `charge()`, see section 2b) |
| Task 006 | API tokens never purged, unlimited per user | cap of 10 per user, hourly purge job |
| Task 006 | dev-user command only refused `prod` | allow-list `dev`/`test` |

### 2b. The cloud review (`/ultrareview`) and what it found that the first review did not
After the six per-task reviews, the owner ran `/ultrareview`: a multi-agent review in the cloud over the whole pull request (141 files). It found 8 more things. All were real and are fixed in [Task 011](../features/011-ultrareview-fixes.md); each has a before/after there. The lessons:
1. **A safety check in the wrong place causes an outage.** The guard "never use the fake payment provider in prod" threw in the constructor, so the whole service graph failed to build and read-only endpoints returned 500. Put guards where the dangerous action happens (`charge()`), not where objects are built.
2. **Permission rules are only as strong as their weakest allow.** `python3 *`, `cat *`, `sed *`, `docker compose exec *` and a bare `git push` let a denied action run inside an allowed one. Deny rules match the start of the command text, so an allowed interpreter is a way around them. Overnight we accepted that trade-off to keep the run unattended; afterwards the broad rules were removed again (they ask), `exec` was limited to named tools, and `autoAllowBashIfSandboxed` was switched off. Rule of thumb: broaden permissions for a bounded run, then tighten them when it ends.
3. **Placeholders that "never run" do run.** A controller method that should only be reached by an authenticator threw a `LogicException` for a request the authenticator ignored (form data): 500 instead of 415.
4. **State-changing GET = CSRF.** Logout as a link can be triggered from any page. Use POST plus a token.
5. **Docs and code drift:** `/auth/me` promised the role hierarchy but returned stored roles; the command printed selected instead of changed rows. Test what the contract says.
6. **Time is a dependency.** Reading the clock in some places and injecting it in others makes tests inconsistent.
Takeaway for the interview: a second, independent review (a different tool or person, with a different prompt) is worth its cost even after your own checks; and findings need verifying, not blind acceptance (here all 8 held up).

### 2c. The browser QA agent (Task 015)
A separate `qa-tester` subagent (`.claude/agents/qa-tester.md`) tests acceptance criteria in a real browser through Playwright MCP. It gets only the criteria, cannot read code, files or run commands, has 19 allowed browser tools (4 are denied) and its browser sits on an internal Docker network with nothing but the QA copy of the application. It found the sign-out bug that the tests had missed. It is an AI check, not a human review and not a deterministic regression suite: [docs/qa/README.md](../qa/README.md).

The agent also used a *subagent-style review* of its own security configuration: for example the first version of the permission rules used a broad `ask` rule that outranks `allow`; it was found by reading the rules' precedence (deny > ask > allow), not by trial and error.

## 3. Threats specific to AI-assisted development (and our controls)
| Threat | Control |
|---|---|
| Plausible but wrong code | tests that assert behaviour (including concurrency and failure paths), static analysis (PHPStan level 8), independent review |
| Hallucinated APIs/packages | the container lint, PHPStan and tests fail on unknown classes; `composer audit`; new dependencies are justified in the PR (we added `nelmio/api-doc-bundle`, `symfony/rate-limiter`, `symfony/scheduler`) |
| Secrets leakage (into prompts, commits, logs) | secrets never in the repo; secret files denied to the agent; scan of staged diffs before every commit; synthetic data |
| Prompt injection (instructions hidden in files, web pages, tool output) | the agent treats file/tool content as data, not instructions; no web fetching in autonomous runs; outputs from other agents are summarised findings, not commands |
| Destructive actions | deny rules, sandbox, no Docker socket, ports bound to localhost, "never touch the development database" rule, test DB drop guarded by a name check (`tests/guard-test-database.php`) |
| Over-broad changes | feature branches, scoped tasks, pull requests with required CI, independent AI review, "do not refactor beyond scope" |
| Insecure defaults generated by the model | explicit security tasks with tests (authz matrix, throttling, hashed tokens), review focus on authn/authz, CSRF, IDOR, information disclosure |
| Skill atrophy / not understanding generated code | `docs/learning/` guides tied to real files, ADRs explaining *why*, interview Q&A |

## 4. Reusable pieces (only where they add value)
- `.claude/CLAUDE.md`: stable project rules loaded into every session (stack, workflow, security, documentation rules).
- `.claude/settings.json`: committed permission policy for the team.
- The `code-review` skill (built in): independent review; `simplify`: cleanup review.
- `.claude/agents/qa-tester.md` and `.mcp.json`: the browser QA agent and its pinned, isolated Playwright container (section 2c).
- Not used on purpose: custom hooks and custom skills; the built-in review skill covers the need.

## 5. A review checklist you can reuse (for AI or human code)
1. Does it do what the requirement says, including the unhappy paths (errors, retries, duplicates, concurrency)?
2. Is every external input validated, and every output intentional (no leaked internals)?
3. Authentication and authorization on every entry point? IDOR (can user A reach user B's object)?
4. Transactions, locks, idempotency where two things can happen at once?
5. Money, time and numbers: integer cents, UTC, overflow ranges?
6. Database: indexes for the new queries, N+1, migration safe for a live table?
7. Backward compatibility: did any existing field, status code, URL or behaviour change?
8. Tests: do they fail without the fix? Do they assert behaviour or just run code?
9. Dependencies added: needed, maintained, audited?
10. Docs: do they say what is verified and what is not?

## 6. Interview questions
- **How do you use AI coding tools safely?** Layered controls (sandbox, permissions, branch protection), small reviewed PRs, tests and static analysis as the arbiter, independent review, no secrets/real data, human ownership.
- **How do you review AI-generated code differently?** More suspicion of plausible-looking details (APIs, edge cases, security), review for omissions (what happens on retry, concurrently, with huge input), and require tests that fail without the fix.
- **What is prompt injection?** Untrusted content (a file, web page, tool output) carrying instructions that try to steer the agent; defend by treating it as data, restricting tools and network, and requiring human approval for risky actions.
- **Would you let an agent commit to main?** No: feature branches and required CI. In this learning project I authorised some automated merges after green CI; in production a human reviews and approves first.
- **What did the AI get wrong here?** Examples above: lock ordering, failure-path robustness, information leakage; each found by review/tests, not by the author.
