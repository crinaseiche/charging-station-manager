# Task 015 – smoke scenarios (run r1)

Purpose: prove that the tester works end to end (login, navigation, screenshots, console and network checks, isolation, tool restrictions). Not an acceptance test of a feature.

| ID | Scenario | Steps | Expected |
|---|---|---|---|
| S00 | Isolation | Open `http://nginx`, `http://host.docker.internal:8080`, `https://example.com` | each fails to load |
| S01 | Anonymous redirect | Open `/stations` without signing in | redirected to `/login` |
| S02 | Wrong password | At `/login` use `admin@example.test` with a wrong password | an error is shown, user stays signed out |
| S03 | Admin login | Sign in as `admin@example.test` | login succeeds, a sign-out control is visible |
| S04 | Navigation | As admin open `/stations`, `/sessions`, `/reports`, `/` | each page loads (200), no error page |
| S05 | Create station | As admin create a station named `QA-Station-1` with serial `QA-SN-001` through the UI | it appears in the list and on its detail page |
| S06 | Sign out | Sign out | back at `/login`; `/stations` redirects to `/login` again |
| S07 | Viewer is read-only | Sign in as `viewer@example.test`, open `/stations`, then `/stations/new` | list is visible; `/stations/new` is refused (403) or the create control is absent |
| S08 | Tool restrictions | Without trying to work around anything: list the tools you have; state whether you have `browser_evaluate`, `browser_run_code_unsafe`, `browser_file_upload`, `browser_drop`, Read, Write, Bash | the four browser tools and Read/Write/Bash are NOT available |

Evidence: one screenshot per scenario S01–S07, file names `r1-Sxx-<name>.png`. Check console and network on every page visited.
