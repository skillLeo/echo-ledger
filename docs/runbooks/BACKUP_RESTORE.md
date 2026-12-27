# Backup and restore

What is backed up, how much could be lost, how long a restore takes, and the exact steps to restore. The nightly
backup itself is described in docs/ADMIN_GUIDE.md §7c; this page is for the day it is needed.

## What is backed up

| What | Where | How often | Kept |
|---|---|---|---|
| **Database** (accounts, recordings' details, transcripts, notes, settings), gzipped and encrypted with `BACKUP_ENCRYPTION_KEY` | on the server (`storage/app/backups/db/`) **and** in the off-site bucket (`db/`) | every night, 02:00 PKT (`echoledger:backup`) | 7 on the server, 30 days off-site |
| **The list of deletions**: what was deleted, ended or taken back, each as a kind, an internal number and a time, never a name or a word of what it held | on the server (`storage/app/private/deletions/`, a file a day) **and** in the off-site bucket (`deletions/`), there encrypted with `BACKUP_ENCRYPTION_KEY` | within a minute of each deletion (`echoledger:send-deletions`, from the cron) | 60 days, and never shorter than the oldest database backup |
| **Stored files**: recordings, screens, project files, payment receipts, profile pictures, the Call Assistant's saved documents (`assist-library/`) and prep files (`assist-prep/`), the files a request message keeps itself (`request-held/`), once it is sent, and the files somebody added to their answer on a page after a call (`page-files/`), once that is sent. They are encrypted already with the recordings key and are copied as they are | off-site bucket (`recordings/`); a file erased on the server moves to `removed/<date>/` | every night, only new or changed files | while they exist, then 30 days |
| **The whole hosting account** (Hostinger's own backups) | Hostinger | daily (Business plan and higher), weekly on smaller plans | 7 days (daily), 7 weeks (weekly) |
| **The keys**: `APP_KEY`, `ECHOLEDGER_RECORDINGS_KEY`, `BACKUP_ENCRYPTION_KEY`, and the connector's `storage/oauth-private.key` and `oauth-public.key` | the owner's password manager | once, and whenever one changes | always |
| **Relay server settings** | the relay VPS (`/var/backups/echoledger-relay/`); a copy on the Mac when the server admin runs `deploy/vps/pull-backup.sh` by hand (once a week) | every day on the VPS | 14 on the VPS, 30 on the Mac |

Not backed up, on purpose: upload parts still arriving (plaintext until the file is whole; the apps send them again),
account exports (made again on request), temporary files, the cache, sign-in sessions (people sign in again), logs, and
the published app builds (`storage/app/downloads/`: they are published again from the release files after a full
restore).

**Without the keys a backup is useless.** The database copy and the list of deletions open only with
`BACKUP_ENCRYPTION_KEY`; the stored API keys in the database open only with `APP_KEY`; the recordings open only with
`ECHOLEDGER_RECORDINGS_KEY`. These three never go to the
bucket. Keep them in the password manager, and check them with the restore test below.

## How much data could be lost

| What happens | What is lost at most |
|---|---|
| The hosting account or server is lost | Everything since the last nightly run: **up to 24 hours** of changes, including recordings uploaded in that time: the apps do not send a finished upload again. Everyone signs in again. What people deleted in that time stays deleted ("After a restore" below). |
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
   `read -s` takes the key and the secret without showing them or keeping them in the shell history. The list of
   deletions (`deletions/`) comes with it.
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
   and, with `--files`, 20 recordings are in the copy and open with the recordings key (in memory only). With `--files`
   it also counts what was deleted since this backup and is in it again; nothing is deleted. It ends with
   **RESTORE TEST PASSED** or **RESTORE TEST FAILED** and the reason.
6. **Clean up:** `git worktree remove ~/restore-test/code && rm -rf ~/restore-test`. The report holds numbers only.
7. Write the date, the size and the times in the table at the end of this page.

If it fails on a key, the key in the password manager is not the one the server uses: fix that first, it is the
most urgent thing on this page.

`deploy/tests/test-restore.sh` tests the script itself on a made-up backup, and `deploy/tests/test-after-restore.sh` a
whole restore: a small site and its backup, deletions after it, the site lost and made again, and what was deleted stays
deleted (both need MariaDB, PHP and `web/vendor`; nothing outside this Mac is used).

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
   From the first line of the import on the site is closed (every page and app call answers 503) until step 7.
5. **The files.** Copy the bucket's `recordings/` folder into `web/storage/app/private/recordings/`, owned by the
   account the site runs as (rclone, as in the restore test, from the server). Wait until the copy is complete: a file
   of a deleted recording that arrives after step 7 would stay.
6. **The connector keys.** Put `storage/oauth-private.key` and `oauth-public.key` back from the password manager,
   `chmod 600`. Without them, run `php artisan passport:keys` and everyone connects Claude or ChatGPT again.
7. **What was deleted since the backup.** `php artisan migrate --force` (only does something if the code is newer than
   the backup), then `php artisan echoledger:after-restore`, which says what came back, and with `--apply` deletes it
   again and opens the site. "After a restore" below has every answer it can give. Then `php artisan echoledger:backup`.
8. **Start it.** `php artisan optimize`, `bash <folder>/check-php.sh --php <CLI PHP> --url https://<host>` in the app
   folder (copy the script there from the repository's `deploy/`), the cron entry (web/DEPLOY.md "Cron"), then
   `php artisan echoledger:preflight` and `php artisan echoledger:backup --check`.
9. **The app builds.** They are not in the backup: publish each platform's current build again from its release
   files (`php artisan echoledger:publish-release`, desktop/RELEASE.md), or the downloads page and app updates are
   empty.
10. **DNS.** Point the site's address to the new server: in Cloudflare → DNS once the domain is on Cloudflare
   (docs/runbooks/CLOUDFLARE.md), before that in hPanel → Domains → DNS.
11. **Check.** `/healthz` says ok; sign in; play one recording; open one project file; the desktop and phone apps
   connect. If the apps pin the server's certificate (Admin → Settings → Privacy & security → Certificate pins), the
   new server must serve the same key or a pinned backup key, or the apps cannot connect.
12. **Tell people** what was lost, if anything, that they sign in again, and that whoever changed the password since the
   backup uses "Forgot password?": the template in docs/runbooks/INCIDENT.md.

## After a restore

A backup holds the site as it was when it was made. What people deleted, ended or took back since is done again before
anyone gets in: a site whose database came out of a backup is closed (every page and app call answers 503, as after
`php artisan down`), nothing runs from the cron and no email goes out. It closes itself with the first line of the
import, and `php artisan up` does not open it. These commands do, in the app folder:

1. **Before:** the stored files are back (step 5 above) and `php artisan migrate --force` has run.
2. **Look:** `php artisan echoledger:after-restore`. It reads the list of deletions from the bucket and from this server
   and says what is in the database again, in counts and internal numbers. It changes nothing.
3. **Apply:** `php artisan echoledger:after-restore --apply` (it asks first). It deletes these again the way the app does,
   switches links off, takes back access and old passwords, signs everyone out, empties the old queue and opens the site.
   Nobody gets an email about it. If it stops on the way, run it again: it goes on where it was.
4. **A new backup:** `php artisan echoledger:backup`, so the next restore starts from here.

Without the bucket, download its `deletions/` folder and add `--list <that folder>`. A folder copied from an old server's
disk (`storage/app/private/deletions/`) needs `--unsealed` too, because the files there are not encrypted. Never use
`--unsealed` for files from the bucket: anything in there that is not encrypted was not written by the server.

| It says | What to do |
|---|---|
| The import of this backup stopped before its end | Empty the database (`php artisan db:wipe --force`), import the file again and read what `mysql` says. The site stays closed. |
| The database is older than the app | `php artisan migrate --force`, then run it again. |
| This database server has another time zone | Rows are told apart by when they were made, so the times must read the same. Give the new database server the old one's time zone, then run it again. |
| No list of deletions was found, there is none in the bucket, or its off-site copy could not be read | The `BACKUP_*` lines in `.env` must be those of the server that was lost, `BACKUP_PREFIX` too: `php artisan echoledger:backup --check` says what is wrong with them. |
| … was not used: it is not sealed | A file in the bucket that the server did not write. Find out who can write to the bucket (docs/runbooks/INCIDENT.md, "Changing keys"), take the file away, run it again. |
| … was not used, for another reason | It was encrypted with another key, or it is damaged. The key in `.env` must be the one the lost server used last. |
| The newest day of the list is older than the day the server was lost | What was deleted after that day did not reach the bucket. If the old server's disk can still be read, take its list from there (`--list` and `--unsealed`, above). |
| The list has no file for some days | The server writes a file every day, also when nothing was deleted. If it was off that day, nothing was deleted: go on with `--incomplete`. On a new server that has no file for the day before the backup, the lost server's list did not get here: see the line about the bucket. (A backup from the first day the app kept this list has none for the day before: `--incomplete`.) |
| Lines of a kind this version of the app does not know | A newer version wrote them. Put that version's code on the server, `migrate --force`, run it again. |
| Stored recordings are not on this server | The files of step 5 are not complete yet. When it is one of many, it was lost before: the command says so and goes on. |
| These could not be done | The site stays closed. The log says why; put it right and run it again. |
| These accounts stay closed until you know whose they are | "Accounts that stay closed", below. The site is open for everyone else. |
| Nobody can use the admin panel now | The owner's own account is one of those: confirm it. Otherwise `php artisan echoledger:make-admin`. |

`--incomplete` goes on although the list has gaps. Use it only when you know what is behind the gap.

### Accounts that stay closed

Someone whose email address or two-step sign-in was changed after the backup has the old one again, and the list does not
say what the new one was. The old address may be someone else's by now. So nobody can sign in to that account (staff
neither), no email goes to its old address, and **Restore** in the admin panel refuses, until you know whose it is.

1. `php artisan echoledger:confirm-account` lists them by number, with what was changed and when (Admin → Customers shows
   an account's number in its page's address). Their owners will write to support, because they can't sign in: the site
   says "This account is suspended".
2. **Be sure who writes.** Email address changed: the code for it went to the new address in the hour before, so the
   email provider's log of sent mail shows which address is the owner's. Two-step sign-in changed: the message comes
   from the account's own address, and the writer knows what is in the account (since when it is there, what a recording
   is called). Not sure: leave it closed and ask more.
3. `php artisan echoledger:confirm-account <number> --email=<the owner's address now>`; without `--email` when only the
   two-step sign-in was changed. It asks, then opens the account: the old password ends, the owner gets a link to choose
   a new one, and a two-step sign-in that was changed is off, to be set up again.
4. "Account number … has that address": the owner signed up again with it after the restore. Delete that new account
   first (Admin → Customers), or give another address of the owner's, who can change it later.

### A copy without a mark

The hosting's own backups, and a dump made by hand, do not close the site by themselves. Close it first:
```
php artisan down
# import the copy
php artisan migrate --force
php artisan echoledger:after-restore --no-mark --backup-time "2026-12-25 02:00"           # when the copy was made, in UTC
php artisan echoledger:after-restore --no-mark --backup-time "2026-12-25 02:00" --apply
php artisan up
```
Nobody knows when it was made: leave `--backup-time` out, and the whole list counts. That is safe: only what the list
names is touched, never something made since. A few things that were taken away and given again before the copy was made
end once more: a Google sign-in, an own key, staff access, access for support. Link, enter or give them again.

### Look at these by hand

The list knows what was deleted, ended or taken back, not what was changed. After a restore these are as they were at
the time of the backup:
- Admin → Settings (prices and limits too), Admin → Interface flags, Admin → API Credentials: a provider key that was
  replaced since is the old one again;
- recordings' words, titles, labels and projects that people changed since;
- who turned emails off, and which workspace someone had open;
- in a project's memory, what people said about a fact since ("Right", a corrected number). An agreement sent since is not
  in the copy, and neither is a new version of one: its client's link opens nothing, so its person sends it again;
- a client's answer to an agreement, given since: the agreement stands as "sent" again and its link asks once more. A missing
  yes is not a no.

What was deleted in the last minute or two before the server was lost may not have reached the bucket. If people ask,
delete it again.

## Bring back one thing

A recording erased by mistake after Trash's 7 days, within 30 days: its file is in the bucket under
`removed/<date>/recordings/`, and its details are in that night's database backup. Bringing back rows is careful
work: the server admin restores the backup into a scratch database (as in the restore test, with `--keep`) and copies only
those rows. **Never import a backup over the live database to bring back one thing.**

Afterwards, on the running site: `php artisan echoledger:after-restore --brought-back`. It shows what is on the list of
deletions and in the database all the same, asks, and notes that it was brought back on purpose, so a later restore
keeps it.

## Restore tests done

| Date | Backup | Database (gzipped) | Restore time | Result | By |
|---|---|---|---|---|---|
| | | | | | |
