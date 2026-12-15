# QA with an independent browser agent

How a task is checked in a real browser by the `qa-tester` subagent ([Task 015](../features/015-qa-infrastructure.md)). It complements `composer ci`; it does not replace it, and it is not a regression suite (no deterministic E2E tests yet).

## Roles and rules
| Role | May | May not |
|---|---|---|
| Developer agent | change code, fix defects, run `composer ci`, write the scenarios, save the report | mark a failure as fixed without a new QA run |
| `qa-tester` subagent | drive the QA copy of the app through the browser tools listed in its definition | read files, run commands, change code, commit, run arbitrary JavaScript, upload files, leave the QA network |
| Human | read the report and evidence, decide, approve commit / push / merge | |

The tester gets the acceptance criteria and scenarios **in its prompt** (it cannot read files). It never sees the code, so it tests like a user.

## Process
1. Developer agent finishes the task, `composer ci` is green.
2. Start and reset the QA environment (README, "QA environment").
3. Write `docs/qa/<task>-scenarios.md` (criteria verbatim, scenario ids, steps, expected results) and start the tester with a run id (`r1`, `r2`, ...).
4. The tester returns the report (format in `.claude/agents/qa-tester.md`). Save it as `docs/qa/<task>-report-<run>.md`; screenshots stay in the git-ignored `qa-evidence/` (unnamed, `page-<timestamp>.png`; the tester maps them to scenarios because `filename` fails here). A summary of the Task 015 runs: [015-report-r1-r3.md](015-report-r1-r3.md).
5. Any FAIL: the developer agent fixes it, `composer ci` runs, the QA environment is reset, **a new tester run** retests the failed scenarios plus a regression pass. The human decides when it is done.

## Statuses and severity
PASS, FAIL, **BLOCKED** (could not run, with the blocker), **NOT TESTED** (not attempted, with the reason). A scenario that was not executed is never PASS. Severity S1 (data loss, security, crash) to S4 (note); definitions are in the agent file.
Each report states duration and approximate token usage (taken from the run result, not estimated by the tester) so the cost of a run stays visible.

## Isolation, in short
The tester's browser runs in a container on the internal network `csm-qa-net` with only the QA application: no internet, no host, no development services. Scenario 0 of every run proves it again from the browser. Details: [Task 015](../features/015-qa-infrastructure.md).

## Single-file mounts
`php-qa` and the QA workers mount some files one by one (`importmap.php`, `composer.json`, `.env`, `.env.dev`). A command that replaces such a file (for example `importmap:require`, which writes a new file) leaves the running container on the old copy. After that, recreate them: `docker compose --env-file .env.docker --profile qa up -d --force-recreate php-qa worker-qa relay-qa events-qa telemetry-qa`, then restart `nginx-qa`. Found in Task 022 (Chart.js missing from the QA import map).
