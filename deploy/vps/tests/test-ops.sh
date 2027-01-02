#!/usr/bin/env bash
# Tests of the relay VPS ops checks (deploy/vps/ops) with fixtures, on any machine with bash, awk, tar, python3 and openssl.
#   bash deploy/vps/tests/test-ops.sh
# The full install runs in a throwaway Ubuntu 24.04 with systemd: deploy/vps/tests/container.sh.
set -uo pipefail
ops=$(cd "$(dirname "$0")/../ops" && pwd)
tmp=$(mktemp -d)
sink=''
trap '[ -z "$sink" ] || kill "$sink" 2>/dev/null; rm -rf "$tmp"' EXIT
failures=0
ok() { printf 'ok    %s\n' "$*"; }
no() { printf 'FAIL  %s\n' "$*"; failures=$((failures + 1)); }
expect() { if eval "$2"; then ok "$1"; else no "$1"; fi; }

export OPS_ETC="$tmp/etc" OPS_STATE="$tmp/state" OPS_NO_JOURNAL=1
mkdir -p "$OPS_ETC" "$tmp/proc"
printf 'ALERT_URL=https://alerts.invalid/topic\nALERT_KIND=ntfy\n' >"$OPS_ETC/alert.env"
sent="$tmp/sent"
export ALERT_CMD="tee -a $sent" REBOOT_FLAG="$tmp/no-reboot"
: >"$sent"
fixture() { # load5 cores mem_total mem_available
  printf '0.10 %s 0.20 1/100 1234\n' "$1" >"$tmp/proc/loadavg"
  printf 'MemTotal:       %s kB\nMemFree:          1000 kB\nMemAvailable:   %s kB\n' "$3" "$4" >"$tmp/proc/meminfo"
  export CORES="$2"
}
resources() { PROC="$tmp/proc" DISK_PATHS="/" DISK_PCT="${DISK_PCT:-101}" bash "$ops/resource-check.sh" 2>/dev/null >/dev/null; }
count() { grep -c "$1" "$sent" 2>/dev/null || true; }

# Resources: quiet while fine, one alert when a limit is crossed, none while it stays crossed, one when it clears.
fixture 0.5 2 4000000 3000000
resources
expect "no alert while everything is under its limit" '[ ! -s "$sent" ]'
fixture 1.8 2 4000000 3000000
resources
expect "CPU over 80 % of the cores alerts once" '[ "$(count "ALERT: CPU at 90%")" = 1 ]'
resources; resources
expect "the same CPU alert is not repeated" '[ "$(count "ALERT: CPU")" = 1 ]'
fixture 0.4 2 4000000 3000000
resources
expect "CPU back under the limit says so once" '[ "$(count "OK again: CPU")" = 1 ]'
fixture 0.4 2 4000000 400000
resources
expect "memory at 90 % used (available, not free) alerts" '[ "$(count "ALERT: memory at 90% used")" = 1 ]'
fixture 0.4 2 4000000 2000000
DISK_PCT=0 resources
expect "a disk over its limit alerts with its path" '[ "$(count "ALERT: disk / at")" = 1 ]'
touch "$tmp/reboot"; REBOOT_FLAG="$tmp/reboot" resources
expect "a waiting reboot alerts" '[ "$(count "ALERT: security updates wait for a reboot")" = 1 ]'
expect "messages carry the host name" 'grep -q "^\[" "$sent"'

# Hysteresis: memory fires at 80, stays firing down to 75, clears under 75.
: >"$sent"; rm -f "$OPS_STATE/memory"
fixture 0.4 2 1000000 180000; resources   # 82 %
fixture 0.4 2 1000000 230000; resources   # 77 %
expect "a value just under the limit keeps the alert (no flapping)" '[ "$(count "ALERT: memory")" = 1 ] && [ "$(count "OK again: memory")" = 0 ]'
fixture 0.4 2 1000000 260000; resources   # 74 %
expect "it clears 5 points under the limit" '[ "$(count "OK again: memory")" = 1 ]'

# needrestart holding back the relay or nginx after an update alerts; anything else does not.
: >"$sent"
printf 'NEEDRESTART-VER: 3.6\nNEEDRESTART-SVC: assist-relay.service\nNEEDRESTART-SVC: cron.service\n' >"$tmp/nr"
NEEDRESTART_OUTPUT="$tmp/nr" resources
expect "the relay waiting for a restart alerts, naming it" '[ "$(count "ALERT: updated libraries wait for a restart of assist-relay.service")" = 1 ]'
printf 'NEEDRESTART-SVC: cron.service\n' >"$tmp/nr"
NEEDRESTART_OUTPUT="$tmp/nr" resources
expect "and recovers once nothing of ours waits" '[ "$(count "OK again: no service waits")" = 1 ]'

# Slack and Discord bodies are JSON.
: >"$sent"
printf 'ALERT_URL=https://alerts.invalid/x\nALERT_KIND=slack\n' >"$OPS_ETC/alert.env"
rm -f "$OPS_STATE/cpu"; fixture 1.9 2 4000000 3000000; resources
expect "a Slack webhook gets {\"text\": …}" 'grep -q "^{\"text\":\"\[" "$sent"'
: >"$sent"
printf 'ALERT_URL=\n' >"$OPS_ETC/alert.env"
rm -f "$OPS_STATE/cpu"; resources
expect "without ALERT_URL nothing is sent" '[ ! -s "$sent" ]'
printf 'ALERT_URL=https://alerts.invalid/topic\nALERT_KIND=ntfy\n' >"$OPS_ETC/alert.env"

# Watchdog: three misses in a row restart the relay once; a healthy answer resets the count; a clean stop is left alone.
: >"$sent"; rm -rf "$OPS_STATE"; mkdir -p "$OPS_STATE"
cat >"$tmp/systemctl" <<EOF
#!/usr/bin/env bash
echo "\$@" >>"$tmp/systemctl.log"
case "\$1" in
  is-enabled) exit 0 ;;
  is-active) cat "$tmp/active" ;;
  show) cat "$tmp/result" ;;
  restart) exit 0 ;;
esac
EOF
chmod +x "$tmp/systemctl"
echo active >"$tmp/active"; echo success >"$tmp/result"; : >"$tmp/systemctl.log"
watchdog() { SYSTEMCTL="$tmp/systemctl" RELAY_HEALTH_URL="$1" bash "$ops/relay-watchdog.sh" 2>/dev/null; }
down="http://127.0.0.1:9/healthz"
watchdog "$down"; watchdog "$down"
expect "two misses do not restart" '! grep -q restart "$tmp/systemctl.log"'
watchdog "$down"
expect "the third miss in a row restarts the relay" '[ "$(grep -c restart "$tmp/systemctl.log")" = 1 ]'
expect "and alerts once" '[ "$(count "ALERT: relay did not answer its health check 3 times")" = 1 ]'
watchdog "$down"; watchdog "$down"
expect "no restart loop after it" '[ "$(grep -c restart "$tmp/systemctl.log")" = 1 ]'
echo inactive >"$tmp/active"; : >"$tmp/systemctl.log"; echo 0 >"$OPS_STATE/relay-misses"
for _ in 1 2 3 4; do watchdog "$down"; done
expect "a relay stopped on purpose is left alone" '! grep -q restart "$tmp/systemctl.log"'
echo active >"$tmp/active"; echo 2 >"$OPS_STATE/relay-misses"; echo inactive >"$tmp/active"
watchdog "$down"
expect "a clean stop resets the miss count" '[ "$(cat "$OPS_STATE/relay-misses")" = 0 ]'

# The watch on the website: a website that answers from a file, a mail server of our own on this machine, a clock we set.
: >"$sent"; rm -rf "$OPS_STATE"; mkdir -p "$OPS_STATE" "$tmp/site/health" "$tmp/mail"
password="it's \"\$ecret\" \\ & {x}"   # every sign that a shell or curl could take for its own
openssl req -x509 -newkey rsa:2048 -nodes -keyout "$tmp/key.pem" -out "$tmp/cert.pem" -days 2 -subj /CN=localhost \
  -addext 'subjectAltName=DNS:localhost' -addext 'basicConstraints=critical,CA:TRUE' >/dev/null 2>&1
python3 "$(dirname "$0")/smtp-sink.py" "$tmp/mail" "$tmp/cert.pem" "$tmp/key.pem" watch@example.test "$password" &
sink=$!
for _ in $(seq 1 50); do [ -s "$tmp/mail/port" ] && break; sleep 0.1; done
{
  printf 'ALERT_URL=https://alerts.invalid/topic\nALERT_KIND=ntfy\n'
  printf "ALERT_MAIL_URL='smtps://localhost:%s'\n" "$(cat "$tmp/mail/port")"
  printf "ALERT_MAIL_USER='watch@example.test'\nALERT_MAIL_FROM='watch@example.test'\nALERT_MAIL_TO='owner@example.test'\n"
  printf "ALERT_MAIL_PASSWORD='%s'\n" "$(printf '%s' "$password" | sed "s/'/'\\\\''/g")"
} >"$OPS_ETC/alert.env"
printf 'RELAY_SERVER_URL=file://%s/site\n' "$tmp" >"$tmp/relay.env"
clock=1800000000
website() { # up | trouble | down | page, then how many minutes
  case "$1" in
    up) printf '{"ok":true}' >"$tmp/site/health/php" ;;
    trouble) printf '{"ok":false}' >"$tmp/site/health/php" ;;
    page) printf '<html>We will be back soon</html>' >"$tmp/site/health/php" ;;
    down) rm -f "$tmp/site/health/php" ;;
  esac
  for _ in $(seq 1 "${2:-1}"); do
    NOW=$clock RELAY_ENV="$tmp/relay.env" CURL_CA_BUNDLE="$tmp/cert.pem" bash "$ops/website-watch.sh" >>"$tmp/watch.log" 2>&1
    clock=$((clock + 60))
  done
}
mails() { find "$tmp/mail" -name 'mail-*' | wc -l | tr -d ' '; }
three() { # exactly the three lines, and nothing under them
  tr -d '\r' <"$1" | sed '1,/^$/d' | awk 'NR == 1 && /^What is broken: ./ {n++} NR == 2 && /^What the customer sees: ./ {n++} NR == 3 && /^What we do: ./ {n++} END { exit !(n == 3 && NR == 3) }'
}
website up 3; website down 2; website up 1; website down 2
expect "two misses in a row, twice, are no outage" '[ "$(mails)" = 0 ]'
website down 1
expect "the third miss in a row sends one mail" '[ "$(mails)" = 1 ]'
expect "with exactly three lines" 'three "$tmp/mail/mail-1"'
expect "it says who asked, and no country" 'grep -q "The call server asked it three times" "$tmp/mail/mail-1"'
expect "to the owner, from the account of the watch" 'grep -q "RCPT TO:<owner@example.test>" "$tmp/mail/mail-1" && grep -q "MAIL FROM:<watch@example.test>" "$tmp/mail/mail-1"'
expect "the subject has the number of the problem" 'grep -Eq "^Subject: \[EchoLedger\] Problem [0-9A-F]{4}: the website does not answer" "$tmp/mail/mail-1"'
website down 90
expect "an outage of an hour and a half is still one mail" '[ "$(mails)" = 1 ]'
expect "and one message on the other way" '[ "$(count "ALERT: the website did not answer 3 times in a row")" = 1 ]'
website up 2; website down 1; website up 2
expect "two answers in a row are not the end of it" '[ "$(mails)" = 1 ]'
website up 1
expect "the third answer in a row says that it is over" '[ "$(mails)" = 2 ] && three "$tmp/mail/mail-2" && grep -q "It works again" "$tmp/mail/mail-2" && grep -q "It lasted 2 hours" "$tmp/mail/mail-2"'
expect "with the same number" '[ "$(grep -Eo "Problem [0-9A-F]{4}" "$tmp/mail/mail-1" | cut -d" " -f2)" = "$(grep -Eo "Over [0-9A-F]{4}" "$tmp/mail/mail-2" | cut -d" " -f2)" ]'
website up 30
expect "and only once" '[ "$(mails)" = 2 ]'
website down 20; website up 3
expect "down again within the hour and up again: nothing is said" '[ "$(mails)" = 2 ]'
website down 60
expect "down again for longer: told an hour after the last mail" '[ "$(mails)" = 3 ]'
website up 3; website trouble 70
expect "a website that says itself that it has trouble is there" '[ "$(mails)" = 4 ]'
touch "$tmp/mail/down"; website page 12
expect "a page of the hosting is a miss, and a mail server that is down takes nothing" '[ "$(mails)" = 4 ]'
rm -f "$tmp/mail/down"; website page 9
expect "the mail is tried again after ten minutes, and goes once" '[ "$(mails)" = 5 ]'
touch "$tmp/mail/down"; website up 5; rm -f "$tmp/mail/down"
expect "the mail that it is over waits for the mail server too" '[ "$(mails)" = 5 ]'
website up 9
expect "and goes once" '[ "$(mails)" = 6 ]'
expect "no password and no address in the journal or in what is kept" '! grep -rqF -e "ecret" -e "example.test" "$tmp/watch.log" "$OPS_STATE" "$sent"'
CURL_CA_BUNDLE="$tmp/cert.pem" bash "$ops/website-watch.sh" --test-mail >/dev/null 2>&1
expect "a test mail for whoever sets it up" '[ "$(mails)" = 7 ] && three "$tmp/mail/mail-7"'
expect "a mail server whose certificate is not trusted gets nothing" '! bash "$ops/website-watch.sh" --test-mail >/dev/null 2>&1 && [ "$(mails)" = 7 ]'
printf 'RELAY_BIND=127.0.0.1:8787\n' >"$tmp/relay.env"; rm -rf "$OPS_STATE"; website down 5
expect "without a website to watch nothing is said" '[ "$(mails)" = 7 ] && [ ! -f "$OPS_STATE/website-problem" ]'
printf 'ALERT_URL=https://alerts.invalid/topic\nALERT_KIND=ntfy\n' >"$OPS_ETC/alert.env"

# Backup: settings in, secrets out, the newest 14 kept.
root="$tmp/root/"
mkdir -p "$root/etc/assist-relay" "$root/etc/nginx/sites-available" "$root/etc/echoledger-ops" "$root/etc/letsencrypt/renewal" \
  "$root/etc/credstore.encrypted" "$root/etc/ssh/sshd_config.d" "$root/opt/assist-relay/releases/abc123"
echo 'RELAY_BIND=127.0.0.1:8787' >"$root/etc/assist-relay/relay.env"
echo 'server {}' >"$root/etc/nginx/sites-available/assist-relay"
echo 'CPU_PCT=80' >"$root/etc/echoledger-ops/ops.env"
echo 'ALERT_URL=https://secret.invalid' >"$root/etc/echoledger-ops/alert.env"
echo 'secret' >"$root/etc/credstore.encrypted/relay_secret"
echo 'key' >"$root/etc/nginx/sites-available/privkey.pem"
echo 'cert = x' >"$root/etc/letsencrypt/renewal/relay.conf"
echo 'binary' >"$root/opt/assist-relay/releases/abc123/assist-relay"
mkdir -p "$root/etc/assist-relay/credstore.encrypted" "$root/etc/assist-relay/.ssh"
echo 'secret' >"$root/etc/assist-relay/credstore.encrypted/relay_secret"
echo 'key' >"$root/etc/assist-relay/.ssh/id_ed25519"
ln -s "$root/opt/assist-relay/releases/abc123" "$root/opt/assist-relay/current"
backup() { BACKUP_ROOT="$root" BACKUP_DIR="$tmp/backups" BACKUP_KEEP=14 bash "$ops/config-backup.sh" >/dev/null 2>&1; }
backup
archive=$(ls "$tmp/backups"/relay-config-*.tar.gz | head -1)
list=$(tar -tzf "$archive")
expect "the backup holds the relay's settings, nginx, ops limits and the current binary" \
  'grep -q etc/assist-relay/relay.env <<<"$list" && grep -q sites-available/assist-relay <<<"$list" && grep -q ops.env <<<"$list" && grep -q releases/abc123 <<<"$list"'
expect "and no secret: no alert.env, credstore, private key" '! grep -Eq "alert.env|credstore|privkey" <<<"$list"'
expect "not even inside a backed-up folder (credstore, .ssh)" '! grep -Eq "credstore|\.ssh|id_ed25519" <<<"$list"'
expect "with its sha256" '(cd "$tmp/backups" && (sha256sum -c "$(basename "$archive").sha256" 2>/dev/null || shasum -a 256 -c "$(basename "$archive").sha256") >/dev/null)'
expect "readable by its owner only" '[ "$(stat -f %Lp "$archive" 2>/dev/null || stat -c %a "$archive")" = 600 ]'
for i in $(seq 1 16); do touch -t "2026010${i:0:1}0000.$(printf %02d "$i")" "$tmp/backups/relay-config-2026010${i}T000000Z.tar.gz" 2>/dev/null || touch "$tmp/backups/relay-config-old$i.tar.gz"; done
backup
expect "only the newest 14 are kept" '[ "$(ls "$tmp/backups"/relay-config-*.tar.gz | wc -l | tr -d " ")" = 14 ]'

echo
[ "$failures" -eq 0 ] && echo "ALL OPS TESTS PASSED" || echo "$failures OPS TEST(S) FAILED"
[ "$failures" -eq 0 ]
