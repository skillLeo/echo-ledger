#!/usr/bin/env bash
# Tests deploy/alarm-mail.sh on this machine only: "ssh" and "sudo" are pretend ones that run the command here, the mail server
# is deploy/vps/tests/smtp-sink.py, the terminal is a real one (pty). Needs bash, python3, openssl, curl, php and web/vendor.
set -uo pipefail
root=$(cd "$(dirname "$0")/../.." && pwd)
T=$(mktemp -d) || exit 1
sink=''
trap '[ -z "$sink" ] || kill "$sink" 2>/dev/null; rm -rf "$T"' EXIT
bad=0
ok() { if eval "$2"; then echo "ok    $1"; else echo "WRONG $1"; bad=1; fi; }
PASSWORD="a'b\"c\$HOME d\\e#f%g&h;\`i\`=ü!"
mkdir -p "$T/bin" "$T/app/bootstrap/cache" "$T/etc" "$T/state" "$T/sink"

openssl req -x509 -newkey rsa:2048 -nodes -keyout "$T/key.pem" -out "$T/cert.pem" -days 2 -subj /CN=localhost -addext "subjectAltName=DNS:localhost" 2>/dev/null
python3 "$root/deploy/vps/tests/smtp-sink.py" "$T/sink" "$T/cert.pem" "$T/key.pem" alarms@example.test "$PASSWORD" & sink=$!
for _ in $(seq 50); do [ -s "$T/sink/port" ] && break; sleep 0.1; done

# As harden.sh puts them on the server.
mkdir "$T/lib"; cp "$root/deploy/vps/ops/"*.sh "$T/lib/"; chmod 755 "$T/lib/"*.sh
cat >"$T/bin/ssh" <<'SH'
#!/bin/sh
printf '%s\n' "$*" >>"$T/ssh.log"
for last; do :; done
if [ -e "$T/lives-on" ]; then
  # A real server does not notice that ssh was ended here: its command goes on, and nobody reads what it says. ssh itself is
  # gone at once, so only the reader stands in front.
  input=$(cat)
  rm -f "$T/out"; mkfifo "$T/out"
  printf '%s\n' "$input" | python3 -c 'import os, signal, sys; signal.signal(signal.SIGPIPE, signal.SIG_DFL); os.setsid(); os.execvp("sh", ["sh", "-c", sys.argv[1]])' "$last; touch $T/far-done" >"$T/out" 2>&1 &
  cat "$T/out"
  exit 255
fi
( for _ in 1 2 3 4 5 6; do ps -axww -o args; sleep 0.05; done ) 2>/dev/null | grep -v smtp-sink.py >>"$T/ps.log" &
sh -c "$last"; code=$?
wait; exit $code
SH
printf '#!/bin/sh\nshift\nexec "$@"\n' >"$T/bin/sudo"
# The app: reads the .env with the reader that Laravel uses, and "sends" by writing down what it read.
cat >"$T/bin/php" <<'SH'
#!/bin/sh
case "$*" in
  "artisan echoledger:alarms --help") [ -e "$T/old-version" ] || echo "  --own-account  --test-mail" ;;
  "artisan echoledger:alarms --own-account") [ ! -e "$T/no-own-account" ] || { echo "The mails to customers have no account of their own."; exit 1; } ;;
  "artisan config:cache") echo cached >>"$T/cached.log" ;;
  "artisan echoledger:alarms --test-mail")
    [ ! -e "$T/lives-on" ] || { touch "$T/hangs"; sleep "$(cat "$T/lives-on")"; }
    [ ! -e "$T/web-refuses" ] || { echo "The mail server said no."; exit 1; }
    "$REAL_PHP" -r 'require $argv[1]."/web/vendor/autoload.php"; echo json_encode(Dotenv\Dotenv::parse(file_get_contents(".env")));' "$ROOT" >"$T/read.json"
    # As the real command: without a recipient it sends nothing.
    grep -q '"ERROR_ALERT_EMAIL":"[^"]' "$T/read.json" || { echo "The test mail was not sent: ERROR_ALERT_EMAIL in the .env names nobody."; exit 1; } ;;
  *) echo "unexpected: $*"; exit 9 ;;
esac
SH
chmod +x "$T/bin/"*
export T ROOT=$root REAL_PHP OPS_LIB="$T/lib" OPS_STATE="$T/state" OPS_NO_JOURNAL=1 CURL_CA_BUNDLE="$T/cert.pem"
REAL_PHP=$(command -v php)

fresh() {
  printf 'APP_NAME="EchoLedger"\nMAIL_MAILER=log\nMAIL_PASSWORD=old\nMAIL_FROM_NAME="EchoLedger"\nDB_PASSWORD="x$y"' >"$T/app/.env"
  chmod 640 "$T/app/.env"; touch "$T/app/artisan" "$T/app/bootstrap/cache/config.php"
  printf "ALERT_URL='https://ntfy.example/topic'\nALERT_KIND=ntfy\nALERT_MAIL_PASSWORD=''\n" >"$T/etc/alert.env"; chmod 600 "$T/etc/alert.env"
  cp "$T/app/.env" "$T/env.was"; cp "$T/etc/alert.env" "$T/alert.was"
  rm -f "$T"/*.log "$T/read.json" "$T"/sink/mail-*
}
# The four places are filled in as it is done for the real one: in a copy.
fill() {
  sed -e "s#^WEB_SSH=''#WEB_SSH='-p 65002 web@web.example'#" -e "s#^WEB_APP_FOLDER=''#WEB_APP_FOLDER='$T/app'#" -e "s#^RELAY_SSH=''#RELAY_SSH='ops@relay.example'#" \
    -e "s#^RELAY_ENV_FILE=''#RELAY_ENV_FILE='$T/etc/alert.env'#" -e 's#^MAIL_SERVER=.*#MAIL_SERVER=localhost#' -e "s#^MAIL_SERVER_PORT=.*#MAIL_SERVER_PORT=$(cat "$T/sink/port")#" "$root/deploy/alarm-mail.sh" >"$T/command.sh"
}
fill
# types <first> <second> [mailbox] [own address]: starts the command in a terminal of its own, answers its questions, keeps
# what the screen shows.
types() {
  FIRST=$1 SECOND=$2 BOX_=${3-alarms@example.test} OWN_=${4-owner@example.test} PATH="$T/bin:$PATH" python3 - "$T/command.sh" >"$T/screen" 2>&1 <<'PY'
import os, pty, signal, sys, time
signal.signal(signal.SIGPIPE, signal.SIG_DFL)  # Python ignores it, and its children would too: no real terminal does
stop_at = os.environb.pop(b'STOP_AT', b'')
take = lambda name: os.environb.pop(name)
answers = [(b'mailbox for the alarms: ', take(b'BOX_')), (b'where the alarms go: ', take(b'OWN_')),
           (b'password of the mailbox: ', take(b'FIRST')), (b'same password again: ', take(b'SECOND'))]
pid, tty = pty.fork()
if pid == 0:
    os.execvp('bash', ['bash', *sys.argv[1:]])
seen = b''
while True:
    try:
        part = os.read(tty, 4096)
    except OSError:
        break
    if not part:
        break
    seen += part
    if stop_at and stop_at in seen:
        time.sleep(0.7); os.write(tty, b'\x03'); stop_at = b''
    if answers and answers[0][0] in seen:
        os.write(tty, answers.pop(0)[1] + b'\n')
sys.stdout.buffer.write(seen)
sys.stdout.flush()
sys.exit(os.waitstatus_to_exitcode(os.waitpid(pid, 0)[1]))
PY
}
read_env() { php -r '$e = json_decode(file_get_contents($argv[1]), true); echo $e[$argv[2]] ?? "";' "$T/read.json" "$1"; }
read_alert() { ( . "$T/etc/alert.env"; eval "printf '%s' \"\$$1\"" ); }
untouched() { cmp -s "$T/app/.env" "$T/env.was" && cmp -s "$T/etc/alert.env" "$T/alert.was"; }
no_rest() { [ "$(find "$T/app" "$T/etc" -name '*alarm-mail*' -o -name 'alert.env.*' | grep -c .)" = 0 ]; }
# A piece of the password without quotes, so that no way of writing it hides it. The pretend mail server is told it on its own command line.
nowhere() { ! grep -qF -e "${PASSWORD:13:9}" "$T/screen" "$T/ssh.log" "$T/ps.log" 2>/dev/null; }

echo "== both servers"
fresh; types "$PASSWORD" "$PASSWORD"; code=$?
ok "it ends well and says so" '[ $code = 0 ] && grep -q "Two test mails" "$T/screen"'
ok "the app reads the same password from the .env" '[ "$(read_env MAIL_PASSWORD)" = "$PASSWORD" ]'
ok "the app reads the account" '[ "$(read_env MAIL_MAILER) $(read_env MAIL_SCHEME) $(read_env MAIL_HOST) $(read_env MAIL_USERNAME) $(read_env MAIL_FROM_ADDRESS)" = "smtp smtps localhost alarms@example.test alarms@example.test" ]'
ok "the app sends the alarms to the address that was typed" '[ "$(read_env ERROR_ALERT_EMAIL)" = owner@example.test ]'
ok "the other lines of the .env stay" '[ "$(read_env APP_NAME) $(read_env MAIL_FROM_NAME)" = "EchoLedger EchoLedger" ] && grep -qF "DB_PASSWORD=\"x\$y\"" "$T/app/.env"'
ok "the .env keeps its rights" '[ "$(ls -l "$T/app/.env" | cut -c1-10)" = "-rw-r-----" ]'
ok "the settings of the app are cached again" '[ "$(grep -c cached "$T/cached.log")" = 1 ]'
ok "the watch reads the same password from alert.env" '[ "$(read_alert ALERT_MAIL_PASSWORD)" = "$PASSWORD" ]'
ok "the other lines of alert.env stay, and nobody else reads it" '[ "$(read_alert ALERT_URL)" = https://ntfy.example/topic ] && [ "$(ls -l "$T/etc/alert.env" | cut -c1-10)" = "-rw-------" ]'
ok "the server in Malaysia sent one mail, to the owner, from the mailbox" '[ "$(ls "$T/sink" | grep -c mail-)" = 1 ] && grep -q "To: <owner@example.test>" "$T/sink/mail-1" && grep -q "From: EchoLedger <alarms@example.test>" "$T/sink/mail-1"'
ok "the password is not on the screen, in no command and in no process list" 'nowhere && [ "$(grep -c . "$T/ps.log")" -gt 20 ]'
ok "nor are the two addresses: a server writes down what sudo is given" '! grep -q "example.test" "$T/ssh.log"'
ok "nothing is left beside the files" no_rest

echo "== a second time"
cp "$T/app/.env" "$T/env.once"; cp "$T/etc/alert.env" "$T/alert.once"; types "$PASSWORD" "$PASSWORD"
ok "the files are the same as after the first time" 'cmp -s "$T/app/.env" "$T/env.once" && cmp -s "$T/etc/alert.env" "$T/alert.once"'

echo "== the .env is a link, as with a folder for each version"
fresh; mkdir -p "$T/shared"; mv "$T/app/.env" "$T/shared/.env"; ln -s "$T/shared/.env" "$T/app/.env"; types "$PASSWORD" "$PASSWORD"; code=$?
ok "the link stays, and the file behind it is the new one" '[ $code = 0 ] && [ -L "$T/app/.env" ] && grep -q "^MAIL_MAILER=smtp" "$T/shared/.env" && [ "$(find "$T/shared" -type f | grep -c .)" = 1 ]'
fresh; cp "$T/env.was" "$T/shared/.env"; rm "$T/app/.env"; ln -s "$T/shared/.env" "$T/app/.env"; touch "$T/web-refuses"; types "$PASSWORD" "$PASSWORD"; code=$?; rm "$T/web-refuses"
ok "also when the mail server says no: the old file is back behind it" '[ $code = 1 ] && [ -L "$T/app/.env" ] && cmp -s "$T/shared/.env" "$T/env.was" && [ "$(find "$T/shared" -type f | grep -c .)" = 1 ]'
rm "$T/app/.env"

echo "== the mails to customers would go through the alarms' mailbox"
fresh; touch "$T/no-own-account"; types "$PASSWORD" "$PASSWORD"; code=$?; rm "$T/no-own-account"
ok "the web server is not touched, and it says why" '[ $code = 1 ] && cmp -s "$T/app/.env" "$T/env.was" && [ ! -e "$T/cached.log" ] && grep -q "no account of their own" "$T/screen"'

echo "== Ctrl-C while a server tries the test mail, and the server goes on alone"
far_done() { for _ in $(seq 60); do [ -e "$T/far-done" ] && return; sleep 0.1; done; echo "the far side never ended"; }
fresh; echo 1.5 >"$T/lives-on"; touch "$T/web-refuses"; STOP_AT="The web server:" types wrong-one wrong-one; code=$?; far_done; rm -f "$T/web-refuses" "$T/far-done"
ok "the web server puts its old file back, and nothing is left" '[ $code = 1 ] && untouched && no_rest'
ok "it says what may have changed" 'grep -q "Stopped. Start the command again" "$T/screen"'
fresh; cp "$T/lib/website-watch.sh" "$T/watch.real"; printf '#!/bin/sh\nsleep 1.5\nexec bash "%s/deploy/vps/ops/website-watch.sh" "$@"\n' "$root" >"$T/lib/website-watch.sh"
sed "s#^there \"\$WEB_SSH\".*#:#" "$T/command.sh" >"$T/command.new"; cp "$T/command.sh" "$T/command.all"; mv "$T/command.new" "$T/command.sh"
STOP_AT="The server in Malaysia:" types wrong-one wrong-one; far_done; mv "$T/command.all" "$T/command.sh"; cp "$T/watch.real" "$T/lib/website-watch.sh"; rm -f "$T/lives-on" "$T/far-done"
ok "the server in Malaysia does the same" 'untouched && no_rest'
fresh; STOP_AT="password of the mailbox: " types "" ""
ok "Ctrl-C before that: nothing was changed, and it says so" 'untouched && [ ! -e "$T/ssh.log" ] && grep -q "Stopped. Nothing was changed" "$T/screen"'

echo "== a second start while the first one still hangs on a server"
fresh; echo 6 >"$T/lives-on"; rm -f "$T/hangs"; STOP_AT="The web server:" types wrong-one wrong-one
for _ in $(seq 60); do [ -e "$T/hangs" ] && break; sleep 0.1; done
rm "$T/lives-on"; types "$PASSWORD" "$PASSWORD"; code=$?; touch "$T/web-refuses"; cp "$T/screen" "$T/screen.second"; far_done; rm -f "$T/web-refuses" "$T/far-done"
ok "it does not say Done, but that the first one still runs" '[ $code = 1 ] && ! grep -q "^Done" "$T/screen.second" && grep -q "still runs" "$T/screen.second"'
ok "the first one then puts the old file back" 'cmp -s "$T/app/.env" "$T/env.was" && no_rest'
types "$PASSWORD" "$PASSWORD"; code=$?
ok "after that it works" '[ $code = 0 ] && [ "$(read_env MAIL_PASSWORD)" = "$PASSWORD" ] && grep -q "^MAIL_MAILER=smtp" "$T/app/.env" && no_rest'
fresh; ln -s $$ "$T/etc/alert.env.lock"; types "$PASSWORD" "$PASSWORD"; code=$?
ok "the server in Malaysia waits for the first one too" '[ $code = 1 ] && cmp -s "$T/etc/alert.env" "$T/alert.was" && grep -q "still runs" "$T/screen" && [ -L "$T/etc/alert.env.lock" ]'
rm "$T/etc/alert.env.lock"
sh -c 'exit 0' & gone=$!; wait "$gone"
fresh; ln -s "$gone" "$T/etc/alert.env.lock"; ln -s "$gone" "$T/app/.env.alarm-mail.lock"; types "$PASSWORD" "$PASSWORD"; code=$?
ok "one that was killed long ago stops nobody" '[ $code = 0 ] && [ "$(read_alert ALERT_MAIL_PASSWORD)" = "$PASSWORD" ] && no_rest'
rm -f "$T/etc/alert.env.lock" "$T/app/.env.alarm-mail.lock"

echo "== two passwords that differ, and none"
fresh; types "$PASSWORD" other; code=$?
ok "nothing is changed and nobody is asked" '[ $code = 1 ] && untouched && [ ! -e "$T/ssh.log" ]'
fresh; types "" ""; code=$?
ok "an empty one changes nothing" '[ $code = 1 ] && untouched && [ ! -e "$T/ssh.log" ]'

echo "== the mail server says no"
fresh; touch "$T/web-refuses"; types wrong-one wrong-one; code=$?; rm "$T/web-refuses"
ok "both old files are back, and it says so" '[ $code = 1 ] && untouched && no_rest && [ "$(grep -c "The old settings are back" "$T/screen")" = 2 ] && grep -q "Not finished" "$T/screen"'
ok "the app has its old settings cached again" '[ "$(grep -c cached "$T/cached.log")" = 2 ]'

echo "== only the web server says no"
fresh; touch "$T/web-refuses"; types "$PASSWORD" "$PASSWORD"; code=$?; rm "$T/web-refuses"
ok "the other one is set all the same" '[ $code = 1 ] && cmp -s "$T/app/.env" "$T/env.was" && [ "$(read_alert ALERT_MAIL_PASSWORD)" = "$PASSWORD" ]'

echo "== the alarms are not on the servers yet"
fresh; touch "$T/old-version"; OPS_LIB=$T/nothing types "$PASSWORD" "$PASSWORD"; code=$?; rm "$T/old-version"
ok "nothing is changed, and it says what to do first" '[ $code = 1 ] && untouched && grep -q "deploy first" "$T/screen" && grep -q "harden.sh first" "$T/screen"'

echo "== what would become a command, or is no address"
for wrong in "x'; touch $T/owned; '@example.test" "nobody" "" "a@b@example.test"; do
  fresh; types "$PASSWORD" "$PASSWORD" alarms@example.test "$wrong"; code=$?
  ok "refused before the password is asked for: '${wrong%%;*}'" '[ $code = 1 ] && untouched && [ ! -e "$T/owned" ] && [ ! -e "$T/ssh.log" ] && ! grep -q "assword of the mailbox" "$T/screen"'
done

echo "== an empty place"
for place in WEB_SSH WEB_APP_FOLDER RELAY_SSH RELAY_ENV_FILE; do
  fresh; fill; sed "s#^$place='[^']*'#$place=''#" "$T/command.sh" >"$T/command.new"; mv "$T/command.new" "$T/command.sh"
  types "$PASSWORD" "$PASSWORD"
  # shellcheck disable=SC2034
  code=$?
  ok "it stops and names $place" '[ $code = 1 ] && untouched && grep -q "The place $place .* still empty" "$T/screen" && [ ! -e "$T/ssh.log" ]'
done
ok "all four are empty in the repository" '[ "$(grep -c -E "^(WEB_SSH|WEB_APP_FOLDER|RELAY_SSH|RELAY_ENV_FILE)='"''"' " "$root/deploy/alarm-mail.sh")" = 4 ]'

[ "$bad" = 0 ] && echo "All passed." || { echo "Something is wrong."; exit 1; }
