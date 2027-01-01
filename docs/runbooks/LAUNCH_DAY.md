# Launch day

The go-live in four steps, always in this order: **relay → web → apps → flags**. Each step is healthy before the next
one starts, and each has a way back. The detailed commands live in the guides this page links to; this page says when
to run them, what to check after each, and when to stop.

- **Owner** marks a step only the owner does or decides (keys, payments, releases to users, deleting real data, telling
  users). Everything else is done by the person deploying, called "the deployer" below.
- Placeholders: `<server>` (the console and website), `<relay host>`, `<alerts-address>`, `<support-address>`.
- **The check** after every step is the read-only post-deploy check (GET requests only, no sign-in, at most 30):

  ```
  node deploy/smoke/post-deploy.mjs --web https://<server> --relay https://<relay host>
  ```

  One line per check, `ALL CHECKS PASSED` and exit 0, or `MISS` lines and exit 1. It covers both `/healthz`, the public
  pages and sign-in, HTTP to HTTPS, the security headers, a 404 page without debug details, both TLS certificates
  (14 days or more left) and the desktop update manifest (all three platforms signed, the version the downloads page
  shows).

## The day before

| Who | What | Done when |
|---|---|---|
| **Owner** | Go or no-go, and the hour: the quietest hour of the day (a relay restart ends every live call's connection). | A time is on the board |
| **Owner** | Keys in the password manager (docs/runbooks/BACKUP_RESTORE.md, "What is backed up"); the speech and AI providers' spend limits and plans. The live-sessions setting stays at the plan's number. | Checked in each provider's console |
| **Owner** | Hosting backups on (hPanel → Backups); uptime monitors and the status page as in docs/runbooks/MONITORING.md; the relay host's DNS record. | The monitors are green |
| Deployer | The release commit carries the release's version (`node tools/release-version.mjs <version> <phone code>`: above the newest `v*` tag and above phone code 43, or installed apps never update; `--check` shows it), is tagged, its CI is green, and the relay's tests, evals and load test pass on it (services/assist-relay/DEPLOY.md §12, "Before the restart"). | Tag on the board |
| Deployer | A restore test in the last 7 days (docs/runbooks/BACKUP_RESTORE.md) and `php artisan echoledger:backup --check` OK on the server. | Restore log line dated |
| Deployer | The app builds for Mac (Apple silicon and Intel), Windows and Android, signed, with their updater signatures; each passed its smoke test (desktop/RELEASE.md, mobile/RELEASE.md). | Files and `.sig` files ready |
| Deployer | The check against production as it is now, to know the starting point. Before the apps are published the manifest line may say "no signed desktop update is published yet". | Output saved |

No merges into the release branch after the tag. Cloudflare is not part of launch day: its name-server change waits
for its own day (docs/runbooks/CLOUDFLARE.md).

## Step 1: the relay

First: `git diff --stat <live relay commit> <tag> -- services/assist-relay`. If it prints nothing, the relay already runs
this release: skip the build and the restart, which would end every live call for nothing, and do only the checks.

| | |
|---|---|
| **Pre-checks** | The tag's relay tests pass. The current release is noted for the way back: `readlink /opt/assist-relay/current`, its pack, and a dated copy of `/etc/assist-relay/relay.env` (DEPLOY.md §12, "Before the restart"). |
| **Run** | services/assist-relay/DEPLOY.md §4 (build and install into `releases/<commit>`), switch `current`, restart in the chosen hour. |
| **Check** | DEPLOY.md §12 "Health checks after the restart", items 1 to 4 (`listening` with the expected pack, `providers_fetched`, no `startup_failed`, a practice session shows `attached`). Then the post-deploy check: both `/healthz` lines and the relay certificate say `ok`. |
| **Stop and roll back if** | Any of those fails: DEPLOY.md §12 "Rolling the relay back" (switch `current` to the noted commit, restart, the same checks with the old pack). Never go back past 1.9.0-s while the web server is live. Step by step: docs/runbooks/ROLLBACK.md. |

## Step 2: the web server

| | |
|---|---|
| **Pre-checks** | Step 1 healthy. A database backup that `gzip -t` passes, **before** `artisan down`. No queued jobs (`select queue, count(*) from jobs group by queue` is empty) and no live call (Admin › Usage › Call Assistant stats, the sessions right now). The `.env` lines the release needs are there. |
| **Run** | web/DEPLOY.md "Updating" on the shared hosting, in two parts. **While the site is up:** upload the release beside the live code, and unpack the new `public/build`, and `vendor/` if composer.lock changed (below), next to the live ones. A full disk or file quota then stops here, with nothing changed. **Then:** `artisan down`, wait for the queue workers to end, swap (`.env`, `public/.htaccess` and `storage/` stay), count the pending migrations and write the number down (below), `migrate --force`, `optimize:clear`, `optimize`, `artisan up`; once, with the update that has the migration `2027_04_02_000001`, `php artisan echoledger:forget-erased` (web/DEPLOY.md, "Erased accounts"); wait 2 minutes; `php artisan echoledger:preflight` until it ends with "Ready"; then, in the app folder, `bash <release folder>/check-php.sh --php <CLI PHP> --url https://<server>` (the script is in the repository's `deploy/`, not in `web/`: copy it to the server with the release). |
| **Owner** | Any new key the release needs goes into Admin › API Credentials (never in a chat or a file). |
| **Check** | Preflight "Ready". One token mint: a test account starts one session, the answer is `201` with `relay.url` and `relay.token`, and the relay's journal shows `attached`. Then the post-deploy check: every line `ok` except, before step 3, possibly the manifest line. |
| **Stop and roll back if** | A migration fails: the site stays down; fix it, or put the previous code back and restore the backup, then `up`. Preflight is not Ready after two runs, or the token mint fails: `down`, undo the counted migrations while the new code is still there (below), the previous code, `optimize:clear && optimize`, `up`. Restoring the database after `up` loses what people saved since: **Owner** decides. Some older migrations cannot be undone with `migrate:rollback` on this database: restore the backup instead of rolling back far. Step by step, from the deploy's backup folder: docs/runbooks/ROLLBACK.md. |

### `vendor/`: only when composer.lock changed

`git diff --stat <live web commit> <tag> -- web/composer.lock` prints a line when it did. On 25 Dec 2026 it does: one
package went up, kirschbaum-development/eloquent-power-joins from 4.3.6 to 4.4.1. For one package, bring its own folder and
`vendor/composer/`, not all 27,000 files: the hosting counts files. Keep the old ones for the way back.

### The migrations: count them on the day

Never use a number from an earlier release. The 9 migrations rehearsed on 23 Dec 2026 went live that day and more have
followed, so undoing 9 now would take out tables and columns people use.

- **The day before,** if the release adds any: rehearse them on a copy of production with
  deploy/rehearse-migrations.sh (up, down and up again; its first lines say how).
- **Count them** after the upload and before `migrate --force`. The first line lists them, the second prints the number
  to write down:

  ```
  php artisan migrate:status --pending
  php artisan migrate:status | grep -c Pending
  ```

  It must be the number that was rehearsed, or 0 if the release adds none. If it is not, stop and find out why before
  migrating.
- **After `migrate --force`** the second line prints 0.
- **Rolling back:** while the new code is still there, undo exactly the number you wrote down:

  ```
  php artisan migrate:rollback --step=<the number> --force
  ```

  If a migration failed, undo only the ones that ran: the number, less what still says Pending. If the answer is 0,
  skip this command: `--step=0` does not mean none, it undoes the last release's migrations.

## Step 3: the apps (**Owner**: a release to users)

| | |
|---|---|
| **Pre-checks** | Step 2 healthy and its token mint worked. The apps in the release send Soniox's key with the connection, not in the first message (docs/API.md, 2.0.0-ck), and the release is out well before **14 January 2027, 10:00 UTC (15:00 PKT)**: from then on older apps have no Live Translate (they are told to update) and no second captions engine. The Mac builds pass `sh desktop/scripts/check-mac-signature.sh <EchoLedger.app> --pinned`; each build was installed once on a test device and started a session against `<server>`. |
| **Run** | The desktop builds in the order of desktop/RELEASE.md "Release day: the update feed, step by step" (sign, check each signature names the version, publish, check the feed). For each desktop build: `php artisan echoledger:publish-release <installer> --platform=<windows, macos-arm or macos-intel> --app-version=<version> --signature=<file>.sig` (a Mac also takes `--updater-file`; desktop/RELEASE.md). The Android build as in mobile/RELEASE.md (`--platform=android --code=<version code>`). The GitHub release gets all three files; older releases are removed. |
| **Check** | The post-deploy check, now with every line `ok`: the manifest lists the three platforms, signed, at the version the downloads page shows. On a test device with the previous version: the update is offered, installs, and a session starts. **On Android** the first release-signed build cannot install over 2.2.0 or older: let the old app's recordings finish uploading (uninstalling it deletes the ones that have not), uninstall it, install the new one from the downloads page (the page says so) and sign in. From the next version on, the update installs by itself. |
| **Stop and roll back if** | The updater never installs an older version, so the way back is forward: a fixed build with a higher version. To stop a bad build spreading until then, its rows come out of the releases table (**Owner** decides: it changes what people download). Feature trouble that a flag covers: step 4's way back. |

## Step 4: the flags (Admin › Interface flags), last

Only after preflight said "Ready" and the token mint worked. For each flag to turn on: one test account's list first,
check the feature in an app there, then set it to Everyone. A flag is the quickest way back for its feature: turning
it off reaches the apps the next time they read their settings.

| Flag | What it turns on | At launch |
|---|---|---|
| `ca_card_v2` | The card v2 on the desktop and the phone | **Everyone** |
| `ca_prep_v2` | The desktop Assistant page's three choices and Get ready's new result | **Everyone** |
| `ca_names` | The name "Call Assistant" in the apps, the console and the website | **Everyone** |
| `ca_tiers` | The Call Assistant rows in the plan comparisons (Pricing once on for everyone) | **Everyone** |
| `ca_screen_help` | Screen help, and its looks on the meter | **Everyone**, after the privacy page and the apps with the new sentences (below) |
| `ca_phone_view` | Show on my phone (needs the relay's `/healthz` to list `companion`) | Off: the phone app's side comes after launch |
| `ca_project_folder` | Screen help reading the call's project folder | Off for the first week, then **Everyone**, with the plans set to Business only first (below) |
| `ca_mic_prompt_v2` | The "Record?" prompt's second look | **Everyone**, after a check in a call on a Mac (below) |
| `ca_privacy_v2` | Every window private in calls, each with its own Show in screen shares switch | **Everyone**, after a check in a call on a Mac and one on Windows (below) |
| `v21_aftercall_notify` | The phone's after-call notification with Transcribe and Delete | **Everyone** |
| `v21_aftercall_card` | The desktop's small after-call card | **Everyone** |
| `v21_panel_flyout` | The panel opens over the page under 1200 px (desktop and web) | **Everyone** |
| `v21_zoom` | Zoom in Settings › Appearance (desktop and web) | **Everyone** |
| `v21_preview_pane` | The Library's preview pane (desktop and web) | **Everyone** |
| `v21_urdu` | The desktop app in the account's language (Urdu) | **Everyone** |
| `call_rules` | After each call, and the rules per contact and app, kept for the whole account | **Everyone** |
| `projects_v2` | The redesigned Projects in the apps and the console | **Everyone**, after the check below |
| `labels_v2` | Labels with their own look and Settings › Labels | **Everyone**, once the phone's Settings search finds Labels |
| `sidebar_custom` | Hide, show and reorder the sidebar's items, and choose the phone's bottom-bar tabs | **Everyone**, after the check below |
| `row_menu_v2` | Desktop rows with one menu, and selection mode | **Everyone**, after the check below |
| `ui_compact_floating` | The desktop's windows in calls small by default, in sizes S, M and L | **Everyone**, after the Windows check of `ca_privacy_v2` (below) |
| `export_proof` | Export my data asks for the password or a code first | **Everyone**, once the app release that sends the proof is out |
| `request_messages` | Request links: a message, voice notes, screenshots and files, sent together | Off until its last check is done |
| `card_payments` | Pay by card on an upgrade request | Off until the card provider's account is set up |
| `v21_win_titlebar` | The desktop's own title row on Windows | Off until the Windows title row pictures pass and the Microsoft Store certifies the app |

The v2.1 flags and `call_rules` have been on for the owner's account since 25 Nov, so they need only the Everyone step.
`live_assist` and `aud_win10_follow` (on as it starts) stay as production has them. The Call Assistant rows are the
same as in services/assist-relay/DEPLOY.md §12; if those ever differ, stop and ask before turning anything on.

One change of the texts has its own switch, in Admin › Settings › Vocabulary, not here: **Write “riyals” where an engine
wrote “reals”**. It is off after a deploy. First **Our test account only** (`php artisan echoledger:test-account <email> --apply`
flags it): record a short English call there that says "seven thousand five hundred riyals" and read the text. **Everyone** only
when the owner says so. Expected and no fault: "4,000 Saudi reals" stays as it is, because a word stands in between. The way
back is **Off**.

**Before these go to Everyone:**

- `ca_screen_help`: `https://<server>/privacy`, section "Screen help", says what is sent on Android ("of your whole
  screen"), how long it is kept, and that a phone asks before the first picture of each call. Without these three
  sentences the switch stays off. The order is: the page, then the apps, then this switch. The page may be first, because
  the apps show nothing of screen help while the switch is off. The apps must be before the switch, because 2.3.1 and
  older say "Nothing is kept", which is not true: so in Admin › App versions the lowest version is the first one that
  says "Not saved" (computer and phone), or no device in use is older. And `sqlite3 --version` answers on the relay
  server (services/assist-relay/DEPLOY.md §1). Then one test account's list first, as for every flag.
- `ca_mic_prompt_v2` and `ca_privacy_v2`: one check in a real call on a Mac, with the release's app and both flags on
  for one test account. Turn on Settings › Calls & meetings › **Ask about unknown apps**, put the main window at the
  top right of the main screen, and join a call with someone on a website EchoLedger does not record by itself (a
  Jitsi Meet room in Chrome, for example).
  1. The "Record?" prompt shows at the top right. Keep the pointer off it and answer nothing: after 12 seconds it goes
     by itself and leaves nothing on the screen. If macOS asks about Chrome meanwhile, answer that: the 12 seconds
     wait for it.
  2. Still in the call, click the **Private** or **Visible** switch in the main window's title row, where the prompt
     was. One click changes it, the next one changes it back.

  If either fails, both flags stay off until a fixed build passes.
- `ca_privacy_v2` also on a Windows PC: run docs/MANUAL_QA.md, S-14 and S-15, in Zoom, Teams and Google Meet. Do this
  check before `ui_compact_floating` goes to Everyone: while that is on, S-14 proves nothing, because notifications then
  wait for the end of every call. While you
  share the whole screen, a transcript becomes ready: the others must not see its notification, which has the
  recording's title. EchoLedger knows a share only by the meeting app's sharing bar. If it misses one, add that bar to
  web/resources/data/share-bars.json (the apps read it from the server, no app release) and check again. The flag does
  not wait for that: without it EchoLedger holds back no notification at all.
- `projects_v2`, `sidebar_custom` and `row_menu_v2`: with the flag on for one test account, use it once on the phone, on
  the computer and in the browser. All three must show the same: the projects, the order of the sidebar's items, and
  what each row's menu offers.
- `labels_v2`: check that the phone's Settings search finds Labels in the released build. Not on launch day: `php
  artisan echoledger:default-labels` adds labels to the accounts that have none, and there is no undo. Two or three days
  after the launch, after a fresh backup: `--dry-run` first, then once.
- `ca_project_folder`: the flag has only lists or Everyone. Which plans get the folder is set in Admin › Plans, in each
  plan's Call Assistant section, **Project folder**: until someone changes it there, it is on for Business and for
  Personal. Before the flag goes on, check that it is on for Business and off for every other plan.

Once these flags are on for everyone, the user guide is out of date where it says "(Live Assist until the new name
reaches your account)" (`ca_names`), "It closes after 8 seconds" (`ca_mic_prompt_v2`: 12 seconds), "Private in calls
(coming soon; not on yet)" (`ca_privacy_v2`) and, twice, that screen help is not on yet (`ca_screen_help`). The new
words go in the next web release, the name's with the test that keeps it until then (CallAssistantNameTest).

**Check:** a short live session on a Free test account in an updated app: Go deeper shows the upgrade line and starts
nothing, fast answers go on. The post-deploy check once more.

**Later, when most devices run this release:** the two live-session cost switches go on together,
docs/runbooks/RELEASE_DAY_COSTS.md.

## The first 48 hours

Run the post-deploy check at +1 hour, +6 hours, +24 hours and +48 hours, and keep its output with the launch log.
Anything that crosses a line below starts docs/runbooks/INCIDENT.md at the level shown.

| What | Where | Line | Who |
|---|---|---|---|
| Website, console, connector, relay up | Uptime monitors (docs/runbooks/MONITORING.md) | Red for more than 5 minutes: S0 | Deployer; the **Owner**'s phone out of hours |
| Server health | `https://<server>/healthz` | Any check not `ok`; the backup older than 36 hours: S1 | Deployer |
| Server errors | The error alerts to `<alerts-address>` (and Sentry, once its DSN is set) | Each mail "Problem …" is a new one: S1. It comes once, so how often it happens is in the log (and in Sentry) | Deployer |
| Relay journal | DEPLOY.md §12, check 5 | Any `startup_failed`, `report_dropped` or `report_queue_full`; many `auth_rejected` after the first 15 minutes: S1 | Deployer |
| Speech-to-text capacity | Admin › Settings › Storage › Monthly limit › **Live sessions given and refused**, and the red banner on the admin dashboard | Any refusal: people could not start a call. A higher provider plan is a payment: **Owner** | Deployer, then **Owner** |
| Spend | The hourly spend alert email; each provider's console | Any alert: find the account or the loop within the hour. Raising a limit: **Owner** | Deployer, then **Owner** |
| Sign-ups | Admin › Customers, newest first (the list shows the day) | A sudden jump from one network, or accounts that look made by a script: S2 | Deployer |
| Email | A test email (Admin › Settings › Email); bounces in `<alerts-address>` | Any bounce or a test email in spam: S2 (docs/EMAIL_DNS.md) | Deployer |
| Hosting resources | hPanel (CPU, memory, processes, disk) | Over 80 % for 15 minutes, or disk over 85 %: S2 | Deployer |
| Relay server | The relay VPS's ops checks (deploy/vps/README.md) | CPU over 80 % or swap in use: S2 | Deployer |
| What people say | `<support-address>`, the stores' reviews, "Copy diagnostics" reports | "Can't record", "no answers", or a crash: S1 bug for that app | Deployer; replies by the **Owner** |

On **14 January 2027**, after 10:00 UTC, look once at **Live sessions given and refused**: the speech provider's change
of that day reaches the apps nobody updated.

After 48 hours without an S0 or S1: write one line in the launch log (time, release, anything that happened), and go
back to the normal monitoring in docs/runbooks/MONITORING.md.
