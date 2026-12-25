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

| | |
|---|---|
| **Pre-checks** | The tag's relay tests pass. The current release is noted for the way back: `readlink /opt/assist-relay/current`, its pack, and a dated copy of `/etc/assist-relay/relay.env` (DEPLOY.md §12, "Before the restart"). |
| **Run** | services/assist-relay/DEPLOY.md §4 (build and install into `releases/<commit>`), switch `current`, restart in the chosen hour. |
| **Check** | DEPLOY.md §12 "Health checks after the restart", items 1 to 4 (`listening` with the expected pack, `providers_fetched`, no `startup_failed`, a practice session shows `attached`). Then the post-deploy check: both `/healthz` lines and the relay certificate say `ok`. |
| **Stop and roll back if** | Any of those fails: DEPLOY.md §12 "Rolling the relay back" (switch `current` to the noted commit, restart, the same checks with the old pack). Never go back past 1.9.0-s while the web server is live. Step by step: docs/runbooks/ROLLBACK.md. |

## Step 2: the web server

| | |
|---|---|
| **Pre-checks** | Step 1 healthy. A database backup that `gzip -t` passes, **before** `artisan down`. No queued jobs (`select queue, count(*) from jobs group by queue` is empty) and no live call (Admin › Live Assist). The `.env` lines the release needs are there. |
| **Run** | web/DEPLOY.md "Updating" on the shared hosting: `artisan down`, upload the code (`.env`, `public/.htaccess` and `storage/` stay), `migrate --force`, `optimize:clear`, `optimize`, `artisan up`; wait 2 minutes; `php artisan echoledger:preflight` until it ends with "Ready"; `bash deploy/check-php.sh --php <CLI PHP> --url https://<server>`. |
| **Owner** | Any new key the release needs goes into Admin › API Credentials (never in a chat or a file). |
| **Check** | Preflight "Ready". One token mint: a test account starts one session, the answer is `201` with `relay.url` and `relay.token`, and the relay's journal shows `attached`. Then the post-deploy check: every line `ok` except, before step 3, possibly the manifest line. |
| **Stop and roll back if** | A migration fails: the site stays down; fix it, or put the previous code back and restore the backup, then `up`. Preflight is not Ready after two runs, or the token mint fails: `down`, the previous code, `optimize:clear && optimize`, `up`. Restoring the database after `up` loses what people saved since: **Owner** decides. Some older migrations cannot be undone with `migrate:rollback` on this database: restore the backup instead of rolling back far. Step by step, from the deploy's backup folder: docs/runbooks/ROLLBACK.md. |

### The migrations, rehearsed (23 Dec 2026)

From the code production runs (8d8747387, 18 Dec) to v1.1: **9 new migrations**; none of the earlier ones changed.

**How it was rehearsed:**
- A throwaway MariaDB 11.8 database at production's schema, with the plan values set by hand as on production.
- 1,000,000 rows each in `assist_usage` (312 MB) and `assist_suggestions` (517 MB), far more than production holds
  today, so the real times are shorter.
- A second connection kept writing to `assist_usage` and reading `assist_suggestions` every 0.1 s, to see what waits.

It has **not** been run on a copy of production's data yet. When the owner runs the restore test
(docs/runbooks/BACKUP_RESTORE.md, with `--keep`), run `php artisan migrate --force` on that copy and add its times here.

| Migration | Time at 1M rows | What waits |
|---|---|---|
| `2027_01_24_000001_add_screen_looks_to_plans` | 0.1 s | nothing (the 4 plans) |
| `2027_01_25_000001_call_assistant_prep_items` | 20–23 s | **writes to `assist_usage`**: a column becomes nullable and gets a foreign key, so the table is copied. The probe's one long wait (an insert held 11.5 s) comes from this migration, the only one that copies a table. The rest is new tables. |
| `2027_01_26_000001_add_e2e_ms_to_assist_suggestions` | 0.2 s | nothing (columns added instantly) |
| `2027_01_26_000002_add_route_to_assist_usage` | 1 s | nothing (instant columns; the index is built online) |
| `2027_01_27_000001_add_call_assistant_counts_to_plans` | 0.5 s | nothing (plans, one instant column, a new table) |
| `2027_01_27_000002_create_practice_speech_grants` | 0.3 s | nothing (a new table) |
| `2027_01_28_000001_add_shown_index_to_assist_suggestions` | 2 s | nothing (built online; reads stayed under 40 ms) |
| `2027_01_29_000001_launch_plan_values_on_a_fresh_install` | < 0.01 s | changes nothing on production: plans set by hand are left as they are (checked: no `launch_plan_values_moved` table) |
| `2027_01_29_000002_free_plan_description_names_its_transcription` | < 0.01 s | the Free plan's description, only while it holds the old text |
| **All 9** | **26–29 s** | `migrate:rollback --step=9` undoes all 9 in 9.7 s |

**What this means on the day:**
- **Before `artisan down`:** `select count(*) from assist_usage;` gives the scale. The slow migration takes about
  23 s per million rows; today that is seconds.
- **During the migrations:** they run inside `artisan down` (step 2), so nobody waits on them.
- **Rolling back:** if step 2 is rolled back, these 9 undo with `php artisan migrate:rollback --step=9`. The rule
  "restore the backup instead of rolling back far" is about older migrations.
- **The post-deploy check on the copy (served locally over HTTPS):** 11 ok. The 2 misses are expected on a copy:
  `/healthz` (no scheduler or backup runs there), and `/downloads/desktop.json` (no desktop build published, as on
  production today).

## Step 3: the apps (**Owner**: a release to users)

| | |
|---|---|
| **Pre-checks** | Step 2 healthy and its token mint worked. The Mac builds pass `sh desktop/scripts/check-mac-signature.sh <EchoLedger.app> --pinned`; each build was installed once on a test device and started a session against `<server>`. |
| **Run** | The desktop builds in the order of desktop/RELEASE.md "Release day: the update feed, step by step" (sign, check each signature names the version, publish, check the feed). For each desktop build: `php artisan echoledger:publish-release <installer> --platform=<windows, macos-arm or macos-intel> --app-version=<version> --signature=<file>.sig` (a Mac also takes `--updater-file`; desktop/RELEASE.md). The Android build as in mobile/RELEASE.md (`--platform=android --code=<version code>`). The GitHub release gets all three files; older releases are removed. |
| **Check** | The post-deploy check, now with every line `ok`: the manifest lists the three platforms, signed, at the version the downloads page shows. On a test device with the previous version: the update is offered, installs, and a session starts. |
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
| `ca_screen_help` | Screen help, and its looks on the meter | Off until the **Owner** decides |
| `ca_phone_view` | Show on my phone (needs the relay's `/healthz` to list `companion`) | Off: the phone app's side comes after launch |
| `ca_project_folder` | Screen help reading the call's project folder | Off for the first week, then on for Business only |
| `ca_mic_prompt_v2` | The "Record?" prompt's second look | **Everyone** |
| `ca_privacy_v2` | Every window private in calls, each with its own Show in screen shares switch | **Everyone** |
| `v21_aftercall_notify` | The phone's after-call notification with Transcribe and Delete | **Everyone** |
| `v21_aftercall_card` | The desktop's small after-call card | **Everyone** |
| `v21_panel_flyout` | The panel opens over the page under 1200 px (desktop and web) | **Everyone** |
| `v21_zoom` | Zoom in Settings › Appearance (desktop and web) | **Everyone** |
| `v21_preview_pane` | The Library's preview pane (desktop and web) | **Everyone** |
| `v21_urdu` | The desktop app in the account's language (Urdu) | **Everyone** |
| `call_rules` | After each call, and the rules per contact and app, kept for the whole account | **Everyone** |
| `v21_win_titlebar` | The desktop's own title row on Windows | Off until the Windows title row pictures pass and the Microsoft Store certifies the app |

The v2.1 flags and `call_rules` have been on for the owner's account since 25 Nov, so they need only the Everyone step.
`live_assist` and `aud_win10_follow` (on as it starts) stay as production has them. The Call Assistant rows match
services/assist-relay/DEPLOY.md §12, except that the owner turned `ca_mic_prompt_v2` and `ca_privacy_v2` on for launch
(23 Dec 2026): where §12 still has them off, follow this table. If any other flag is set differently there, stop and
ask before turning anything on.

Once `ca_names` is on for everyone, the user guide's "(Live Assist until the new name reaches your account)" is out of
date. It goes in the next web release, with the test that keeps it until then (CallAssistantNameTest).

**Check:** a short live session on a Free test account in an updated app: Go deeper shows the upgrade line and starts
nothing, fast answers go on. The post-deploy check once more.

## The first 48 hours

Run the post-deploy check at +1 hour, +6 hours, +24 hours and +48 hours, and keep its output with the launch log.
Anything that crosses a line below starts docs/runbooks/INCIDENT.md at the level shown.

| What | Where | Line | Who |
|---|---|---|---|
| Website, console, connector, relay up | Uptime monitors (docs/runbooks/MONITORING.md) | Red for more than 5 minutes: S0 | Deployer; the **Owner**'s phone out of hours |
| Server health | `https://<server>/healthz` | Any check not `ok`; the backup older than 36 hours: S1 | Deployer |
| Server errors | The error alerts to `<alerts-address>` (and Sentry, once its DSN is set) | A new kind of error, or more than 10 of one kind in an hour: S1 | Deployer |
| Relay journal | DEPLOY.md §12, check 5 | Any `startup_failed`, `report_dropped` or `report_queue_full`; many `auth_rejected` after the first 15 minutes: S1 | Deployer |
| Speech-to-text capacity | Admin › Live Assist (refused live sessions) | Any refusal: people could not start a call. A higher provider plan is a payment: **Owner** | Deployer, then **Owner** |
| Spend | The hourly spend alert email; each provider's console | Any alert: find the account or the loop within the hour. Raising a limit: **Owner** | Deployer, then **Owner** |
| Sign-ups | Admin › Users (new accounts in the last hour) | A sudden jump from one network, or accounts that look made by a script: S2 | Deployer |
| Email | A test email (Admin › Settings › Email); bounces in `<alerts-address>` | Any bounce or a test email in spam: S2 (docs/EMAIL_DNS.md) | Deployer |
| Hosting resources | hPanel (CPU, memory, processes, disk) | Over 80 % for 15 minutes, or disk over 85 %: S2 | Deployer |
| Relay server | The relay VPS's ops checks (deploy/vps/README.md) | CPU over 80 % or swap in use: S2 | Deployer |
| What people say | `<support-address>`, the stores' reviews, "Copy diagnostics" reports | "Can't record", "no answers", or a crash: S1 bug for that app | Deployer; replies by the **Owner** |

After 48 hours without an S0 or S1: write one line in the launch log (time, release, anything that happened), and go
back to the normal monitoring in docs/runbooks/MONITORING.md.
