#!/usr/bin/env bash
# Puts the mail account of the alarms on both servers, and sends one test mail from each (docs/runbooks/MONITORING.md).
# Start it without anything behind it. It asks for two e-mail addresses and for the password of the mailbox.
#
# The password is not shown. It goes through ssh into the file on each server and nowhere else: it is in no command line, no
# history, no log and no file of this computer. When a server cannot send the test mail, its old file is put back.

# FOUR EMPTY PLACES, to fill in before the first start. No secrets.
WEB_SSH=''          # what stands behind "ssh" to reach the web server, for example: -p 22 name@web.example.com
WEB_APP_FOLDER=''   # the folder of the app on the web server, from / on: the one that holds artisan and .env
RELAY_SSH=''        # what stands behind "ssh" to reach the server in Malaysia: root, or a user with sudo without a password
RELAY_ENV_FILE=''   # the file of the alarms there, from / on; harden.sh makes it: /etc/echoledger-ops/alert.env

# These are right for Hostinger. TLS from the first byte.
WEB_PHP=php
MAIL_SERVER=smtp.hostinger.com
MAIL_SERVER_PORT=465

set +x
set -uo pipefail
umask 077
stop() { echo "$*" >&2; exit 1; }
for place in WEB_SSH WEB_APP_FOLDER RELAY_SSH RELAY_ENV_FILE; do
  [ -n "${!place}" ] || stop "The place $place at the top of this command is still empty. Nothing was changed. EL-Lead-2 fills it in."
done
# What becomes part of a command on a server may hold nothing but plain signs.
plain() { case "$2" in ''|*[!A-Za-z0-9@%+=:,./_-]*) stop "$1 is empty or holds a sign that cannot be used. Nothing was changed." ;; esac; }
address() { plain "$1" "$2"; case "$2" in *@*@*|@*|*@) stop "$1 is not an e-mail address. Nothing was changed." ;; *@*.*) ;; *) stop "$1 is not an e-mail address. Nothing was changed." ;; esac; }
for place in WEB_APP_FOLDER RELAY_ENV_FILE WEB_PHP MAIL_SERVER MAIL_SERVER_PORT; do plain "The place $place" "${!place}"; done
case "$WEB_APP_FOLDER$RELAY_ENV_FILE" in /*/*) ;; *) stop "WEB_APP_FOLDER and RELAY_ENV_FILE begin with /. Nothing was changed." ;; esac

# On the web server: the MAIL_ lines of the .env, and who gets the alarms. The standard input has three lines: the mailbox, who
# gets the alarms, the password. The .env can be a link to one that several versions of the app share.
read -r -d '' web <<'SH'
set -u; umask 077
trap '' PIPE  # when ssh ends in the middle nobody reads what is said here, and that may not end the cleaning up
IFS= read -r BOX && IFS= read -r TO && IFS= read -r password && [ -n "$password" ] || { echo "No password arrived."; exit 1; }
cd "$DIR" && [ -f .env ] && [ -f artisan ] || { echo "The app is not in $DIR."; exit 1; }
"$PHP" artisan echoledger:alarms --help 2>/dev/null </dev/null | grep -q -e --own-account || { echo "The alarms are not on this server yet: deploy first."; exit 1; }
# Else every mail to a customer would come from the mailbox of the alarms.
"$PHP" artisan echoledger:alarms --own-account </dev/null || exit 1
env=$(readlink -f .env) && [ -f "$env" ] || { echo "The .env of the app could not be found."; exit 1; }
old=$env.before-alarm-mail.$$ new=$env.alarm-mail.$$ lock=$env.alarm-mail.lock changed=
# What the app reads is the cached settings, when there are any.
again() { [ ! -f bootstrap/cache/config.php ] || "$PHP" artisan config:cache </dev/null >/dev/null 2>&1; }
leave() { trap - EXIT; [ -z "$changed" ] || { mv -f "$old" "$env" && again; }; rm -f "$old" "$new" "$lock"; }
# A start that was stopped with Ctrl-C can go on here until its test mail ends, and then puts its old file back: over what a
# second start wrote. The lock is a link that names the start it belongs to; one that is gone holds up nobody.
ln -sn $$ "$lock" 2>/dev/null || {
  first=$(readlink "$lock") && kill -0 "$first" 2>/dev/null && { echo "An earlier start of this command still runs here. Nothing was changed. Wait five minutes, then start again."; exit 1; }
  rm -f "$lock" && ln -sn $$ "$lock" || exit 1
}
trap leave EXIT; trap 'exit 1' HUP INT TERM
cp -p "$env" "$old" && cp -p "$env" "$new" || exit 1
quoted=$(printf '%s' "$password" | sed 's/[\\"$]/\\&/g')
{
  grep -v -E '^[[:space:]]*(export[[:space:]]+)?(MAIL_(MAILER|URL|SCHEME|HOST|PORT|USERNAME|PASSWORD|FROM_ADDRESS)|ERROR_ALERT_EMAIL)[[:space:]]*=' "$old"
  printf 'MAIL_MAILER=smtp\nMAIL_SCHEME=smtps\nMAIL_HOST=%s\nMAIL_PORT=%s\nMAIL_USERNAME="%s"\nMAIL_FROM_ADDRESS="%s"\nERROR_ALERT_EMAIL="%s"\n' "$SERVER" "$PORT" "$BOX" "$BOX" "$TO"
  printf 'MAIL_PASSWORD="%s"\n' "$quoted"
} >"$new" || exit 1
changed=1
mv -f "$new" "$env" && again && "$PHP" artisan echoledger:alarms --test-mail </dev/null || { echo "The old settings are back."; exit 1; }
changed=
SH

# On the server in Malaysia: the ALERT_MAIL_ lines of alert.env, root's only.
read -r -d '' relay <<'SH'
set -u; umask 077
trap '' PIPE  # when ssh ends in the middle nobody reads what is said here, and that may not end the cleaning up
IFS= read -r BOX && IFS= read -r TO && IFS= read -r password && [ -n "$password" ] || { echo "No password arrived."; exit 1; }
watch=${OPS_LIB:-/usr/local/lib/echoledger-ops}/website-watch.sh
[ -f "$FILE" ] && [ -x "$watch" ] || { echo "The watch is not on this server yet: run harden.sh first."; exit 1; }
etc=${FILE%/*}
FILE=$(readlink -f "$FILE") || exit 1
old=$FILE.before.$$ new=$FILE.new.$$ lock=$FILE.lock changed=
leave() { trap - EXIT; [ -z "$changed" ] || mv -f "$old" "$FILE"; rm -f "$old" "$new" "$lock"; }
# A start that was stopped with Ctrl-C can go on here until its test mail ends, and then puts its old file back: over what a
# second start wrote. The lock is a link that names the start it belongs to; one that is gone holds up nobody.
ln -sn $$ "$lock" 2>/dev/null || {
  first=$(readlink "$lock") && kill -0 "$first" 2>/dev/null && { echo "An earlier start of this command still runs here. Nothing was changed. Wait five minutes, then start again."; exit 1; }
  rm -f "$lock" && ln -sn $$ "$lock" || exit 1
}
trap leave EXIT; trap 'exit 1' HUP INT TERM
cp -p "$FILE" "$old" && cp -p "$FILE" "$new" || exit 1
quoted=$(printf '%s' "$password" | sed "s/'/'\\\\''/g")
{
  grep -v -E '^[[:space:]]*(export[[:space:]]+)?ALERT_MAIL_(URL|USER|PASSWORD|FROM|TO)=' "$old"
  printf "ALERT_MAIL_URL='smtps://%s:%s'\nALERT_MAIL_USER='%s'\nALERT_MAIL_FROM='%s'\nALERT_MAIL_TO='%s'\n" "$SERVER" "$PORT" "$BOX" "$BOX" "$TO"
  printf "ALERT_MAIL_PASSWORD='%s'\n" "$quoted"
} >"$new" && chmod 600 "$new" || exit 1
changed=1
mv -f "$new" "$FILE" && OPS_ETC=$etc "$watch" --test-mail </dev/null || { echo "The old settings are back."; exit 1; }
changed=
SH

# ask <question> <variable>: from the terminal itself, never from a pipe.
ask() {
  printf '%s' "$1" >/dev/tty
  IFS= read -r "$2" </dev/tty || { echo >/dev/tty; stop "Nothing was changed."; }
}
# Nothing that is typed is shown from here on: switched off before the question, so that a quick paste is hidden too.
hide() { stty -echo </dev/tty || stop "This terminal cannot hide a password. Nothing was changed."; }
show() { stty echo </dev/tty 2>/dev/null; }
password='' second='' MAILBOX='' ALERT_TO=''
trap show EXIT
begun=
stopped() {
  echo >&2
  [ -n "$begun" ] || stop "Stopped. Nothing was changed."
  stop "Stopped. Start the command again: one server may have the new mailbox already, and the other not. A server that was not finished puts its old settings back by itself."
}
trap stopped HUP INT TERM
ask "The address of the new mailbox for the alarms: " MAILBOX
address "The address of the mailbox" "$MAILBOX"
ask "Your own e-mail address, where the alarms go: " ALERT_TO
address "Your own address" "$ALERT_TO"
hide
echo "Now the password. You see nothing while you type or paste it: that is right."
ask "The password of the mailbox: " password
echo
ask "The same password again: " second
echo
show
[ -n "$password" ] || stop "No password was typed. Nothing was changed."
[ "$password" = "$second" ] || stop "The two passwords are not the same. Nothing was changed. Start the command again."
unset second

# <what stands behind ssh> <root or not> <the script> : printf is part of this shell, so the password is in no process list.
# The two addresses go the same way: a server writes down what sudo is given.
there() {
  local run
  run="env DIR='$WEB_APP_FOLDER' FILE='$RELAY_ENV_FILE' PHP='$WEB_PHP' SERVER='$MAIL_SERVER' PORT='$MAIL_SERVER_PORT' bash -c \"\$(echo $(printf '%s' "$3" | base64 | tr -d '\n') | base64 -d)\""
  [ "$2" = root ] && run="if [ \"\$(id -u)\" = 0 ]; then $run; else sudo -n $run; fi"
  # shellcheck disable=SC2086
  printf '%s\n%s\n%s\n' "$MAILBOX" "$ALERT_TO" "$password" | ssh -T $1 "$run" 2>&1 | sed 's/^/  /'
}
failed=0 begun=1
echo "The web server:"
there "$WEB_SSH" me "$web" || failed=1
echo "The server in Malaysia:"
there "$RELAY_SSH" root "$relay" || failed=1
unset password
if [ "$failed" -eq 1 ]; then
  echo "Not finished: read the line above. You can start the command again at any time."
  exit 1
fi
echo "Done. Two test mails are on their way to you, one from each server. Look into your mails, also into Spam."
