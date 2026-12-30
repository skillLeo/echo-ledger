# Deploying the EchoLedger server (shared hosting / cPanel)

The server is a standard Laravel 13 app with no daemons: one cron entry drives the queue, the webhook
reconciler and the 30-day retention cleanup.

## Requirements
- PHP **≥ 8.4.1** (the lock file enforces it) with `sodium`, `pdo_mysql` (or `pdo_sqlite`), `mbstring`, `intl`,
  `fileinfo`, `zip`, `curl`, `openssl`, and since v1.5 `gd` with WebP (screen moment thumbnails). `sodium` and `openssl`
  are also what the Claude and ChatGPT connector signs its tokens with (`lcobucci/jwt`). Also `ctype`, `dom`, `filter`,
  `libxml`, `session`, `tokenizer` and `xmlreader`, which most builds have. Hosts often run the web and the command line
  on two different PHPs, each with its own extensions: since W-INC-1124 (sodium dropped by a hosting change), check
  both after each deploy and after any change to the hosting's PHP with
  `bash deploy/check-php.sh --php <the CLI PHP cron uses> --url https://<console host>` (PASS or FAIL per PHP; exit 1
  on a FAIL; the script is in the repository's `deploy/` folder, not in `web/`, so copy it to the server and run it in
  the app folder). `php artisan echoledger:health` and `php artisan about` say the same for one CLI PHP.
- MySQL 8 / MariaDB 10.6+ (or SQLite for single-user installs).
- HTTPS on a public domain (providers deliver webhooks to `APP_URL`; the apps connect to it). Passkeys are tied
  to the host of `APP_URL`: changing the domain later means adding passkeys again (passwords keep working).
- Recommended PHP limits: `post_max_size >= 8M` (chunks are ≤ 5 MiB raw bodies), `upload_max_filesize >= 4M`
  (since v1.5 a screen moment is a multipart upload of up to 3 MB), `memory_limit >= 256M` (playback decrypts in
  memory; a large screen is decoded by GD for its thumbnail), `max_execution_time >= 60` for web requests.
- Since 2.1 (AIX-01) the For AI PDF is made with mPDF (`mpdf/mpdf`, GPL-2.0, server only, never in the apps; it
  brings `setasign/fpdi`, `mpdf/psr-log-aware-trait` and `mpdf/psr-http-message-shim`, and `myclabs/deep-copy` is now
  needed outside dev): upload the new `vendor/` once. It writes its font cache to `storage/framework/cache/mpdf`, and
  a large recording's export is made by its own queue worker (`ai-exports`, below), which may use up to 1 GB while it
  writes the PDF.
- Since launch (2.3), **qpdf** 10 or later: the Call Assistant's Get ready counts a PDF's pages and splits a long one
  with it. Shared hosting has none and no sudo: put the official Linux build in the account's home and set
  `ASSIST_QPDF_BINARY` to its full path, as in "qpdf on shared hosting (no sudo)" below. Without it `php artisan
  echoledger:preflight` fails and every PDF is refused.

## First deploy
1. Upload the `web/` folder above `public_html` and point the domain's document root at `web/public`.
   On hosts that force `public_html`, symlink it: `ln -s ~/echoledger/web/public ~/public_html`.
2. Locally run `composer install --no-dev --optimize-autoloader` and `npm ci && npm run build` (`package-lock.json`
   pins the build tools; the build also makes the console theme), then upload `vendor/` and `public/build/` (or run
   them on the host if SSH + Composer are available). Composer also publishes the console's own scripts,
   styles and fonts into `public/` (`php artisan filament:upgrade`); the console loads nothing from other hosts.
3. Create `.env` from `.env.example` and set at least:
   ```
   APP_ENV=production
   APP_DEBUG=false
   APP_URL=https://ledger.example.com
   DB_CONNECTION=mysql   # + DB_HOST / DB_DATABASE / DB_USERNAME / DB_PASSWORD
   QUEUE_CONNECTION=database
   DB_QUEUE_RETRY_AFTER=960
   SESSION_SECURE_COOKIE=true
   ASSIST_QPDF_BINARY=/home/USER/bin/qpdf   # the full path; see "qpdf on shared hosting (no sudo)"
   ```
   **`APP_URL` must be exactly the address people and the apps use.** Every link this server makes starts with it, and
   since v1.5 it answers only that host (no subdomains): with any other address, `www.` included, every request fails
   with 400. Serving a second name? Redirect it to this one at the web server.
4. `php artisan key:generate --force`
5. `php artisan echoledger:key` — writes `ECHOLEDGER_RECORDINGS_KEY`.
   **Back this key up offline (password manager).** Without it every stored recording is unreadable. It is
   deliberately separate from `APP_KEY`; never rotate it while recordings exist.
6. `php artisan migrate --force`
7. `php artisan echoledger:make-admin --email=you@example.com` (min 12-char password).
   Two-factor sign-in is optional and recommended. Turn it on from the profile page after the first sign-in; it
   shows the recovery codes once — store them safely. Prefer this command to `db:seed` on a server; outside
   `APP_ENV=local` the seeder never uses the demo password (it needs `ADMIN_PASSWORD` with 12+ characters, or it
   prints a random one once).
8. `php artisan passport:keys && chmod 600 storage/oauth-private.key storage/oauth-public.key`: the keys of the Claude
   and ChatGPT connector, see below. Once only.
9. `php artisan config:cache && php artisan route:cache && php artisan view:cache && php artisan filament:optimize`
10. In **Admin → API Credentials** paste the AssemblyAI API key and press **Generate** for the webhook secret.
   In **Admin → Settings** pick providers per use-case and add the certificate pins (see below).

## qpdf on shared hosting (no sudo)
Since launch (2.3) the Call Assistant's Get ready counts a PDF's pages and splits a long one with **qpdf**. Without it
every PDF is refused ("PDFs can’t be read here yet. Try a Word or text file."; the API says `503 pdf_not_set_up`), and
`php artisan echoledger:preflight` fails: its `PDF reader (qpdf)` line says `MISSING` and the run ends `Not ready`
(exit 1). Shared hosting has no qpdf and no sudo, so the official Linux build goes in the account's home, in `~/bin`.
On a VPS install the system package instead (docs/DEPLOY_VPS.md). Over SSH, as the hosting account:

1. **Check the system.** `ldd --version | head -n 1` must show 2.34 or later. The official build is made on Ubuntu
   22.04 and uses the host's own C and C++ libraries (glibc 2.34, libstdc++ from GCC 11), zlib and gmp. On an older
   system (glibc 2.28, say) it does not run: ask the host to move the account to a newer system, or use a VPS.
2. **Download and check it.** The latest release is on https://github.com/qpdf/qpdf/releases (12.4.4 when this was
   written); take its `qpdf-<version>-bin-linux-x86_64.zip` and `qpdf-<version>.sha256`:
   ```
   cd ~ && V=12.4.4
   curl -fLO https://github.com/qpdf/qpdf/releases/download/v$V/qpdf-$V-bin-linux-x86_64.zip
   curl -fLO https://github.com/qpdf/qpdf/releases/download/v$V/qpdf-$V.sha256
   grep bin-linux-x86_64.zip qpdf-$V.sha256 | sha256sum -c -    # must say OK
   ```
3. **Unpack it into the home folder:** `unzip -o qpdf-$V-bin-linux-x86_64.zip 'bin/qpdf' 'lib/*' -d ~`. That gives
   `~/bin/qpdf`, and its libraries in `~/lib`: qpdf looks for them in `../lib` from its own folder, so keep `~/bin`
   and `~/lib` side by side. No `unzip` on the host? `python3 -m zipfile -e qpdf-$V-bin-linux-x86_64.zip ~`, then
   `chmod 755 ~/bin/qpdf && ln -sf libqpdf.so.30.4.4 ~/lib/libqpdf.so.30`: Python unpacks neither the run permission
   nor the library's link (those are 12.4.4's names; `ls ~/lib` shows another release's).
4. **Check that it runs:** `~/bin/qpdf --version` prints `qpdf version 12.4.4`. `version 'GLIBC_2.34' not found`
   means the system is too old (step 1); `error while loading shared libraries: libqpdf.so.30` means `~/lib` is not
   beside `~/bin`, or the link from step 3 is missing. Then remove the two downloads.
5. **Set its full path** in `web/.env`. Cron starts the workers with the PATH `/usr/bin:/bin`, so a bare `qpdf` is
   not found there; and `.env` expands neither `~` nor `$HOME` (`echo ~/bin/qpdf` prints the path to write):
   ```
   ASSIST_QPDF_BINARY=/home/USER/bin/qpdf
   ```
   Then `php artisan config:cache`, so the cached settings have it.
6. **Run the preflight:** `php artisan echoledger:preflight` (docs/ADMIN_GUIDE.md "Before turning on flags"). It runs
   qpdf from that path as the workers do, with their memory limit, and must say
   `OK       PDF reader (qpdf): qpdf version 12.4.4.` Otherwise it says what is wrong: `not found` (no qpdf and no
   `ASSIST_QPDF_BINARY`), `ASSIST_QPDF_BINARY is set, but qpdf does not run there` (a wrong path, or step 4 fails), or
   `runs here, but not from cron's PATH` (a qpdf only your own shell finds). Any `MISSING` line ends the run with
   `Not ready` (exit 1): fix it before turning the Call Assistant's flags on.

A newer qpdf later: steps 2 to 4 with its version. `ASSIST_QPDF_BINARY` stays as it is.

## Imported files' names (contract 2.0.0-ah, LIST-07)
- **Migration `2027_01_08_000001_add_file_name_to_capture_sessions`:** recordings get `file_name` (null for every one). For imports from before it, the
  migration keeps the name where that is safe (nobody renamed the recording, the server did not title it, and its title
  is still the file's name: a request link's own record of the name, or a phone's, recorder's or meeting app's naming
  pattern); it changes no title. How many it kept is in the log ("LIST-07: kept the file name of earlier imports"). If
  that part fails, the migration still finishes: the log says so ("…were not kept") and those imports keep their titles.
- **After** the migration, give those imports their automatic titles (their transcripts are done, so nothing else will):
  1. `php artisan echoledger:backfill-titles --dry-run` lists what would change; check that only file-name titles
     ("WhatsApp Video 2026-12-02 at 12.07.41 (1)", "VID_20261102_123456") are in it.
  2. `php artisan echoledger:backfill-titles` changes them and prints the log's name (undo: `--undo=<log name>`, as in
     "Automatic titles for older recordings" under Updating).
- **Rollback** (`migrate:rollback --step=1`) drops the column: the kept file names go; titles stay as they are then.
- **Check after:** `GET /api/library?limit=5` with a device token carries `file_name` (null except for imports).

## Row indicators (contract 2.0.0-i)
- **Migration `2026_12_21_000001`:** recordings get `important` (false for every one, with an index next to
  `pinned`'s) and the new table `label_colors` (one row per coloured label of a person in a workspace; it goes with the
  person or the workspace by its foreign keys). Nothing existing is rewritten, so the migration is quick at any size.
- **Before:** the usual database dump. **Rehearsal** on a copy, on the Mac, with the dump and this release's `web/`:
  `deploy/rehearse-migrations.sh --dump <backup>/db.sql.gz --web <release>/web --expect <new migrations> --checks
  deploy/checks/2.0.0-i.sql`. It imports the dump into a throwaway MariaDB and runs `migrate --pretend`, `migrate`, the
  checks, `migrate:rollback`, the checks, and `migrate` again, with the row counts compared at each step; it ends with
  "REHEARSAL PASSED" or stops at the first failure. It never connects to the server and needs none of its keys.
  (On 50,000 recordings: about two minutes; the migration itself 0.4 s up, 0.15 s down.)
- **Rollback** (`migrate:rollback --step=1`) drops the column and the table: the important flags and label colours
  people set since the deploy are lost; recordings, labels and everything else stay. To keep them, restore the dump
  instead and accept that anything else written since is lost.
- **Check after:** `GET /api/library?limit=1` with a device token carries `important`, `label_colors` and `expires_at`;
  older apps ignore them.

## Live Assist monitoring (plan B4)
- **Migration `2026_12_22_000001`:** the new table `assist_relay_checks` (one row every 5 minutes while a relay address
  is set, one when its answer changes, and one for each "Check the relay now": host, time, scheduled or manual, ok, milliseconds, version, the
  check's own sentence; one more, `second`, for each answer that came to the second question; 7 days kept), and two
  indexes on `assist_sessions` (`status, ended_at` and `started_at`) for the page's counts. Nothing existing changes.
  Rollback (`migrate:rollback --step=1`) drops the table, the uptime history with it, and the two indexes.
- **Scheduler:** `assist:relay-check` every minute (in the same `schedule:run` cron as the rest). Each run asks
  `https://<relay host>/healthz` once (3 s at most, a second time only after 1.2 s of silence, public addresses only), so
  the server must be able to reach the relay over HTTPS, as Live Assist itself already needs. The second question needs
  seven `curl_multi_*` functions of PHP (`RelayHealth::FOR_TWO_AT_A_TIME`); where one of them is switched off, the relay
  is asked once. When asking twice breaks on our side, it is asked once as well, and the log gets one line with the class
  of the error alone.
- **Check after:** Admin → Usage → Call Assistant stats shows "Relay" with a state, and within 5 minutes a first check; "Check the
  relay now" adds one at once. No content is shown or stored: states, times and numbers only.

## Cron (the only background process)
```
* * * * * cd /home/USER/echoledger/web && php artisan schedule:run >> /dev/null 2>&1
```
The scheduler (`routes/console.php`) runs:
- `queue:work --stop-when-empty --max-time=55 --tries=3 --timeout=900` every minute (`withoutOverlapping(15)`)
- since v1.9, Live Assist's reports on their own queue: `queue:work assist-reports --queue=assist-reports
  --stop-when-empty --max-time=55 --tries=1 --timeout=420` every minute (`withoutOverlapping(10)`). Its connection
  (`config/queue.php` `assist-reports`) uses the same driver as `QUEUE_CONNECTION` with `retry_after` 480, longer than
  a report can take, so one is never made twice.
- since 2.1 (AIX-01), For AI exports of large recordings on their own queue, so a long PDF never holds up
  transcription: `queue:work ai-exports --queue=ai-exports --stop-when-empty --max-time=55 --tries=1 --timeout=900`
  every minute (`withoutOverlapping(20)`). Its connection (`config/queue.php` `ai-exports`) uses the same driver as
  `QUEUE_CONNECTION` with `retry_after` 960, longer than an export can take, so one is never made twice. Nothing else
  to set up on shared hosting; on a VPS add its supervisor program (docs/DEPLOY_VPS.md).
- since 1.9.0-t (V23-14), the Call Assistant's Get ready on its own queue, so a prep never waits behind the long jobs:
  `queue:work assist-prep --queue=assist-prep --stop-when-empty --max-time=55 --tries=1 --timeout=180` every minute
  (`withoutOverlapping(10)`). Its connection (`config/queue.php` `assist-prep`) uses the same driver as
  `QUEUE_CONNECTION` with `retry_after` 240, longer than a job can take. Nothing else to set up on shared hosting; on a
  VPS add its supervisor program (docs/DEPLOY_VPS.md).
- since launch (2.3), a transcript's Roman Urdu and English views on their own queue, one at a time (a long transcript
  can take 30 minutes): `queue:work transcript-views --queue=transcript-views --stop-when-empty --max-time=55 --tries=1
  --timeout=1800` every minute (`withoutOverlapping(35)`). Its connection (`config/queue.php` `transcript-views`) uses
  the same driver as `QUEUE_CONNECTION` with `retry_after` 1860, longer than a job can take, so no second worker takes
  one over. Nothing else to set up on shared hosting; on a VPS add its supervisor program (docs/DEPLOY_VPS.md).
- while Madad is open (`MADAD_OPEN`), finished calls read for facts on their own queue, one at a time (a question to the
  model can take 5 minutes): `queue:work madad-reading --queue=madad-reading --stop-when-empty --max-time=55 --tries=1
  --timeout=420` every minute (`withoutOverlapping(10)`). Its connection (`config/queue.php` `madad-reading`) uses the same
  driver as `QUEUE_CONNECTION` with `retry_after` 480, longer than a job can take, so no question is paid twice. Nothing
  else to set up on shared hosting; on a VPS add its supervisor program (docs/DEPLOY_VPS.md). Once a night (02:40) it also
  looks for calls that still wait
- `stt:reconcile` every 5 minutes (recovers missed webhooks, retries provider-side deletes)
- since B4, `assist:relay-check`, now every minute (`withoutOverlapping(5)`): one health check of the Live Assist relay
  (3 s, a second question only after 1.2 s of silence, public addresses only); one in 5 minutes and each change is kept 7
  days for Admin → Usage → Call Assistant stats. 3 misses in a row are a problem for the alarms, 3 answers in a row end
  it; nothing when no relay is set
- `echoledger:alarms` every minute (`withoutOverlapping(5)`): sends the alarms' mails that wait, says what is over, and by
  hand lists the open problems with their technical words (docs/runbooks/MONITORING.md). The open problems are in
  `storage/framework/alerts`: `optimize:clear` leaves them, so leave `ERROR_ALERT_CACHE_STORE` out of the `.env`
- `usage:balances` every hour at :35 (`withoutOverlapping(30)`): one mail when the prepaid money at AssemblyAI or Soniox
  gets low. It counts from the last balance that was written down, so after the first deploy with it do that one time for
  each: `usage:balances assemblyai --is=<US$> --at="<when it was read, in the site's time zone>"`, and the same for soniox
- since W-INC-1124, `echoledger:health --report` every 5 minutes (`withoutOverlapping(5)`): the PHP extensions above
  and a round trip through the recordings cipher. A failure writes one critical line to the log, puts a banner on the
  admin dashboard for super admins (which also checks the web PHP on each visit) until a check passes, and is one
  problem for the alarms: one mail, and one when it is over. Since W-INC-1125 it runs as `echoledger:health --report --web`: it also asks
  the web PHP at `<APP_URL>/health/php` (so APP_URL must reach this server from itself; when it cannot, a warning is
  logged and nothing is mailed), the Activity item and `echoledger:alarms` name what each PHP lacks and the
  `selectorctl ... --enable-user-extensions=` line that turns it back on. This only works while
  the `schedule:run` cron runs: `php artisan schedule:list` must show it. Meanwhile an upload that cannot be assembled keeps its parts, and
  `recordings:recover` finishes it once PHP is fixed, with no new upload: for up to 48 hours after `complete` or 8
  recovery rounds (15 minutes apart at first, doubling up to 8 hours), after which the device is asked for the file.
- since launch (2.3, QA-H10), `echoledger:preflight --report` hourly at :45 (`withoutOverlapping(10)`): the deploy
  preflight (below), run as the workers run. A check that still fails a minute later goes to the alarms
  (`ERROR_ALERT_EMAIL`, `ERROR_ALERT_WEBHOOK_URL`): one mail for the checks that fail together, one more when another
  fails later, and one when they pass again. The log gets the failing
  checks' names only.
- since launch (2.3), `echoledger:send-deletions` every minute, only when something was deleted since the last run
  (`withoutOverlapping(10)`): sends the list of deletions to the backup bucket ("The list of deletions" below). A run
  that fails is tried again every minute, and goes to the error alerts from the tenth minute on.
- `recordings:retention` daily at 03:00 Asia/Karachi (since STO-A: recordings past their retention go to Trash, their
  audio only unless the person chose Everything; people are told 3 days before). It is a dry run until an admin turns
  off Admin › Settings › Storage › Retention dry run: until then it only logs counts and ids and warns nobody, so the
  first real run only warns and moves start 3 days later. `recordings:empty-trash` hourly
  (Trash erases what has waited 7 days, 168 hours; a server that stored the old 48 is raised to 168 by the migration,
  any other value stays) and `model:prune` daily (webhook events, old tombstones and other expired rows)
- `sanctum:prune-expired --hours=24` daily
- `echoledger:prune-cache` daily at 04:45: deletes expired rows from `cache` and `cache_locks`, 1,000 at a time
- `echoledger:erase-accounts` hourly (since v1.5: accounts past their 7-day deletion grace are erased with every file
  only they own) and `echoledger:prune-exports` hourly ("Export my data" ZIPs go 24 hours after they are made)

Check what the daily clean-up would delete without deleting: `php artisan model:prune --pretend`. Deleted recordings can
be restored from the console's Recently deleted page for 7 days (Trash's hours, Admin › Settings › Storage).
`--timeout` is enforced only when `pcntl` exists; every provider HTTP call also has its own timeout.

## The list of deletions (since launch, 2.3)
What is deleted, ended or taken back is also written to a file a day in `storage/app/private/deletions/` (the kind, an
internal number and a time, never a name) and sent to the backup bucket within a minute, so a restored backup can be
brought up to date before it opens (docs/runbooks/BACKUP_RESTORE.md, "After a restore"). No migration and no new setting;
`ECHOLEDGER_DELETIONS_DAYS` (60) and `ECHOLEDGER_DELETIONS_PATH` are there if you need them. `storage/` is never part of
a release, so a deploy leaves the list alone.
- **Right after the deploy that brings it:** `php artisan echoledger:backup`. A site restored from a backup made before
  that one does not close by itself ("A copy without a mark" in the runbook).
- **Check after:** the folder has a file named by today's date (UTC), and `php artisan echoledger:send-deletions` says
  "Nothing new to send".
- **Rollback:** nothing to undo. An older release adds nothing to the list while it runs.

## Invitation addresses in the logs (since v1.8 P6.3)
An invite link (`/join/<token>`), an email invitation (`/invitations/<token>?…`) and the sign-up page opened with one
(`/app/register?invite=…`) carry a secret in their address. The app sends `Referrer-Policy: no-referrer` from them and
keeps the link in the session after the first page, but the web server's access log still sees the first address.
On nginx, mask it with the `map` and `log_format echoledger` lines in `docs/DEPLOY_VPS.md` ("Nginx"). On a shared host
whose access log you cannot change, turn the raw access log off in the hosting panel or keep it short (a day).

## Provider dashboards
- **AssemblyAI:** upgrade to a paid plan, enable *Data Controls → Opt out of training*, set transcript TTL to 1 day
  as a backstop. Webhook URLs are sent per request automatically (`/api/webhooks/stt/assemblyai?rid=…`).
- **ElevenLabs:** create a workspace webhook pointing to `https://YOUR_DOMAIN/api/webhooks/stt/elevenlabs`, enable
  retries, copy its HMAC secret + webhook ID into API Credentials. Use a service-account key restricted to STT.
- **Azure:** set region + endpoint in Settings and the resource key in API Credentials.
- **whisper.cpp:** run `whisper-server` behind an HTTPS reverse proxy that checks `Authorization: Bearer <token>`.

## Email and Google sign-in (since v1.5)
- **Email:** Admin panel → Settings → Email takes the SMTP server, port, encryption, user, password and From address; Send a test
  email checks them. Without a server there, the `.env` mailer (`MAIL_MAILER`, `MAIL_HOST`, …) is used. Add the SPF,
  DKIM and DMARC records of `docs/EMAIL_DNS.md` to the From address's domain, or the emails land in spam.
- **Google sign-in:** in the Google Cloud console (APIs & Services → Credentials) create an OAuth client ID of type
  *Web application* with the authorised redirect URI `https://YOUR_DOMAIN/auth/google/callback` (API Credentials →
  Google sign-in shows the exact one), then paste its client ID and secret there. The consent screen asks only for
  `openid`, `email` and `profile`.
- **Sign-up:** Settings → Privacy & security → Who can sign up stays *Nobody* until accounts are opened to the public.

## Plans, roles and privacy (since v1.5)
- **Migration `2026_11_22_000001`:** plans get price, retention days, seats, AI credits and features; Personal (every
  workspace made before) loses the B20 limits it still had at their defaults and has every feature; a Free plan is
  added for new sign-ups (placeholder numbers: 300 minutes, 5 GB, 30 days, 1 seat, US$1 of AI, no Live Translate and
  no AI notes). Filing rules become each person's. In a team workspace, a recording, folder or request link one
  person put in another person's project moves (with its notes and memory lines) to a new top-level project of its
  own maker named like that one ("Acme", or "Acme (2)"); nothing is deleted. Rollback (`migrate:rollback
  --step=1`) moves Free workspaces to Personal, gives Personal its B20 limits back, turns admins and viewers into
  members, keeps those new projects, and refuses while two people of one workspace have the same filing rule (it
  names them).
- **Privacy:** after this deploy owners and admins no longer see their members' recordings and projects. On a
  one-person server nothing changes.
- **Plans page and Server usage:** System → Plans makes, edits and assigns plans; System → Server usage has the
  costs per provider, workspace and person with its own price table (Prices). Check the Free plan's numbers before
  opening sign-up.
- **Members' console:** Admin panel → Settings → Privacy & security → Members can use the console (on by default); off, members
  and viewers are pointed to the apps.

## The security review of v1.5.0
- **`APP_URL` is now enforced.** It must be exactly the address people and the apps use, before this deploy (step 3 above).
  On a VPS, add the first block of the Nginx section in `docs/DEPLOY_VPS.md` too.
- **Migration `2026_11_25_000001`:** a sent project keeps the list of recordings it holds (`sent_items.session_ids`).
  Projects sent before this keep what they hold at that moment; nothing is deleted. Rollback (`migrate:rollback
  --step=1`) drops the column, and a sent project shows whatever is filed in it again.
- **Restart the workers on a VPS** (`php artisan queue:restart`; on shared hosting they restart by themselves). Account
  emails are now encrypted in the queue; those already waiting are still sent.
- **Usage reports count only after a token.** The record of which device was given a token is in the cache: clearing the
  cache (`cache:clear`) makes the reports of streams open at that moment count as 0, until the device's next token.

## Refused live sessions (since v2.1)
- **What the cache holds.** Which device was given an AssemblyAI token, and which accounts reported a refusal
  ("Reported by N accounts"), are kept in the cache only. A deploy's `optimize:clear` empties it: reports from streams
  open at that moment are dropped until the device's next token, and the banner's account list starts again.
- **What a deploy keeps.** The counts, when the alert was hidden, the first refusal after that (the banner's "the first
  at …") and when the last email went out are in the database, so the times stay right and the day's email is not sent
  twice.

## Claude and ChatGPT connector (since v1.5)
People add `https://YOUR_DOMAIN/mcp` in Claude or ChatGPT and read their recordings there (`docs/CONNECTOR.md`).
- **Migrations `2026_11_23_000001` to `000005`:** Passport's four tables (clients, codes, access and refresh tokens) and
  `connected_apps`. Nothing else changes. Rollback (`migrate:rollback --step=5`) drops them, so every app connected has
  to be added again; the library is not touched.
- **Keys, once, on the server:** `php artisan passport:keys`, then `chmod 600 storage/oauth-private.key
  storage/oauth-public.key`. Run it as the user PHP runs as, or `chown` the two files to it: Passport refuses a key it
  cannot read and one others can read. They are in `.gitignore`, never commit or upload them from elsewhere. Keep them
  when you update. `--force` makes new ones, which signs every connected app out (nothing is lost; they sign in again).
  Without the keys `/mcp` and the sign-in answer 500 and everything else works as before.
- **`/.well-known/` on shared hosting:** the discovery addresses are answered by the app, and hosts often keep that
  folder for themselves. When the project folder is the web root and a root `.htaccess` rewrites into `public/`, put this
  next to the App Links line below:
  ```
  RewriteRule ^\.well-known/(oauth-protected-resource|oauth-authorization-server)(/.*)?$ public/.well-known/$1$2 [L]
  ```
- **Which apps may register:** only those that send the browser back to Claude's or ChatGPT's own sign-in address
  (`https://claude.ai/api/mcp/auth_callback`, the same on `claude.com`,
  `https://chatgpt.com/connector_platform_oauth_redirect`, `https://chatgpt.com/connector/oauth/<id>`) or to this
  machine (`localhost`, for Claude Code). Other pages of those sites are refused, because they carry other people's
  content. If an app moves, registering answers `400 invalid_redirect_uri`: `MCP_REDIRECT_DOMAINS` in `.env` replaces
  the list (comma-separated, each with its scheme: an exact address, `.../*` for one more path segment, or no path for a
  whole site, which is the last resort), followed by `php artisan config:cache`.
- **A used sign-in token that comes back** ends that app's connection for that person, because someone else may hold a
  copy: Security shows "App disconnected: used token came back", and the person connects again. A real app that resends
  a refresh token more than 10 seconds later (say, after losing the answer) ends the same way, so if people see this
  often, that app is the first thing to check.
- **The plan:** the `connector` feature on System → Plans. AI notes (project notes, memory, Ask, the brief's remake) are
  a feature of their own, off in a new plan; Roman Urdu and the other views, suggested fixes and screen descriptions
  are never switched off.
- **Clean-up:** the scheduler removes used and expired tokens (`passport:purge`) and apps that registered over a day
  ago and never connected (`echoledger:prune-oauth-clients`), daily. An app that was connected once keeps its
  registration after Disconnect, so it can connect again.
- **Checks:**
  ```
  php -m | grep -E 'sodium|openssl'
  ls -l storage/oauth-*.key                                                # -rw------- for both
  curl -s https://YOUR_DOMAIN/.well-known/oauth-authorization-server       # JSON, https addresses, S256 and mcp:use
  curl -si -X POST https://YOUR_DOMAIN/mcp -H 'Accept: application/json' -H 'Content-Type: application/json' -d '{}' | head -n 12
  ```
  The last one answers `401` with a `WWW-Authenticate` header naming `/.well-known/oauth-protected-resource/mcp`.

## Certificate pins for the device apps
Optional. While this list is empty the apps check the server's certificate as every HTTPS client does; with entries they
accept only the listed public keys (SPKI SHA-256), current + backup. The Call Assistant relay has its own list, and that
one is needed (services/assist-relay/DEPLOY.md). A key's pin:
```
openssl s_client -connect ledger.example.com:443 -servername ledger.example.com </dev/null 2>/dev/null \
  | openssl x509 -pubkey -noout | openssl pkey -pubin -outform der | openssl dgst -sha256 -binary | base64
```
Enter each as `sha256/<base64>` in Admin → Settings → Privacy & security → Certificate pins. Let's Encrypt renewals keep
the pin only with `--reuse-key`; always keep a pre-generated backup key's pin in the list so rotation never locks devices
out. Before you empty a list that had entries, or move behind Cloudflare: docs/runbooks/CLOUDFLARE.md, "Read first".

## Android App Links (since v1.5)
The phone app opens this server's `/s/`, `/p/` and `/r/` links itself when the server answers
`/.well-known/assetlinks.json` (made by the app from `ECHOLEDGER_ANDROID_FINGERPRINTS`). Hosts often pass every
`/.well-known/` request straight through for certificate renewals, so the app never sees it. When the project folder
itself is the web root and a root `.htaccess` rewrites into `public/`, put this line before that pass-through:
```
RewriteRule ^\.well-known/assetlinks\.json$ public/.well-known/assetlinks.json [L]
RewriteRule ^\.well-known/security\.txt$ public/.well-known/security.txt [L]
```
The second line is for `security.txt` (since 2.1, where to report a security problem), which the app writes too.
Check: `curl -s https://<server>/.well-known/assetlinks.json` returns JSON naming `com.echoledger.mobile`, and
`curl -s https://<server>/.well-known/security.txt` returns text starting `Contact: mailto:`.

## Updating
1. While the site is up, upload the new code beside the live one, with its `public/build`, and `vendor/` if composer.lock
   changed. Then `php artisan down`, wait until `pgrep -u "$(id -u)" -f "artisan queue:work"` prints nothing, and swap the
   new code in. `.env`, `public/.htaccess` and `storage/` stay.
2. Count its migrations before any of them runs. The first line lists them, the second prints how many there are: write
   that number down, going back needs it.
   ```
   php artisan migrate:status --pending
   php artisan migrate:status | grep -c Pending
   ```
3. `php artisan migrate --force && php artisan optimize:clear && php artisan optimize && php artisan up`. The count is 0
   after it. If a migration fails, the site stays down: see "Going back" below.
4. Wait 2 minutes, then `php artisan echoledger:preflight` until it ends with "Ready".
5. `bash <release folder>/check-php.sh --php <CLI PHP> --url https://<console host>` in the app folder (both PHPs; the
   script is in the repository's `deploy/`, copied to the server with the release; see Requirements).

**Going back:** while the new code is still there, undo exactly the number you wrote down, with
`php artisan migrate:rollback --step=<the number> --force`. If a migration failed, undo only the ones that ran: the
number, less what still says Pending. If that is 0, skip the command: `--step=0` does not mean none, it undoes the
migrations of the release before. The whole way back is in `docs/runbooks/ROLLBACK.md`, and a deploy with its checks in
`docs/runbooks/LAUNCH_DAY.md`, step 2.

The first update to v1.5 with the connector also needs its keys, once: see "Claude and ChatGPT connector" above.

**qpdf and the preflight (once, with the launch update 2.3).** Before turning the Call Assistant's flags on, put qpdf in
the account's home and set `ASSIST_QPDF_BINARY` as in "qpdf on shared hosting (no sudo)", then run
`php artisan echoledger:preflight`. `optimize:clear` also empties the cache that holds the scheduler's and the
workers' heartbeats, so wait 2 minutes after it before the preflight, and run it again if a line says "no heartbeat
yet".

**"Transcription failed" notifications in plain words (after the v1.8.1 update).** The migration rewrites the ones
already sent. A queue worker the cron started before the upload still runs the old code for up to 55 seconds
(`--max-time=55`) and can send one more in the old words. So after `migrate`, wait a minute, then run
`php artisan echoledger:plain-failure-notifications`. It leaves alone the ones already in plain words, so running it
again is safe (`--dry-run` only counts them).

**Automatic titles for older recordings (once, after the v1.6 update).** Recordings named "Voice note", "WhatsApp call",
after their file ("PTT-20261108-WA0012") or not at all get the first words of their transcript as an automatic title; a
title a person set is never touched, and a call with a known person shows "Call with …" again. No migration, no AI cost.
1. `php artisan echoledger:backfill-titles --dry-run` lists what would change (`--show-titles` shows the new titles,
   `--user=<email>` narrows it to one person, `--limit=` caps it).
2. `php artisan echoledger:backfill-titles` changes them and prints the log's name (`storage/app/private/title-backfills/`;
   it keeps each old title and only a hash of the new one).
3. To undo: `php artisan echoledger:backfill-titles --undo=<log name>`. A title someone changed since is left as it is.
   Running the backfill again changes nothing.

## Local development (this repo)
```
php artisan migrate:fresh --seed      # APP_ENV=local: owner@echoledger.local / change-me-now-please + demo library
php artisan serve
php artisan queue:work --stop-when-empty
```
