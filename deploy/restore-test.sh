#!/usr/bin/env bash
# Proves a backup can be restored (docs/runbooks/BACKUP_RESTORE.md), on a Mac, on a copy: never on the server.
#
#   deploy/restore-test.sh --backup db-<date>.sql.gz.enc --web /path/to/checkout/web --keys ~/restore-keys.env \
#       [--files <copy of the bucket's folder>] [--sample 20] [--report <file>] [--keep]
#
#   --backup  the nightly database backup (db-YYYYmmdd-HHMMSS.sql.gz.enc, or an opened .sql.gz)
#   --web     the web/ folder of a checkout with vendor/ installed, best at the commit the server runs
#   --keys    a file only you can read (chmod 600) with the keys from the password manager, one per line:
#               BACKUP_ENCRYPTION_KEY=base64:...        needed for a .enc backup
#               APP_KEY=base64:...                      optional: checks it opens the stored API keys
#               ECHOLEDGER_RECORDINGS_KEY=...           optional: checks it opens the sampled recordings
#   --files   optional: a copy of the backup bucket's folder (the one holding recordings/, removed/ and deletions/)
#   --sample  how many stored recordings to check in --files (default 20)
#   --report  also write the result (numbers and times only) to this file
#   --keep    leave the throwaway database running at the end
#
# What it does: opens the backup with the app's own command, imports it into a throwaway MariaDB on a private socket
# (no network), proves artisan reads that copy, then checks it: the tables are there, how new the newest row is, the
# APP_KEY opens a stored API key, and a sample of recordings is in the file copy and opens with the recordings key
# (decrypted in memory only: nothing opened is written to disk). With --files it also counts what was deleted since the
# backup and is in the copy again (nothing is deleted here). It times each step: that is the restore time.
#
# Safety: every database setting is set here and none comes from the checkout's .env; it refuses a checkout with a
# cached config; the keys are passed only in the environment of the commands that need them, never printed or put on
# a command line; the opened dump lives in a private temporary folder that is deleted at the end, also on failure.
# Output holds counts, times and dates only, never names, emails or words.
set -euo pipefail

backup="" web="" keys="" files="" sample=20 report="" keep=0
while [ $# -gt 0 ]; do
  case "$1" in
    --backup) backup="$2"; shift 2 ;;
    --web) web="$2"; shift 2 ;;
    --keys) keys="$2"; shift 2 ;;
    --files) files="$2"; shift 2 ;;
    --sample) sample="$2"; shift 2 ;;
    --report) report="$2"; shift 2 ;;
    --keep) keep=1; shift ;;
    *) echo "Unknown option: $1" >&2; exit 2 ;;
  esac
done
[ -f "$backup" ] || { echo "No backup: --backup <db-....sql.gz.enc>" >&2; exit 2; }
[ -f "$web/artisan" ] && [ -f "$web/vendor/autoload.php" ] || { echo "No checkout: --web <checkout>/web (with artisan and vendor/)" >&2; exit 2; }
[ -f "$keys" ] || { echo "No keys file: --keys <file> (see the top of this script)" >&2; exit 2; }
[ -z "$files" ] || [ -d "$files" ] || { echo "No such folder: --files $files" >&2; exit 2; }
[[ "$sample" =~ ^[1-9][0-9]*$ ]] || { echo "--sample takes a whole number, 1 or more" >&2; exit 2; }
mode=$(stat -f %Lp "$keys" 2>/dev/null || stat -c %a "$keys")
if [ "$((8#$mode & 8#077))" != 0 ]; then
  echo "Refusing: others can read $keys. Run: chmod 600 \"$keys\"" >&2
  exit 2
fi
if [ -e "$web/bootstrap/cache/config.php" ]; then
  echo "Refusing: $web/bootstrap/cache/config.php exists, and Laravel would use the database it names." >&2
  exit 2
fi

# One value from the keys file, without running it as a script. Quotes around the value are taken off.
key() {
  local line
  line=$(grep -E "^[[:space:]]*$1=" "$keys" | tail -1 || true)
  line="${line#*=}"
  line="${line%\"}"; line="${line#\"}"; line="${line%\'}"; line="${line#\'}"
  printf '%s' "$line"
}
backup_key=$(key BACKUP_ENCRYPTION_KEY)
app_key=$(key APP_KEY)
recordings_key=$(key ECHOLEDGER_RECORDINGS_KEY)
case "$backup" in
  *.enc) [ -n "$backup_key" ] || { echo "The backup is encrypted: put BACKUP_ENCRYPTION_KEY in $keys" >&2; exit 2; } ;;
esac

bin=""
for dir in /opt/homebrew/opt/mariadb@11.8/bin /opt/homebrew/opt/mariadb/bin /usr/local/opt/mariadb/bin; do
  [ -x "$dir/mariadbd" ] && { bin="$dir"; break; }
done
[ -n "$bin" ] || { echo "MariaDB is not installed (brew install mariadb@11.8)" >&2; exit 2; }

work=$(mktemp -d "${TMPDIR:-/tmp}/el-restore.XXXXXX")
chmod 700 "$work"
# The socket in its own private folder with a short path (Unix sockets allow about 100 characters): nobody else can
# reach the database, not even in the moment before its root password is set.
sockdir=$(mktemp -d /tmp/elr.XXXXXX)
chmod 700 "$sockdir"
sock="$sockdir/s"
db=restored
password=$(openssl rand -hex 16)
root_password=$(openssl rand -hex 16)
marker=$(openssl rand -hex 12)
pid=""
result="FAILED"
lines=()

stop() {
  if [ "$keep" = 1 ] && [ -n "$pid" ]; then
    rm -f "$work/db.sql.gz"
    echo "Kept: $bin/mariadb --defaults-extra-file=$work/root.cnf $db   (stop: kill $pid; rm -rf $work $sockdir)"
    return
  fi
  # A database still starting ignores the stop signal: give it 20 s, then end it, so the clean-up never hangs.
  if [ -n "$pid" ] && kill "$pid" 2>/dev/null; then
    for _ in $(seq 1 40); do kill -0 "$pid" 2>/dev/null || break; sleep 0.5; done
    kill -9 "$pid" 2>/dev/null || true
    wait "$pid" 2>/dev/null || true
  fi
  rm -rf "$work" "$sockdir"
}
trap stop EXIT

step() { printf '\n== %s\n' "$*"; }
note() { echo "  $*"; lines+=("$*"); }
finish() {
  local verdict="$1"
  printf '\n== RESTORE TEST %s\n' "$verdict"
  if [ -n "$report" ]; then
    (umask 077
     { echo "Restore test $(date -u '+%Y-%m-%d %H:%M UTC'): $verdict"; echo "Backup: $(basename "$backup")"
       for l in ${lines[@]+"${lines[@]}"}; do echo "- $l"; done; } >"$report")
  fi
}
fail() { note "FAILED: $*"; finish FAILED >&2; exit 1; }
now() { date +%s; }
started=$(now)

# The app's settings for every artisan call: a throwaway database, nothing sent out, caches in the private folder.
export APP_ENV=restore-test APP_DEBUG=false APP_URL=https://restore-test.invalid \
  APP_CONFIG_CACHE="$work/config.php" APP_ROUTES_CACHE="$work/routes.php" APP_EVENTS_CACHE="$work/events.php" \
  DB_CONNECTION=mariadb DB_URL='' DB_HOST=localhost DB_PORT=3306 DB_SOCKET="$sock" DB_DATABASE="$db" DB_USERNAME=restore \
  DB_PASSWORD="$password" MYSQL_ATTR_SSL_CA='' DB_CHARSET=utf8mb4 DB_COLLATION=utf8mb4_unicode_ci \
  CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync MAIL_MAILER=array LOG_CHANNEL=null \
  BACKUP_S3_BUCKET='' BACKUP_DISK='' ERROR_ALERT_WEBHOOK_URL='' ERROR_ALERT_EMAIL='' HEALTHCHECK_PING_URL='' \
  ECHOLEDGER_DELETIONS_PATH="$work/deletions"
throwaway_app_key="base64:$(openssl rand -base64 32)"
# artisan with the keys it needs for one call only. Values set here win over the checkout's .env.
art() {
  (cd "$web" && APP_KEY="${use_app_key:-$throwaway_app_key}" BACKUP_ENCRYPTION_KEY="${use_backup_key:-}" \
    ECHOLEDGER_RECORDINGS_KEY="${use_recordings_key:-}" php "$@")
}

step "Opening $(basename "$backup")"
t=$(now)
if [[ "$backup" == *.enc ]]; then
  use_backup_key="$backup_key" art artisan echoledger:backup-decrypt "$backup" "$work/db.sql.gz" >"$work/decrypt.log" 2>&1 \
    || fail "the backup does not open with this BACKUP_ENCRYPTION_KEY ($(tail -1 "$work/decrypt.log"))"
else
  cp "$backup" "$work/db.sql.gz"
fi
gzip -t "$work/db.sql.gz" 2>/dev/null || fail "the opened backup is not a whole gzip file (cut short?)"
note "opened in $(( $(now) - t )) s: $(( $(wc -c <"$backup") / 1048576 )) MB encrypted, $(( $(wc -c <"$work/db.sql.gz") / 1048576 )) MB gzipped"

step "Throwaway MariaDB on a private socket (no network)"
"$bin/mariadb-install-db" --no-defaults --datadir="$work/data" --auth-root-authentication-method=normal --skip-test-db >"$work/install.log" 2>&1
# The dump is imported as an account with rights on the throwaway database only (no FILE, no SUPER): it cannot write a
# file, change the server's log files or settings, or put a table elsewhere. On top of that the server may touch files
# only in an empty private folder (--secure-file-priv) and follows no symbolic links.
mkdir -m 700 "$work/nofiles"
"$bin/mariadbd" --no-defaults --datadir="$work/data" --socket="$sock" --skip-networking --secure-file-priv="$work/nofiles" \
  --skip-symbolic-links \
  --log-error="$work/error.log" --max-allowed-packet=64M --innodb-buffer-pool-size=256M &
pid=$!
for _ in $(seq 1 240); do [ -S "$sock" ] && break; sleep 0.5; done   # up to 2 minutes on a busy Mac
[ -S "$sock" ] || fail "MariaDB did not start (see $work/error.log)"
# Passwords go in on standard input, never on a command line other users could see.
printf "ALTER USER 'root'@'localhost' IDENTIFIED BY '%s';\n" "$root_password" | "$bin/mariadb" --no-defaults -S "$sock" -u root
printf '[client]\nuser=root\npassword=%s\nsocket=%s\n' "$root_password" "$sock" >"$work/root.cnf"
chmod 600 "$work/root.cnf"
root() { "$bin/mariadb" --defaults-extra-file="$work/root.cnf" "$@"; }
printf '[client]\nuser=restore\npassword=%s\nsocket=%s\n' "$password" "$sock" >"$work/restore.cnf"
chmod 600 "$work/restore.cnf"
as_restore() { "$bin/mariadb" --defaults-extra-file="$work/restore.cnf" "$@"; }
printf "CREATE DATABASE %s CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'restore'@'localhost' IDENTIFIED BY '%s'; GRANT ALL ON %s.* TO 'restore'@'localhost';\n" "$db" "$password" "$db" | root

step "Importing"
t=$(now)
# As the restore account (above). --sandbox: SQL only, never the client's shell or file commands; --local-infile=0: no
# LOAD DATA LOCAL. Views, triggers and routines name the server's own account as DEFINER, which only SUPER may set: the
# clause is taken out, so they belong to the restore account. On an error only its code and line are shown: the rest of
# the message can quote the data.
# shellcheck disable=SC2016 # the backticks are SQL's quotes, not the shell's
gunzip -c "$work/db.sql.gz" | sed -E 's/DEFINER=`[^`]*`@`[^`]*`//g' \
  | as_restore --sandbox --local-infile=0 "$db" 2>"$work/import.log" \
  || fail "the import stopped ($(grep -oE 'ERROR( [0-9]+ \([^)]*\))? at line [0-9]+' "$work/import.log" | head -1))"
rm -f "$work/db.sql.gz"   # the opened copy is no longer needed
note "imported in $(( $(now) - t )) s"

step "Is artisan on the throwaway copy?"
root "$db" -e "CREATE TABLE _restore_marker (v varchar(32)); INSERT INTO _restore_marker VALUES ('$marker');"
# shellcheck disable=SC2016 # PHP code, not shell
seen=$(art -r '
  require "vendor/autoload.php";
  $app = require "bootstrap/app.php";
  $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
  try { echo Illuminate\Support\Facades\DB::table("_restore_marker")->value("v"); } catch (Throwable $e) { echo "nothing"; }
' 2>/dev/null || true)
root "$db" -e "DROP TABLE _restore_marker;"
[ "$seen" = "$marker" ] || fail "artisan does not reach the throwaway copy (it read '${seen:-nothing}')"
echo "  yes: it reads the value only the copy holds"

step "Checks"
t=$(now)
cat >"$work/checks.php" <<'PHP'
<?php
// Counts, dates and yes/no only: nothing a person wrote or said, no names, no emails.
declare(strict_types=1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Credential;
use App\Models\Recording;
use App\Models\Transcript;
use App\Models\User;
use App\Services\RecordingCipher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

$say = static function (string $key, int|string $value): void { echo $key, ' ', $value, PHP_EOL; };
$say('migrations', DB::table('migrations')->count());
$models = ['users' => User::class, 'recordings' => Recording::class, 'transcripts' => Transcript::class];
$newest = null;
foreach ($models as $name => $model) {
    $say($name, $model::query()->withoutGlobalScopes()->count());
    $max = $model::query()->withoutGlobalScopes()->max('created_at');
    $newest = $max !== null && ($newest === null || $max > $newest) ? $max : $newest;
}
$say('newest_row', $newest === null ? 'none' : Carbon::parse($newest, 'UTC')->format('Y-m-d H:i').' UTC');

if (getenv('RESTORE_CHECK_APP_KEY') === '1') {
    $sealed = DB::table((new Credential)->getTable())->whereNotNull('value')->value('value');
    if ($sealed === null) {
        $say('app_key', 'nothing to check (no stored API keys)');
    } else {
        try {
            Crypt::decryptString((string) $sealed);
            $say('app_key', 'ok');
        } catch (Throwable) {
            $say('app_key', 'FAIL');
        }
    }
}

$dir = (string) getenv('RESTORE_FILES_DIR');
if ($dir !== '') {
    $cipher = getenv('RESTORE_CHECK_RECORDINGS_KEY') === '1' ? RecordingCipher::fromConfig() : null;
    $rows = Recording::query()->withoutGlobalScopes()->whereNotNull('stored_path')->inRandomOrder()
        ->limit((int) getenv('RESTORE_SAMPLE'))->get(['id', 'stored_path', 'sha256']);
    $n = ['sampled' => $rows->count(), 'present' => 0, 'in_removed' => 0, 'missing' => 0, 'opened' => 0, 'unreadable' => 0, 'same_sha256' => 0];
    foreach ($rows as $row) {
        $path = $dir.'/recordings/'.$row->stored_path;
        if (! is_file($path)) {
            // Erased after the database was dumped: the backup moved it to removed/<date>/ (kept 30 days).
            $path = (glob($dir.'/removed/*/recordings/'.$row->stored_path) ?: [''])[0];
            $n[$path === '' ? 'missing' : 'in_removed']++;
            if ($path === '') {
                continue;
            }
        } else {
            $n['present']++;
        }
        if ($cipher !== null) {
            try {
                $digest = $cipher->digest($path, (string) $row->id);
                $n['opened']++;
                $n['same_sha256'] += strtolower((string) $row->sha256) === $digest['sha256'] ? 1 : 0;
            } catch (Throwable) {
                $n['unreadable']++;
            }
        }
    }
    foreach ($n as $key => $value) {
        $say('files_'.$key, $value);
    }
}
PHP
RESTORE_CHECK_APP_KEY=0; [ -z "$app_key" ] || RESTORE_CHECK_APP_KEY=1
RESTORE_CHECK_RECORDINGS_KEY=0; [ -z "$recordings_key" ] || RESTORE_CHECK_RECORDINGS_KEY=1
export RESTORE_CHECK_APP_KEY RESTORE_CHECK_RECORDINGS_KEY RESTORE_FILES_DIR="$files" RESTORE_SAMPLE="$sample"
use_app_key="$app_key" use_recordings_key="$recordings_key" art "$work/checks.php" >"$work/checks.txt" 2>"$work/checks.err" \
  || fail "the checks stopped ($(grep -oE 'Uncaught [A-Za-z\\]+' "$work/checks.err" | head -1); with --keep the details stay in $work/checks.err)"
val() { awk -v k="$1" '$1 == k { $1 = ""; sub(/^ /, ""); print; exit }' "$work/checks.txt"; }

[ "$(val migrations)" -gt 0 ] || fail "no migrations table rows: this is not an EchoLedger database"
[ "$(val users)" -gt 0 ] || fail "no users in the backup"
note "rows: $(val users) users, $(val recordings) recordings, $(val transcripts) transcripts, $(val migrations) migrations"
pending=$(art artisan migrate:status 2>/dev/null | grep -c Pending || true)
note "pending migrations for this checkout: $pending (0 when the checkout is the server's commit)"
note "newest row in the backup: $(val newest_row)"
taken=$(basename "$backup" | sed -nE 's/^db-([0-9]{8}-[0-9]{6}).*/\1/p')
if [ -n "$taken" ]; then
  at=$(date -j -u -f %Y%m%d-%H%M%S "$taken" +%s 2>/dev/null || date -u -d "${taken:0:8} ${taken:9:2}:${taken:11:2}:${taken:13:2}" +%s)
  note "backup taken: $(date -u -r "$at" '+%Y-%m-%d %H:%M UTC' 2>/dev/null || date -u -d "@$at" '+%Y-%m-%d %H:%M UTC'), $(( ($(now) - at) / 3600 )) hours ago"
fi
if [ -n "$app_key" ]; then
  [ "$(val app_key)" != FAIL ] || fail "APP_KEY does not open the stored API keys: it is not the key this server used"
  note "APP_KEY: $(val app_key)"
else
  note "APP_KEY: not checked (not in the keys file)"
fi
if [ -n "$files" ]; then
  note "recordings sampled: $(val files_sampled); in the copy $(val files_present), in removed/ $(val files_in_removed), missing $(val files_missing)"
  [ "$(val files_missing)" = 0 ] || fail "$(val files_missing) sampled recording(s) are not in the file copy"
  if [ -n "$recordings_key" ]; then
    note "recordings opened with the key: $(val files_opened), unreadable $(val files_unreadable), same SHA-256 as uploaded $(val files_same_sha256)"
    [ "$(val files_unreadable)" = 0 ] || fail "$(val files_unreadable) sampled recording(s) do not open with this ECHOLEDGER_RECORDINGS_KEY"
  else
    note "recordings key: not checked (ECHOLEDGER_RECORDINGS_KEY not in the keys file)"
  fi
else
  note "recordings: not checked (no --files)"
fi

# A backup of the app carries a mark (App\Services\Deletions\RestoredCopy): after a real restore the site stays closed until
# what was deleted since was deleted there too (docs/runbooks/BACKUP_RESTORE.md "After a restore"). Here it is only counted.
if [ "$(as_restore -N -B "$db" -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'restored_copy'")" = 0 ]; then
  note "deleted since the backup: this backup carries no mark, so a site restored from it is open at once (--no-mark in the runbook)"
elif [ "$pending" != 0 ]; then
  note "deleted since the backup: not counted, this checkout is newer than the backup"
elif [ -z "$files" ] || [ ! -d "$files/deletions" ]; then
  note "deleted since the backup: not counted (no --files with deletions/)"
else
  copy=$(cd "$files" && pwd)
  # The command looks for the stored files where a server has them.
  mkdir -p "$work/storage/app/private" "$work/storage/framework/views" "$work/storage/logs"
  ln -s "$copy/recordings" "$work/storage/app/private/recordings"
  use_backup_key="$backup_key" LARAVEL_STORAGE_PATH="$work/storage" art artisan echoledger:after-restore --list "$copy/deletions" >"$work/deletions.txt" 2>&1 \
    || fail "a site restored from this backup would not open: $(grep -vE '^ *$|^  |^This copy was made|^The newest day|^Deleted, ended|^Nothing that was' "$work/deletions.txt" | tr '\n' ' ' | cut -c1-600)"
  counted=$(sed -nE 's/^  ([^:]+: [0-9]+).*/\1/p' "$work/deletions.txt" | paste -sd, - | sed 's/,/, /g')
  note "deleted since the backup, and in it again until the list is applied: ${counted:-nothing}"
fi
note "checks in $(( $(now) - t )) s; whole restore test $(( $(now) - started )) s"
result="PASSED"
finish "$result"
