# Backup and restore

What is backed up, how much could be lost, how long a restore takes, and the exact steps to restore. The nightly
backup itself is described in docs/ADMIN_GUIDE.md §7c; this page is for the day it is needed.

## What is backed up

| What | Where | How often | Kept |
|---|---|---|---|
| **Database** (accounts, recordings' details, transcripts, notes, settings), gzipped and encrypted with `BACKUP_ENCRYPTION_KEY` | on the server (`storage/app/backups/db/`) **and** in the off-site bucket (`db/`) | every night, 02:00 PKT (`echoledger:backup`) | 7 on the server, 30 days off-site |
| **Stored files**: recordings, screens, project files, payment receipts, profile pictures, the Call Assistant's saved documents (`assist-library/`) and prep files (`assist-prep/`), and the files a request message keeps itself (`request-held/`), once it is sent. They are encrypted already with the recordings key and are copied as they are | off-site bucket (`recordings/`); a file erased on the server moves to `removed/<date>/` | every night, only new or changed files | while they exist, then 30 days |
| **The whole hosting account** (Hostinger's own backups) | Hostinger | daily (Business plan and higher), weekly on smaller plans | 7 days (daily), 7 weeks (weekly) |
| **The keys**: `APP_KEY`, `ECHOLEDGER_RECORDINGS_KEY`, `BACKUP_ENCRYPTION_KEY`, and the connector's `storage/oauth-private.key` and `oauth-public.key` | the owner's password manager | once, and whenever one changes | always |
| **Relay server settings** | the relay VPS (`/var/backups/echoledger-relay/`); a copy on the Mac when the server admin runs `deploy/vps/pull-backup.sh` by hand (once a week) | every day on the VPS | 14 on the VPS, 30 on the Mac |

Not backed up, on purpose: upload parts still arriving (plaintext until the file is whole; the apps send them again),
account exports (made again on request), temporary files, the cache, sign-in sessions (people sign in again), logs, and
the published app builds (`storage/app/downloads/`: they are published again from the release files after a full
restore).

**Without the keys a backup is useless.** The database copy opens only with `BACKUP_ENCRYPTION_KEY`; the stored API keys
in it open only with `APP_KEY`; the recordings open only with `ECHOLEDGER_RECORDINGS_KEY`. These three never go to the
bucket. Keep them in the password manager, and check them with the restore test below.

## How much data could be lost

| What happens | What is lost at most |
|---|---|
| The hosting account or server is lost | Everything since the last nightly run: **up to 24 hours** of changes, including recordings uploaded in that time: the apps do not send a finished upload again. Devices that signed in, or got a new sign-in token, after the backup must sign in again. |
| A person or a bug deletes something | Nothing for 7 days: Trash keeps deleted recordings (Recently deleted). After that, the nightly copy holds it for 30 days. |
| The database is damaged | Up to 24 hours, from the nightly copy. Hostinger's daily backup is a second copy (same company, so not for a lost account). |
| The bucket is lost | Nothing on the server. The next night's run copies everything again. |

**To lower 24 hours to 6:** run the database part more often (`php artisan echoledger:backup --database-only` at
08:00, 14:00 and 20:00 PKT). It is a small change in the web scheduler. Then set `BACKUP_LOCAL_KEEP=28` (4 runs a day
for 7 days; 7 would keep less than 2 days). Note that a passing `--database-only` run counts as a good backup for
`/healthz`, so it stays green even when the nightly file copy fails: the error alert for the failed run is then the
only warning.

## How long a restore takes

| Part | Time | How measured |
|---|---|---|
| Database: open and import | not measured yet: the restore test before launch (owner step 5) prints it | `deploy/restore-test.sh` prints it |
| Files: download from the bucket | size ÷ speed: 20 GB at 100 Mbit/s is about 30 minutes | the bucket's size in the R2 dashboard |
| A new server from nothing (hosting, code, settings, cron, DNS) | about 2–3 hours | web/DEPLOY.md, docs/DEPLOY_VPS.md |

**Target:** the website back within **4 hours** of the decision to restore, with at most **24 hours** of data lost.

## Owner steps (once, before launch)

1. **Off-site copy on.** The server admin runs `php artisan echoledger:backup --check` on the server. It must say
   **The off-site target works.** If it says no target is set, follow docs/ADMIN_GUIDE.md §7c "Owner steps"
   (Cloudflare R2: a private bucket, a token for that bucket only, and the backup key).
2. **Password manager.** One entry, "EchoLedger server keys", with:
   - the server's whole production `.env` file, attached: besides the three keys it holds every setting a new server
     needs (mail, error alerts, the heartbeat, the backup bucket, the app fingerprints, recording de-duplication);
   - `APP_KEY`, `ECHOLEDGER_RECORDINGS_KEY` and `BACKUP_ENCRYPTION_KEY` again as separate fields, for the restore test;
   - the two files `storage/oauth-private.key` and `storage/oauth-public.key` (attach them, or paste their text).

   Copy them from the server yourself (hPanel → File Manager); never send them in a chat or an email. **Attach the
   `.env` again whenever a setting changes on the server.**
3. **Hostinger backups.** hPanel → Websites → the site → Backups: check that daily backups are there. They are an extra
   copy with the same company, not a replacement for the off-site one.
4. **Uptime check on the backup.** The outside monitor on `/healthz` (docs/runbooks/MONITORING.md) goes red when the
   last backup is more than 36 hours old (`"backup": "fail"`).
5. **The first restore test**, below. It proves the keys in the password manager are the ones the server uses, and
   gives the restore time for the table above.

## The restore test (once before launch, then every few months and after a big release)

It runs on the Mac, on a copy. It never touches the server.

**The Mac needs:** MariaDB (`brew install mariadb@11.8`), PHP 8.4 with the sodium extension (`php -m | grep sodium`),
Composer, rclone (only for the files), and the folder for the report (`mkdir -p ~/EchoLedgerTeam/ops`).

1. **Download the newest database backup.** dash.cloudflare.com → R2 → the bucket → `db/` → the newest
   `db-<date>.sql.gz.enc` → Download. Put it in a new folder, `~/restore-test/` (never inside the repo).
2. **The files (optional).** The test picks 20 recordings at random from the database and fails if any is missing
   from the copy, so copy all of them (everything in the bucket but `db/`), or skip this step and leave out `--files`
   in step 5. With rclone and a **read-only** R2 token (R2 → Manage API tokens → Object Read only), in one terminal:
   ```
   export RCLONE_S3_PROVIDER=Cloudflare RCLONE_S3_REGION=auto RCLONE_S3_ENDPOINT='https://<account id>.r2.cloudflarestorage.com'
   read -s RCLONE_S3_ACCESS_KEY_ID && read -s RCLONE_S3_SECRET_ACCESS_KEY && export RCLONE_S3_ACCESS_KEY_ID RCLONE_S3_SECRET_ACCESS_KEY
   rclone size :s3:<bucket> --exclude 'db/**'                          # how big; `df -h ~` must show more free
   rclone copy :s3:<bucket> ~/restore-test/bucket --exclude 'db/**'
   ```
   `read -s` takes the key and the secret without showing them or keeping them in the shell history.
3. **The keys file (the owner, by hand).** Make `~/restore-test/keys.env` with the three lines from the password manager,
   then `chmod 600 ~/restore-test/keys.env`:
   ```
   BACKUP_ENCRYPTION_KEY=base64:...
   APP_KEY=base64:...
   ECHOLEDGER_RECORDINGS_KEY=...
   ```
4. **The code the server runs**, with its packages (the commit is in the last deploy's notes):
   ```
   git worktree add ~/restore-test/code <commit> && (cd ~/restore-test/code/web && composer install --no-interaction)
   ```
5. **Run it:**
   ```
   deploy/restore-test.sh --backup ~/restore-test/db-<date>.sql.gz.enc --web ~/restore-test/code/web \
     --keys ~/restore-test/keys.env --files ~/restore-test/bucket --report ~/EchoLedgerTeam/ops/restore-<date>.txt
   ```
   (Without step 2, leave out `--files ~/restore-test/bucket`.) It opens the backup, imports it into a throwaway
   database, and checks: the tables and rows are there, how new the newest row is, `APP_KEY` opens a stored API key,
   and 20 recordings are in the copy and open with the recordings key (in memory only). It ends with **RESTORE TEST PASSED** or **RESTORE TEST FAILED** and the reason.
6. **Clean up:** `git worktree remove ~/restore-test/code && rm -rf ~/restore-test`. The report holds numbers only.
7. Write the date, the size and the times in the table at the end of this page.

If it fails on a key, the key in the password manager is not the one the server uses: fix that first, it is the
most urgent thing on this page.

`deploy/tests/test-restore.sh` tests the script itself on a made-up backup (MariaDB, PHP and `web/vendor` needed).

## Full restore (the server or the hosting account is lost)

Start docs/runbooks/INCIDENT.md first: one person leads, and the status page says what is happening.

1. **A new server.** Hostinger again (web/DEPLOY.md) or a VPS (docs/DEPLOY_VPS.md). Same PHP version and extensions.
2. **The code** of the release that was live (the last deploy's commit): web/DEPLOY.md "First deploy", steps 1–2.
3. **Settings.** The production `.env` from the password manager, exactly as it was; change only the database lines
   (`DB_*`) to the database made in step 4. **Never run `key:generate` or `echoledger:key` here:** new keys make every
   stored recording and API key unreadable. Provider keys in Admin → API Credentials come back with the database.
4. **The database.** Make an empty database, then:
   ```
   php artisan echoledger:backup-decrypt db-<date>.sql.gz.enc     # writes db-<date>.sql.gz
   gunzip < db-<date>.sql.gz | mysql <the new database>
   rm db-<date>.sql.gz db-<date>.sql.gz.enc
   ```
5. **The files.** Copy the bucket's `recordings/` folder into `web/storage/app/private/recordings/`, owned by the
   account the site runs as (rclone, as in the restore test, from the server).
6. **The connector keys.** Put `storage/oauth-private.key` and `oauth-public.key` back from the password manager,
   `chmod 600`. Without them, run `php artisan passport:keys` and everyone connects Claude or ChatGPT again.
7. **Start it.** `php artisan migrate --force` (only does something if the code is newer than the backup),
   `php artisan optimize`, `bash <folder>/check-php.sh --php <CLI PHP> --url https://<host>` in the app folder (copy the
   script there from the repository's `deploy/`), the cron entry (web/DEPLOY.md "Cron"), then `php artisan echoledger:preflight` and `php artisan echoledger:backup --check`.
8. **The app builds.** They are not in the backup: publish each platform's current build again from its release
   files (`php artisan echoledger:publish-release`, desktop/RELEASE.md), or the downloads page and app updates are
   empty.
9. **DNS.** Point the site's address to the new server: in Cloudflare → DNS once the domain is on Cloudflare
   (docs/runbooks/CLOUDFLARE.md), before that in hPanel → Domains → DNS.
10. **Check.** `/healthz` says ok; sign in; play one recording; open one project file; the desktop and phone apps
   connect. If the apps pin the server's certificate (Admin → Settings → Privacy & security → Certificate pins), the
   new server must serve the same key or a pinned backup key, or the apps cannot connect.
11. **What people deleted after the backup is back.** Erase the accounts that were erased since the backup again, first.
   There is no list of them outside the database yet: take them from the request emails and what the team remembers. Say
   in the message to people that deleted things may be back, and delete again what they ask for. Once the server keeps
   such a list itself and has a command that deletes these things again, run that command here instead.
12. **Tell people** what was lost, if anything, and what may be back: the template in docs/runbooks/INCIDENT.md.

## Bring back one thing

A recording erased by mistake after Trash's 7 days, within 30 days: its file is in the bucket under
`removed/<date>/recordings/`, and its details are in that night's database backup. Bringing back rows is careful
work: the server admin restores the backup into a scratch database (as in the restore test, with `--keep`) and copies only
those rows. **Never import a backup over the live database to bring back one thing.**

## Restore tests done

| Date | Backup | Database (gzipped) | Restore time | Result | By |
|---|---|---|---|---|---|
| | | | | | |
