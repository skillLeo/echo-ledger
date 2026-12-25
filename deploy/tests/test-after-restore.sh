#!/usr/bin/env bash
# Tests a full restore from an older backup (docs/runbooks/BACKUP_RESTORE.md), on this Mac alone: a small site on a
# throwaway MariaDB with a backup, a list of deletions and a folder in place of the bucket. Then the site is lost, and a
# second one is made from that folder. What went after the backup (an account, a project, a link, a membership) must be gone
# there too before the site opens, everyone else's things must be there, and an import that broke off must stay closed.
#
# Needs MariaDB (brew install mariadb@11.8), PHP and web/vendor with the development packages (it makes its people as the web
# tests do). About two minutes. It never uses another database than its own, and no network.
#
#   deploy/tests/test-after-restore.sh [<checkout>/web]      (default: this checkout's web/)
set -euo pipefail

deploy=$(cd "$(dirname "$0")/.." && pwd)
web=$(cd "${1:-$deploy/../web}" && pwd)
[ -f "$web/vendor/autoload.php" ] || { echo "No packages: composer install in $web" >&2; exit 2; }
[ ! -e "$web/bootstrap/cache/config.php" ] || { echo "Refusing: $web/bootstrap/cache/config.php exists, and Laravel would use the database it names." >&2; exit 2; }
bin=""
for dir in /opt/homebrew/opt/mariadb@11.8/bin /opt/homebrew/opt/mariadb/bin /usr/local/opt/mariadb/bin; do
  [ -x "$dir/mariadbd" ] && { bin="$dir"; break; }
done
[ -n "$bin" ] || { echo "MariaDB is not installed (brew install mariadb@11.8)" >&2; exit 2; }

t=$(mktemp -d "${TMPDIR:-/tmp}/el-after-restore.XXXXXX")
sockdir=$(mktemp -d /tmp/elr.XXXXXX)   # a short path: Unix sockets allow about 100 characters
chmod 700 "$t" "$sockdir"
pid=""
stop() {
  [ -n "$pid" ] && kill -9 "$pid" 2>/dev/null && wait "$pid" 2>/dev/null || true
  rm -rf "$t" "$sockdir"
}
trap stop EXIT

failures=0
says() { # label text file
  if grep -qF -- "$2" "$3"; then echo "ok: $1"; else echo "FAIL: $1 (no \"$2\")"; sed 's/^/    /' "$3"; failures=$((failures + 1)); fi
}
sees() { # what is true of the restored site, one or more (look.php)
  local what
  on restored "$t/look.php" >"$t/seen.txt" 2>&1 || true
  for what in "$@"; do says "$what" "yes: $what" "$t/seen.txt"; done
}
fill() { # a PHP file that changes the site and prints as JSON whom and what (its exit code does not say that it stopped)
  on site "$t/$1" >"$t/people.new" 2>&1 || true
  grep -q '^{' "$t/people.new" || { echo "$1 stopped:"; head -20 "$t/people.new"; exit 1; }
  mv "$t/people.new" "$t/people.json"
}

echo "== A throwaway MariaDB on a private socket"
"$bin/mariadb-install-db" --no-defaults --datadir="$t/data" --auth-root-authentication-method=normal --skip-test-db >"$t/install.log" 2>&1
"$bin/mariadbd" --no-defaults --datadir="$t/data" --socket="$sockdir/s" --skip-networking --log-error="$t/error.log" \
  --max-allowed-packet=64M --innodb-flush-log-at-trx-commit=0 --innodb-doublewrite=0 &
pid=$!
for _ in $(seq 1 240); do [ -S "$sockdir/s" ] && break; sleep 0.5; done
[ -S "$sockdir/s" ] || { echo "MariaDB did not start:"; tail -5 "$t/error.log"; exit 1; }
root() { "$bin/mariadb" --no-defaults -S "$sockdir/s" -u root "$@"; }
root -e "CREATE DATABASE site CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; CREATE DATABASE restored CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
  CREATE USER 'el'@'localhost' IDENTIFIED BY 'el'; GRANT ALL ON site.* TO 'el'@'localhost'; GRANT ALL ON restored.* TO 'el'@'localhost';"

# Two servers: each with its own database and storage folder. The bucket is one folder that both reach.
mkdir -p "$t/bucket"
for server in site restored; do
  mkdir -p "$t/$server/app/private" "$t/$server/framework/views" "$t/$server/framework/cache" "$t/$server/logs"
  ln -s "$t/bucket" "$t/$server/app/public"
done
backup_key="base64:$(openssl rand -base64 32)"
app_key="base64:$(openssl rand -base64 32)"
recordings_key=$(openssl rand -base64 32)
export APP_ENV=restore-test APP_DEBUG=false APP_URL=https://restore-test.invalid APP_KEY="$app_key" \
  APP_CONFIG_CACHE="$t/config.php" APP_ROUTES_CACHE="$t/routes.php" APP_EVENTS_CACHE="$t/events.php" \
  DB_CONNECTION=mariadb DB_URL='' DB_HOST=localhost DB_PORT=3306 DB_SOCKET="$sockdir/s" DB_USERNAME=el DB_PASSWORD=el \
  MYSQL_ATTR_SSL_CA='' DB_CHARSET=utf8mb4 DB_COLLATION=utf8mb4_unicode_ci BACKUP_MYSQLDUMP="$bin/mariadb-dump" \
  BACKUP_ENCRYPTION_KEY="$backup_key" ECHOLEDGER_RECORDINGS_KEY="$recordings_key" BACKUP_DISK=public BACKUP_S3_BUCKET='' BACKUP_PREFIX='' \
  BACKUP_LOCAL_PATH='' BACKUP_STATUS_FILE='' ECHOLEDGER_DELETIONS_PATH='' RECORDINGS_DRIVER=local \
  CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync MAIL_MAILER=array LOG_CHANNEL=null \
  ERROR_ALERT_WEBHOOK_URL='' ERROR_ALERT_EMAIL='' HEALTHCHECK_PING_URL=''
on() { # server php-arguments...
  local server="$1"; shift
  (cd "$web" && DB_DATABASE="$server" LARAVEL_STORAGE_PATH="$t/$server" php "$@")
}

cat >"$t/app.php" <<'PHP'
<?php
// The app with nothing of the web tests but the helper that makes people and recordings.
declare(strict_types=1);
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
PHP
cat >"$t/people.php" <<'PHP'
<?php
require __DIR__.'/app.php';
use App\Enums\WorkspaceRole;
use App\Models\Workspace;
use App\Services\Deletions\DeletionList;
use App\Services\ShareLinks;
use App\Services\Workspaces\Workspaces;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

// The site ran yesterday too, so its list has that day.
app(DeletionList::class)->merge(gmdate('Ymd', time() - 86400), '');
[$ada, $ben, $cara] = [Fx::user(['name' => 'Ada Leaver']), Fx::user(['name' => 'Ben Stayer']), Fx::user(['name' => 'Cara Mate'])];
$calls = [];
foreach (['ada' => $ada, 'ben' => $ben] as $name => $person) {
    $calls[$name] = Fx::session($person, null, ['title' => $name.' call', 'client_id' => Fx::client($person, $name.' kept project')->id]);
    Fx::readyRecording($calls[$name], $name.' audio');
}
$gone = Fx::client($ben, 'Project that goes');
$link = app(ShareLinks::class)->create($calls['ben'], 7 * 86400, null, false, null)['link'];
$team = Workspace::query()->findOrFail($ben->current_workspace_id);
app(Workspaces::class)->addMember($team, $cara, WorkspaceRole::Member);
echo json_encode(['ada' => $ada->id, 'ben' => $ben->id, 'cara' => $cara->id, 'call' => $calls['ben']->id, 'project' => $gone->id, 'link' => $link->id, 'team' => $team->id]);
PHP
cat >"$t/after.php" <<'PHP'
<?php
// What happens on the site after the backup. Someone new comes and goes too: their number is given out again later.
require __DIR__.'/app.php';
use App\Models\Client;
use App\Models\ShareLink;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Accounts\AccountEraser;
use App\Services\Projects\ProjectTree;
use App\Services\ShareLinks;
use App\Services\Workspaces\Workspaces;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

$was = json_decode(file_get_contents(__DIR__.'/people.json'), true);
$dora = Fx::user(['name' => 'Dora Short']);
app(AccountEraser::class)->erase($dora);
app(AccountEraser::class)->erase(User::query()->findOrFail($was['ada']));
app(ProjectTree::class)->delete(Client::acrossPeople()->findOrFail($was['project']));
app(ShareLinks::class)->revoke(ShareLink::query()->findOrFail($was['link']));
app(Workspaces::class)->removeMember(Workspace::query()->findOrFail($was['team']), User::query()->findOrFail($was['cara']));
echo json_encode($was + ['dora' => $dora->id]);
PHP
cat >"$t/look.php" <<'PHP'
<?php
// What is true of the restored site, a line each: "yes: closed". With `new`, someone signs up first.
require __DIR__.'/app.php';
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Recording;
use App\Models\ShareLink;
use App\Models\User;
use App\Models\WorkspaceMember;
use App\Services\RecordingCipher;
use Illuminate\Http\Request;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

$was = json_decode(file_get_contents(__DIR__.'/people.json'), true);
if (($argv[1] ?? '') === 'new') {
    Fx::user(['name' => 'Eve New']);
}
$disk = Illuminate\Support\Facades\Storage::disk('recordings');
$status = static fn (string $uri): int => app(Illuminate\Contracts\Http\Kernel::class)->handle(Request::create(config('app.url').$uri, server: ['HTTP_ACCEPT' => 'application/json']))->getStatusCode();
$there = [
    'closed' => static fn (): bool => $status('/privacy') === 503 && $status('/api/config') === 503,
    'open' => static fn (): bool => $status('/privacy') === 200 && $status('/api/config') === 401,
    'everything is back' => static fn (): bool => User::query()->whereKey([$was['ada'], $was['ben'], $was['cara']])->count() === 3 && count($disk->allFiles('files')) === 2,
    'the account is gone' => static fn (): bool => ! User::query()->whereKey($was['ada'])->exists() && ! CaptureSession::acrossPeople()->withTrashed()->where('user_id', $was['ada'])->exists() && count($disk->allFiles('files')) === 1,
    'the project is gone' => static fn (): bool => ! Client::acrossPeople()->whereKey($was['project'])->exists() && Client::acrossPeople()->where('user_id', $was['ben'])->count() === 1,
    'the link is off' => static fn (): bool => ShareLink::query()->findOrFail($was['link'])->revoked_at !== null,
    'the member is out' => static fn (): bool => WorkspaceMember::of($was['team'], $was['cara']) === null && WorkspaceMember::of($was['team'], $was['ben']) !== null && User::query()->whereKey($was['cara'])->exists(),
    'the neighbour has his recording' => static function () use ($was, $disk): bool {
        $recording = Recording::query()->where('capture_session_id', $was['call'])->firstOrFail();

        return RecordingCipher::fromConfig()->digest($disk->path($recording->stored_path), $recording->id)['sha256'] === hash('sha256', 'ben audio');
    },
    'someone new has the number of someone deleted' => static fn (): bool => User::query()->whereKey($was['dora'])->value('name') === 'Eve New',
];
foreach ($there as $what => $isTrue) {
    try {
        echo $isTrue() ? "yes: {$what}\n" : "no: {$what}\n";
    } catch (Throwable $e) {
        echo "no: {$what} (".$e::class.': '.strtok($e->getMessage(), "\n").")\n";
    }
}
PHP

echo "== The site, its backup, and what is deleted afterwards"
on site artisan migrate --force >"$t/migrate.log" 2>&1 || { echo "The migrations stopped:"; tail -5 "$t/migrate.log"; exit 1; }
fill people.php
on site artisan echoledger:backup >"$t/backup.log" 2>&1 || { echo "The backup failed:"; cat "$t/backup.log"; exit 1; }
fill after.php
on site artisan echoledger:send-deletions >"$t/send.log" 2>&1 || { echo "The list was not sent:"; cat "$t/send.log"; exit 1; }

backup=$(ls "$t/bucket/db/"db-*.sql.gz.enc)
printf 'BACKUP_ENCRYPTION_KEY=%s\nAPP_KEY=%s\nECHOLEDGER_RECORDINGS_KEY=%s\n' "$backup_key" "$app_key" "$recordings_key" >"$t/keys.env"
chmod 600 "$t/keys.env"

echo "== The restore test on that backup"
"$deploy/restore-test.sh" --backup "$backup" --web "$web" --keys "$t/keys.env" --files "$t/bucket" >"$t/restore-test.txt" 2>&1 || true
says "it passes" "RESTORE TEST PASSED" "$t/restore-test.txt"
says "it counts what was deleted since" "in it again until the list is applied: " "$t/restore-test.txt"
says "the account among it" "accounts: 1" "$t/restore-test.txt"

echo "== The site is lost, and made again from the bucket"
root -e 'DROP DATABASE site'
rm -rf "$t/site"
on restored artisan echoledger:backup-decrypt "$backup" "$t/db.sql.gz" >"$t/decrypt.log" 2>&1 || { cat "$t/decrypt.log"; exit 1; }
gunzip -c "$t/db.sql.gz" >"$t/db.sql"
cp -R "$t/bucket/recordings" "$t/restored/app/private/recordings"

# First an import that breaks off, in the middle of the file: more tables are there than not, the last line is not.
head -c $(( $(wc -c <"$t/db.sql") * 2 / 3 )) "$t/db.sql" >"$t/cut.sql"
root restored <"$t/cut.sql" >/dev/null 2>&1 || true
on restored artisan echoledger:after-restore --apply --force --incomplete >"$t/cut.txt" 2>&1 && { echo "FAIL: a cut import was taken for a whole one"; failures=$((failures + 1)); }
says "an import that broke off is noticed" "stopped before its end" "$t/cut.txt"
sees "closed"

root -e 'DROP DATABASE restored; CREATE DATABASE restored CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
root restored <"$t/db.sql"
on restored artisan up >"$t/up.txt" 2>&1 || true
says "\`artisan up\` does not open it" "echoledger:after-restore" "$t/up.txt"
sees "closed" "everything is back"

echo "== The list is applied"
on restored artisan echoledger:after-restore >"$t/look.txt" 2>&1 || true
says "it says what came back" "accounts: 1, with 1 recordings and 1 projects" "$t/look.txt"
says "the project too" "projects: " "$t/look.txt"
says "the link too" "share links switched off: 1" "$t/look.txt"
says "the membership too" "people removed from a workspace: 1" "$t/look.txt"
says "and changes nothing" "Nothing was changed." "$t/look.txt"
if grep -qE 'Ada|Ben|Cara|Dora|example' "$t/look.txt"; then echo "FAIL: it names someone"; failures=$((failures + 1)); fi
sees "closed" "everything is back"
# With another bucket, on a server whose own list only began today, the site stays closed.
mkdir -p "$t/restored/app/private/deletions" && : >"$t/restored/app/private/deletions/$(date -u +%Y%m%d).jsonl"
BACKUP_PREFIX=another on restored artisan echoledger:after-restore --apply --force >"$t/no-list.txt" 2>&1 || true
says "without the lost server's list it stays closed" "There is no list in the bucket" "$t/no-list.txt"
sees "closed" "everything is back"
on restored artisan echoledger:after-restore --apply --force >"$t/apply.txt" 2>&1 || true
says "it opens the site" "The site is open." "$t/apply.txt"
sees "open" "the account is gone" "the project is gone" "the link is off" "the member is out" "the neighbour has his recording"

echo "== Numbers are given out again"
on restored "$t/look.php" new >"$t/seen.txt" 2>&1 || true
says "someone new has the number of someone deleted" "yes: someone new has the number of someone deleted" "$t/seen.txt"
on restored artisan down >/dev/null
on restored artisan echoledger:after-restore --no-mark --apply --force >"$t/whole.txt" 2>&1 || true
says "the whole list again finds nothing" "nothing had to be deleted again" "$t/whole.txt"
on restored artisan up >/dev/null
sees "open" "someone new has the number of someone deleted" "the neighbour has his recording"
on restored artisan echoledger:backup >"$t/backup2.log" 2>&1 || { echo "FAIL: the restored site makes no backup"; cat "$t/backup2.log"; failures=$((failures + 1)); }

if [ "$failures" != 0 ]; then echo "$failures FAILED"; exit 1; fi
echo "ALL PASSED"
