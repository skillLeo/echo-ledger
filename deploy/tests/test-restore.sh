#!/usr/bin/env bash
# Tests deploy/restore-test.sh on a small made-up backup, sealed with fresh keys by the app's own ciphers: it must pass
# with the right keys, fail with each wrong one, with a missing or cut-short file and with a key file others can read,
# never print a key or a stored secret, and leave nothing behind. Needs MariaDB (brew install mariadb@11.8), PHP and
# web/vendor. About a minute.
#
#   deploy/tests/test-restore.sh [<checkout>/web]      (default: this checkout's web/)
set -euo pipefail

deploy=$(cd "$(dirname "$0")/.." && pwd)
web=$(cd "${1:-$deploy/../web}" && pwd)
t=$(mktemp -d "${TMPDIR:-/tmp}/el-restore-test.XXXXXX")
chmod 700 "$t"
trap 'rm -rf "$t"' EXIT
mkdir -p "$t/tmp" "$t/bucket"

backup_key="base64:$(openssl rand -base64 32)"
app_key="base64:$(openssl rand -base64 32)"
recordings_key=$(openssl rand -base64 32)
secret="provider-key-$(openssl rand -hex 8)"
printf 'BACKUP_ENCRYPTION_KEY=%s\nAPP_KEY="%s"\nECHOLEDGER_RECORDINGS_KEY=%s\n' "$backup_key" "$app_key" "$recordings_key" >"$t/keys.env"
chmod 600 "$t/keys.env"

# The fixture: two stored recordings (one still in recordings/, one moved to removed/<date>/ as after an erase), a
# stored API key sealed with APP_KEY, and a dump naming them, gzipped and sealed with BACKUP_ENCRYPTION_KEY.
# shellcheck disable=SC2016 # PHP code, not shell
(cd "$web" && APP_ENV=testing APP_KEY="$app_key" BACKUP_ENCRYPTION_KEY="$backup_key" ECHOLEDGER_RECORDINGS_KEY="$recordings_key" \
  FIXTURE="$t" SECRET="$secret" LOG_CHANNEL=null php -r '
  require "vendor/autoload.php";
  $app = require "bootstrap/app.php";
  $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
  $dir = getenv("FIXTURE");
  $recordings = new App\Services\RecordingCipher(base64_decode(getenv("ECHOLEDGER_RECORDINGS_KEY")));
  $rows = [];
  foreach (["01JFIXTURE0000000000000001" => "recordings", "01JFIXTURE0000000000000002" => "removed/2026-12-21/recordings"] as $id => $folder) {
      $plain = "$dir/$id.plain";
      file_put_contents($plain, random_bytes(150000));
      $path = "files/2026/12/$id.elr";
      @mkdir(dirname("$dir/bucket/$folder/$path"), 0700, true);
      $recordings->encryptFile($plain, "$dir/bucket/$folder/$path", $id);
      $rows[] = sprintf("(%s, 1, %s, %s, \"2026-12-21 18:00:00\")", var_export($id, true), var_export($path, true), var_export(hash_file("sha256", $plain), true));
      unlink($plain);
  }
  $sealed = Illuminate\Support\Facades\Crypt::encryptString(getenv("SECRET"));
  $sql = "CREATE TABLE migrations (id int unsigned auto_increment primary key, migration varchar(255), batch int);
INSERT INTO migrations (migration, batch) VALUES (\"0001_01_01_000000_create_users_table\", 1);
CREATE TABLE users (id bigint unsigned auto_increment primary key, name varchar(255), email varchar(255), created_at timestamp null);
INSERT INTO users (name, email, created_at) VALUES (\"Fixture Person\", \"fixture@example.invalid\", \"2026-12-20 09:00:00\");
CREATE TABLE recordings (id char(26) primary key, user_id bigint unsigned, stored_path varchar(255) null, sha256 char(64) null, created_at timestamp null);
INSERT INTO recordings VALUES ".implode(", ", $rows).";
CREATE TABLE transcripts (id bigint unsigned auto_increment primary key, created_at timestamp null);
INSERT INTO transcripts (created_at) VALUES (\"2026-12-21 20:15:00\");
CREATE TABLE credentials (id bigint unsigned auto_increment primary key, provider varchar(64), `key` varchar(64), value text);
INSERT INTO credentials (provider, `key`, value) VALUES (\"assemblyai\", \"api_key\", ".var_export($sealed, true).");
/*!50001 CREATE ALGORITHM=UNDEFINED */ /*!50013 DEFINER=`echoledger_prod`@`localhost` SQL SECURITY DEFINER */ /*!50001 VIEW user_ids AS SELECT id FROM users */;
";
  file_put_contents("compress.zlib://$dir/db-20261221-210000.sql.gz", $sql);
  // A dump that tries the client'"'"'s shell escape: the import must refuse it, and the command must never run.
  file_put_contents("compress.zlib://$dir/db-20261221-210001.sql.gz", $sql."\\! touch $dir/shell-ran\n");
  // And one that tries to write a file through the server, and to read one through the client.
  file_put_contents("compress.zlib://$dir/db-20261221-210002.sql.gz", $sql."SELECT 1 INTO OUTFILE \"$dir/outfile-ran\";\n");
  file_put_contents("compress.zlib://$dir/db-20261221-210003.sql.gz", $sql."CREATE TABLE stolen (line text);\nLOAD DATA LOCAL INFILE \"$dir/keys.env\" INTO TABLE stolen;\n");
  // And ones that try to write through the server'"'"'s log file, and to put a table in another folder.
  file_put_contents("compress.zlib://$dir/db-20261221-210004.sql.gz", $sql."SET GLOBAL general_log_file = \"$dir/log-ran\";\nSET GLOBAL general_log = 1;\n");
  file_put_contents("compress.zlib://$dir/db-20261221-210005.sql.gz", $sql."CREATE TABLE elsewhere (a int) DATA DIRECTORY = \"$dir/datadir-ran\";\n");
  App\Services\Backup\BackupCipher::configured()->encryptFile("$dir/db-20261221-210000.sql.gz", "$dir/db-20261221-210000.sql.gz.enc");
  unlink("$dir/db-20261221-210000.sql.gz");
')

failures=0
run() { # expected-exit expected-text label -- restore-test options...
  local want="$1" text="$2" label="$3" got=0
  shift 4
  TMPDIR="$t/tmp" "$deploy/restore-test.sh" "$@" >"$t/out.txt" 2>&1 || got=$?
  if [ "$got" != "$want" ] || ! grep -qF -- "$text" "$t/out.txt"; then
    echo "FAIL: $label (exit $got, wanted $want and \"$text\")"; sed 's/^/    /' "$t/out.txt"; failures=$((failures + 1))
  else
    echo "ok: $label"
  fi
  for leak in "${backup_key#base64:}" "${app_key#base64:}" "$recordings_key" "$secret" "fixture@example.invalid"; do
    if grep -qF -- "$leak" "$t/out.txt" "$t/report.txt" 2>/dev/null; then
      echo "FAIL: $label printed a key, a stored secret or an email"; failures=$((failures + 1))
    fi
  done
  if [ "$(find /tmp -maxdepth 1 -name 'elr.*' -newer "$t/keys.env" | wc -l | tr -d ' ')" != 0 ]; then
    echo "FAIL: $label left its socket folder in /tmp"; failures=$((failures + 1))
  fi
  if [ -n "$(ls -A "$t/tmp")" ]; then
    echo "FAIL: $label left files behind: $(ls -A "$t/tmp")"; failures=$((failures + 1)); rm -rf "${t:?}/tmp/"*
  fi
}
enc="$t/db-20261221-210000.sql.gz.enc"
with_key() { # name value -> a keys file like keys.env with one value changed
  sed "s|^$1=.*|$1=$2|" "$t/keys.env" >"$t/keys-$1.env"; chmod 600 "$t/keys-$1.env"; echo "$t/keys-$1.env"
}

run 0 "RESTORE TEST PASSED" "the right keys pass" -- --backup "$enc" --web "$web" --keys "$t/keys.env" --files "$t/bucket" --report "$t/report.txt"
grep -qF "recordings opened with the key: 2, unreadable 0, same SHA-256 as uploaded 2" "$t/out.txt" || { echo "FAIL: both recordings opened and matched"; failures=$((failures + 1)); }
grep -qF "in the copy 1, in removed/ 1, missing 0" "$t/out.txt" || { echo "FAIL: one in recordings/, one in removed/"; failures=$((failures + 1)); }
grep -qF "APP_KEY: ok" "$t/out.txt" || { echo "FAIL: APP_KEY checked"; failures=$((failures + 1)); }
grep -qF "newest row in the backup: 2026-12-21 20:15 UTC" "$t/out.txt" || { echo "FAIL: newest row"; failures=$((failures + 1)); }
grep -qF "this backup carries no mark" "$t/out.txt" || { echo "FAIL: a backup without the mark of a restored copy is said to be one"; failures=$((failures + 1)); }
if ! grep -qF "Restore test" "$t/report.txt" || ! grep -qF "PASSED" "$t/report.txt"; then echo "FAIL: report written"; failures=$((failures + 1)); fi
rm -f "$t/report.txt"

run 1 "does not open with this BACKUP_ENCRYPTION_KEY" "a wrong backup key fails" -- \
  --backup "$enc" --web "$web" --keys "$(with_key BACKUP_ENCRYPTION_KEY "base64:$(openssl rand -base64 32)")"
run 1 "APP_KEY does not open the stored API keys" "a wrong APP_KEY fails" -- \
  --backup "$enc" --web "$web" --keys "$(with_key APP_KEY "base64:$(openssl rand -base64 32)")"
run 1 "do not open with this ECHOLEDGER_RECORDINGS_KEY" "a wrong recordings key fails" -- \
  --backup "$enc" --web "$web" --keys "$(with_key ECHOLEDGER_RECORDINGS_KEY "$(openssl rand -base64 32)")" --files "$t/bucket"

cp -R "$t/bucket" "$t/bucket-short" && rm "$t/bucket-short/recordings/files/2026/12/01JFIXTURE0000000000000001.elr"
run 1 "1 sampled recording(s) are not in the file copy" "a missing recording fails" -- \
  --backup "$enc" --web "$web" --keys "$t/keys.env" --files "$t/bucket-short"

head -c $(( $(wc -c <"$enc") / 2 )) "$enc" >"$t/db-20261221-210000-cut.sql.gz.enc"
run 1 "RESTORE TEST FAILED" "a cut-short backup fails" -- --backup "$t/db-20261221-210000-cut.sql.gz.enc" --web "$web" --keys "$t/keys.env"

run 1 "the import stopped (ERROR at line" "a dump that runs a shell command is refused" -- \
  --backup "$t/db-20261221-210001.sql.gz" --web "$web" --keys "$t/keys.env"
[ ! -e "$t/shell-ran" ] || { echo "FAIL: the dump's shell command ran"; failures=$((failures + 1)); }
run 1 "the import stopped (ERROR" "a dump that writes a file through the server is refused" -- \
  --backup "$t/db-20261221-210002.sql.gz" --web "$web" --keys "$t/keys.env"
[ ! -e "$t/outfile-ran" ] || { echo "FAIL: the dump wrote a file"; failures=$((failures + 1)); }
run 1 "the import stopped (ERROR" "a dump that reads a local file is refused" -- \
  --backup "$t/db-20261221-210003.sql.gz" --web "$web" --keys "$t/keys.env"
mkdir -m 700 "$t/datadir-ran"
run 1 "the import stopped (ERROR 1227" "a dump that moves the server's log file is refused" -- \
  --backup "$t/db-20261221-210004.sql.gz" --web "$web" --keys "$t/keys.env"
[ ! -e "$t/log-ran" ] || { echo "FAIL: the dump wrote the server's log"; failures=$((failures + 1)); }
# The server ignores DATA DIRECTORY (no symbolic links, no FILE right): the table lands in the throwaway database.
run 0 "RESTORE TEST PASSED" "a dump that puts a table in another folder writes nothing there" -- \
  --backup "$t/db-20261221-210005.sql.gz" --web "$web" --keys "$t/keys.env"
[ -z "$(ls -A "$t/datadir-ran")" ] || { echo "FAIL: the dump wrote a table outside the database"; failures=$((failures + 1)); }

cp "$t/keys.env" "$t/keys-open.env" && chmod 644 "$t/keys-open.env"
run 2 "Refusing: others can read" "a key file others can read is refused" -- --backup "$enc" --web "$web" --keys "$t/keys-open.env"

if [ "$failures" != 0 ]; then echo "$failures FAILED"; exit 1; fi
echo "ALL PASSED"
