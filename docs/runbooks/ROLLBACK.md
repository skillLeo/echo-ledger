# Rolling back a deploy

How to put the web server and the Call Assistant relay back on the release they ran before. Read it before every
deploy, and have the backup folder's name in front of you. docs/runbooks/LAUNCH_DAY.md says when each step stops;
this page says what each deploy keeps and how to go back.

- **Owner** marks what only the owner decides: restoring the database (it loses what people saved since), and telling
  users. Everything else is done by the deployer.
- Placeholders: `<server>` (the console and website), `<relay host>`, `<app folder>` (the web's folder on the
  hosting), `<CLI PHP>` (the PHP the hosting's command line runs the site with), `<backup folder>` (this deploy's,
  below), `<previous commit>` (the relay release that ran before).
- Real host names, account names, folder names and addresses go in the deploy's own notes, never in this repository.

## When to roll back

Decide within the first hour after the switch. Roll back when one of these is true and the cause is not fixed in
minutes:

| Part | Sign |
|---|---|
| Web | A migration failed (the site stays down until it is fixed or rolled back). |
| Web | The new files' checksums do not match the release (the site stays down). |
| Web | `php artisan echoledger:preflight` is not "Ready" after two runs, 2 minutes apart. |
| Web | Starting a session from an app (the token mint) fails, or the relay's journal never shows `attached`. |
| Web | The post-deploy check has `MISS` lines it did not have before the deploy, or pages answer 500. |
| Web | `storage/logs/laravel.log` gains `ERROR` lines quickly (count them before the switch, then compare). |
| Relay | The journal shows `startup_failed`, or no `listening` line, or `/healthz` reports a different contract than the release's. |
| Relay | Live sessions fail to attach or answer, and the release is the only change. |

**Do not roll back for:**
- **A feature behind a flag.** Turn the flag off in Admin › Interface flags (LAUNCH_DAY step 4). The apps pick it up
  the next time they read their settings.
- **The apps.** The updater never installs an older version: the way back is a fixed build with a higher version
  (LAUNCH_DAY step 3).
- **A `MISS` that was there before the deploy.** Compare with the check's output from before the switch.

## What every deploy keeps

Nothing changes on a server until these exist.

### Web: one backup folder per deploy

Made by the switch script on the hosting, outside the web root, readable only by the hosting account (`chmod 700`):

| In `<backup folder>` | What it is |
|---|---|
| `files-before.tgz` | Every file the release changes or deletes, as it was before. |
| `env.backup` | The `.env` before the switch (`chmod 600`). |
| `base.sha` | The checksums of the files the release expects to find. The switch stops if one differs. |
| `added.txt`, `deleted.txt`, `new.sha` | The files the release adds and deletes, and the new files' checksums. |
| `vendor/`, `build/` | The previous `vendor/` and `public/build/`. They are moved here at the switch, not copied, so going back is a move. |
| `db-at-down.sql.gz` | A database dump taken right after `artisan down`, before any migration. Check it with `gzip -t`. |
| `migrate.log` | What the migrations printed. |

Also kept: the dump taken for the migration rehearsal before the deploy (deploy/rehearse-migrations.sh), and the
nightly backups (docs/runbooks/BACKUP_RESTORE.md).

Write the rollback script before the switch, next to the switch script, and keep both with the deploy's notes.

### Relay: the previous release stays installed

- Every release stays in `/opt/assist-relay/releases/<commit>`, so the previous binary is still there.
- Before the switch, note what runs now: `readlink /opt/assist-relay/current` (the commit), and the contract and pack
  that `/healthz` and the journal's `listening` line report.
- Copy into a dated folder on the relay host, readable by root only: `/etc/assist-relay` (`relay.env` and any
  `RELAY_CONFIG` file), the systemd unit, the credential store entries, the nginx site and the `current` link's target.

## The order: the web first, then the relay

When a deploy changed both, roll the web back first and check it, then the relay. A newer web server can send what an
older relay refuses: services/assist-relay/DEPLOY.md, "Answer controls (contract 1.9.0-s)", has the one rollback you
must never do. When a deploy changed only the relay, roll back only the relay, never to a release older than the one
the live web server needs.

Before either, read the release's own notes in web/DEPLOY.md and services/assist-relay/DEPLOY.md for anything to
undo first. Some releases write data the older code cannot read; their notes give the command that changes it back
(for example, preps saved in the natural style before going back past contract 1.9.0-s).

## Web rollback

On the hosting, in `<app folder>`. The rollback script does steps 1 to 7 in one run; this is what it does, so it can
also be done by hand.

1. **Maintenance on.** `<CLI PHP> artisan down --retry=15`.
2. **Wait for the queue workers.** Workers the cron started before `down` run for up to 55 seconds. Wait until none
   is left before code changes under them:
   ```
   pgrep -u "$(id -u)" -f "artisan queue:work"
   ```
   In a script that runs with `set -o pipefail`, count them as `(pgrep -u "$(id -u)" -f "artisan queue:work" || true) | wc -l`:
   a bare `pgrep | wc -l` fails when no worker runs, and the script stops there.
3. **Undo the release's migrations, with the new code still in place.** Their `down()` steps are in the new code.
   `<CLI PHP> artisan migrate:status` lists them; count the ones the release added that say `Ran`, then:
   ```
   <CLI PHP> artisan migrate:rollback --step=<that count> --force
   ```
   Every deploy's migrations are rehearsed up, down and up again on a copy of production first
   (deploy/rehearse-migrations.sh), so this is the tested way. If a migration failed halfway, roll back only the ones
   that ran. If that count is 0, skip this step: `--step=0` does not mean none, it undoes the release before. Some
   older migrations cannot be undone on this database: for a rollback that far, restore the database instead (below).
4. **Put the files back.**
   ```
   while IFS= read -r f; do [ -n "$f" ] && rm -f "$f"; done < <backup folder>/added.txt
   tar xzf <backup folder>/files-before.tgz
   rm -rf vendor && mv <backup folder>/vendor vendor
   rm -rf public/build && mv <backup folder>/build public/build
   cp <backup folder>/env.backup .env
   ```
   `public/.htaccess` and `storage/` are never part of a release, so they need nothing.
5. **Rebuild the caches.** `<CLI PHP> artisan package:discover`, then `optimize:clear`, `optimize` and
   `filament:optimize`.
6. **Check before `up`.**
   - `sha256sum -c <backup folder>/base.sha --quiet` prints nothing, or only files the site never runs (documents,
     scripts).
   - `<CLI PHP> artisan migrate:status`: nothing `Pending`, and the last `Ran` migration is the one before the release.
7. **Maintenance off.** `<CLI PHP> artisan up`.
8. **Check after.**
   - Wait 2 minutes (`optimize:clear` empties the cache that holds the scheduler's and the workers' heartbeats), then
     `<CLI PHP> artisan echoledger:preflight` until it says "Ready".
   - In the app folder: `bash <release folder>/check-php.sh --php <CLI PHP> --url https://<server>` (from the repository's
     `deploy/`, copied with the release).
   - The post-deploy check: `node deploy/smoke/post-deploy.mjs --web https://<server> --relay https://<relay host>`,
     with the same lines as before the deploy.
   - No new `ERROR` lines in `storage/logs/laravel.log`, and one session started from an app shows `attached` in the
     relay's journal.

**What stays and what goes.** Rolling back the code and the migrations keeps everything people saved, except what was
only in the tables and columns those migrations add: their `down()` drops them. Each release's notes in web/DEPLOY.md
say what that is.

### Restoring the database (**Owner** decides)

Only when the migrations cannot be undone or the data is damaged. It loses everything saved since `artisan down`
(sign-ups, recordings' details, payments).

1. Keep the site down, and put the old code back first (steps 1, 2, 4 and 5 above).
2. Check the dump: `gzip -t <backup folder>/db-at-down.sql.gz` prints nothing.
3. Empty the site's database, then import the dump. Emptying it first also removes the tables the release added,
   which the dump does not know:
   ```
   <CLI PHP> artisan db:wipe --force
   gunzip < <backup folder>/db-at-down.sql.gz | mysql -u <database user> -p <the site's database>
   ```
   `-p` asks for the password: type it there, never on the command line. The values are the `DB_*` lines of `.env`.
4. Then step 6 (`migrate:status` shows nothing `Pending`).
5. **What was deleted since `artisan down`** is in this dump again. While the site is still down:
   ```
   <CLI PHP> artisan echoledger:after-restore --no-mark --backup-time "<time of artisan down, in UTC: 2026-12-25 02:00>"
   ```
   says what it is, and the same with `--apply` deletes it again and signs everyone out. Its answers are explained in
   docs/runbooks/BACKUP_RESTORE.md, "After a restore". If the older code has no such command, write the time down and do
   this step at the next deploy that has it, while the site is down.
6. Then step 7 and step 8.

Never import over the database while the site is up. The nightly backups are encrypted, close the site themselves and
restore differently: docs/runbooks/BACKUP_RESTORE.md.

## Relay rollback

On `<relay host>`, as the server admin. services/assist-relay/DEPLOY.md §10 has the same commands.

1. **If the release changed the phone's view, turn `ca_phone_view` off first** (Admin › Interface flags), and turn it
   on again once the relay is forward again.
2. **Switch back and restart.**
   ```
   ls -t /opt/assist-relay/releases                                  # newest first
   sudo ln -sfn /opt/assist-relay/releases/<previous commit> /opt/assist-relay/current
   sudo systemctl restart assist-relay
   ```
   If `relay.env` or the `RELAY_CONFIG` file changed with the release, put the copies from the dated folder back
   before the restart.
3. **Check.**
   - `curl -fsS http://127.0.0.1:8787/healthz` on the host, and `curl -fsS https://<relay host>/healthz` from outside:
     both report the previous release's contract.
   - `journalctl -u assist-relay -n 20 -o cat`: `listening` with the previous release's pack, then
     `providers_fetched`, and no `startup_failed`. A release that exits with code 2 (a settings error) is not restarted
     by systemd: `systemctl status assist-relay` and the `startup_failed` line say which setting is wrong.
   - A practice session from an app shows `attached`.

A restart, forward or back, closes every live connection. The apps reconnect with their token and their sessions
start fresh. When the problem allows it, restart in a quiet moment.

## After a rollback

- Write down what failed, what was rolled back and the time, in the deploy's notes.
- If people noticed, follow docs/runbooks/INCIDENT.md (status page, and the user notice if data was affected).
- Keep `<backup folder>` and the relay's dated folder until a fixed release is live and has run for a day.
- The fix goes out as a new deploy with the same gates: CI green on the exact commit, the migrations rehearsed, a new
  backup folder.
