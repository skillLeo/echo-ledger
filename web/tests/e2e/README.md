# Website end-to-end tests

Browser journeys through the console (`/app`) and the admin panel (`/admin`) with Playwright, on local data only.

## What runs

Every journey runs in eight projects: 1440 and 390 wide, light and dark, English and Urdu (right to left).

| File | Journey |
|---|---|
| `01-sign-up` | sign-up with the anti-bot check, the emailed code, name and Terms; a wrong code |
| `02-sign-in` | password, emailed code, authenticator code (admin), passkey (virtual authenticator, and tapping Passkey while the page's own passkey request is still on its way), sign out |
| `03-upload` | upload a sound file and open it; a refused file type |
| `04-library` | list, search, filters and type tabs, bulk delete and restore from Trash |
| `05-recording` | transcript and player, tabs, Ask, export with speaker names |
| `06-projects` | projects list, a project page, a new project, moving a recording |
| `07-plans` | Free → Pro request with a receipt, staff approval; Pro → Free offer |
| `08-profile` | name, language switch; photo: preview, save, change, remove, too big and wrong type refused |
| `09-security` | security page, two-step sign-in set-up, sign out everywhere |
| `10-notifications` | Activity: open a notice, unread count |
| `11-mcp` | connect an AI app over OAuth (PKCE), call the MCP server, disconnect |
| `12-admin` | customers, plans, diagnostics; a customer cannot open the admin panel |
| `13-appearance` | each Appearance option visibly changes what it says, in the light and dark themes; Reset |
| `14-sweep` | every console and admin page, with each button and menu pressed (see below) |
| `15-required-fields` | what a form needs: the sign-in steps and a new project, reached from the Projects panel or a phone's +; an empty form is not sent |
| `known-bugs` | one test per bug, named by its id: `test.fail()` while it is open, a plain test that keeps it fixed after (bugs in Appearance are in `13-appearance`, on its own account; a sign-in bug in `02-sign-in`) |

Each screen is also checked for: right-to-left in Urdu, no sideways scrolling, no serious or critical axe-core
problem, and its picture (`toHaveScreenshot`, in `journeys/__pictures__/`).

Every page any test opens is watched (`Guard` in `support/fixtures.ts`): a console error, an uncaught script error, a
Content Security Policy violation, a failed request to the site or an answer of 400 or more fails the test. A test
that checks a refusal on purpose says so with `problems.allow(/pattern/)`.

## The sweep

`14-sweep` reads the app's page routes at run time (`php artisan route:list`), so a new page is swept without changing
the test. For each page it checks the guard, direction, sideways scrolling, things that stick out of the screen and
axe-core; then it presses each button and menu once: a dialog or menu must fit the screen and close again (Escape,
close or cancel), and a button where nothing happens at all (no dialog, menu, request, page change or download) is
reported as dead. Pages behind a record are found by following links from their list page; a route with no record on
the account is skipped. Madad's pages are shut at launch: each is opened all the same and must give exactly its answer
on the list `SHUT_WITH_MADAD` (404 to a customer, 403 to an admin). With `E2E_MADAD=1` they are swept like every other.

It never presses what would change something for good or reach an outside service (delete, sign out, record, send,
plan changes, AI features): the journeys cover those. In the admin panel, whose settings all tests share, it presses
only what stays in the browser (menus, filters, tabs). Its findings are in `test-results/sweep/<project>/`, one JSON
file per page with a picture of each problem. `E2E_SWEEP_CLICKS=0` only opens the pages; the default presses up to 25
buttons a page.

## Run

```sh
cd web/tests/e2e
npm ci --ignore-scripts
npx playwright install chromium
npx playwright test                         # all projects
npx playwright test --project=desktop-light-en journeys/04-library.spec.ts
npm run pictures                            # only the journeys with pictures, all projects (on a Mac)
npx playwright test --update-snapshots      # after an intended design change
E2E_SPEED=1 E2E_WORKERS=1 npx playwright test   # also fail pages slower than 2 s
E2E_SCREEN_HELP=1 npx playwright test       # also turn on Call Assistant's screen help (off at launch)
E2E_ROW_MENU=1 npx playwright test journeys/known-bugs.spec.ts   # with the Library's row menu on (off at launch)
E2E_MADAD=1 npx playwright test journeys/14-sweep.spec.ts -g "people|calls|call-|page-numbers"   # Madad's pages, open
```

The suite needs `composer install` and `npm run build` in `web/`. It starts `php artisan serve` on port 8765 (or
reuses a server there; `E2E_PORT` picks another port) with the settings in `playwright.config.ts`: `APP_ENV=local`, the SQLite file
`database/e2e.sqlite`, mail to `storage/logs/laravel.log`, the test keys from `phpunit.xml`. A server you start yourself
needs the same settings, `DB_URL` and `TRUSTED_PROXIES` included: without `DB_URL`, parallel tests sometimes get
"database is locked" pages; without `TRUSTED_PROXIES`, every test that signs in counts against one address's limits.

`support/global-setup.ts` rebuilds that database on every run (`E2E_KEEP_DATA=1` keeps it), seeds each project's own
customers (`support/seed.php`, which refuses any other database), turns on the switches customers have at launch, and
signs the shared accounts of the projects that run in once. Each project has:

- **pro**: Pro, with the demo library; most journeys.
- **free**: Free; sign-in and profile.
- **guard**: Free; only the security journey, which turns on two-step sign-in and signs out everywhere.
- **buyer**: Free; only the plans journey, which ends it on Pro.
- **styler**: Pro, with the demo library; only the appearance journey, which changes its settings.
- **sweep**: Pro, with the demo library; the photo tests and the sweep, which press buttons on its pages.
- **uploader**: Pro, without the demo library; only the upload journey, whose uploads would change the Library's counts
  and pictures.
- **librarian**: Pro, with the demo library; only the Library journey, which deletes two recordings and restores them
  (in pro's library they would vanish under the recording journey running beside it).
- **ownAdmin**: a super admin with two-step sign-in; only the sign-in journey, which types a wrong authenticator code.
  Five of those in 15 minutes lock an account, so the admin all projects share is never used for it.

Sign-up uses Cloudflare's published Turnstile test keys. No production data, real accounts or real keys are used.

The sign-in and sign-up pages allow a few tries a minute from one address, and every test reaches the local server
from 127.0.0.1. So the suite's server believes `X-Forwarded-For` from this machine (`TRUSTED_PROXIES`, local only), and
each test that signs in itself sends an address of its own, made from its name so that it is the same on every run
(`support/fixtures.ts`). A sign-in that still meets the limit (a second browser a test opens comes from 127.0.0.1)
waits for the next minute (`support/sign-in.ts`). Emailed codes are limited per address too: before each one the suite
clears the address of its earlier codes on the local database (`seed.php forget-code-ips`). Each email may also ask
for only five codes an hour, so the sign-in journey on a kept database (`E2E_KEEP_DATA=1`) works about five times an
hour; a fresh run starts over. After `E2E_KEEP_DATA=1` runs, run `php tests/e2e/support/seed.php <projects>` from
`web/` to put the guard and buyer accounts back to where they start.

The admin account is one for all projects and has authenticator sign-in. The server takes each code once and never an
older one, so projects type the admin's codes one at a time (`oneAtATime` in `support/sign-in.ts`, a lock folder under
`.state/`). That covers signing in and the code staff now give before changing a customer's plan (the plans journey's
approval).

## On GitHub

`.github/workflows/web-e2e.yml` ("Browser tests") runs the whole suite on Linux, each of the eight projects on a machine
of its own. It starts only when asked:

```sh
git push origin <commit>:refs/heads/ci/e2e-<name>    # any commit that has the workflow; delete the branch afterwards
gh workflow run web-e2e.yml -R skillLeo/echo-ledger --ref <branch>
```

Everything counts there except the pictures (`--ignore-snapshots`): the saved ones were made on a Mac, and Linux draws
letters a little differently. **A green run says nothing about the pictures.** This checks them, on a Mac:

```sh
npm run pictures
```

The run's summary names for each project what passed, failed, was skipped (and why) and did not run. It is red when a
journey file did not run in a project or ran twice, when a test never got its turn, and when a project gave no report. The
last lines of the Summary job's log name each red test: `FAILED <project> <file> > <test>`. What the red tests left (trace,
picture, the page's errors, the server's log) is kept for 5 days: `gh run download <run id> -n browser-tests-failed-<project>`,
then `npx playwright show-trace <folder>/trace.zip`.

The sweep's pages run side by side there (`E2E_SWEEP_PARALLEL=1`), because each machine runs one project only.

## Open bugs

A test for a bug that is still open is marked `test.fail()` with the bug id. When the fix merges, that test reports
"unexpectedly passed": remove its `test.fail()` line then. Never delete a test to make the run green.
