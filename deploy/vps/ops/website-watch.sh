#!/usr/bin/env bash
# Every minute (echoledger-website-watch.timer): this server asks the website whether it is alive, because a website that is
# down cannot say so itself. The website watches this server in the same way (App\Services\Assist\RelayWatch). Three misses in
# a row are a problem: one mail in three lines. Three answers in a row end it: one mail more. When both servers are down
# nobody can say it (docs/runbooks/MONITORING.md).
#
# Alive is the website's own answer at /health/php, {"ok":true} or {"ok":false}: with false it is there, and tells of its
# trouble itself. Anything else is a miss: no answer, an error, the hosting's own page, maintenance.
#
#   website-watch.sh               the timer's run
#   website-watch.sh --test-mail   sends one mail that says it is a test, to try the settings
set -uo pipefail
here=$(dirname "$(readlink -f "$0" 2>/dev/null || echo "$0")")
# shellcheck source=alert.sh
. "$here/alert.sh"

IN_A_ROW=3
RETRY_SECONDS=600      # a mail that did not go is tried again after this long
REPEAT_SECONDS=3600    # broken again after it was over: told an hour after the last mail at the earliest
RELAY_ENV=${RELAY_ENV:-/etc/assist-relay/relay.env}
row="$OPS_STATE/website-row"           # "ok 2" or "miss 2": the last answer, and how often in a row
problem="$OPS_STATE/website-problem"   # while there is one: its number, since when, told or not (1 or 0), last try
last="$OPS_STATE/website-last-mail"
mkdir -p "$OPS_STATE"

if [ "${1:-}" = --test-mail ]; then
  if ops_mail "Test: the server in Malaysia can send mails" "Nothing. This is a test." "Nothing." "Nothing. The watch on the website can reach you."; then
    echo "The test mail was sent."
    exit 0
  fi
  echo "The test mail was not sent: see journalctl -t echoledger-ops" >&2
  exit 1
fi

# The website is where the relay's server is, unless ops.env names another address.
url=${WEBSITE_URL:-$(sed -n 's/^RELAY_SERVER_URL=//p' "$RELAY_ENV" 2>/dev/null | tail -1 | tr -d "\"'")}
[ -n "$url" ] || exit 0   # nothing to watch: check.sh says so

now=${NOW:-$(date +%s)}
whole() { case "${1:-}" in ''|*[!0-9]*) echo 0 ;; *) echo "$1" ;; esac; }
lasted() {
  local minutes=$(( ($1 + 30) / 60 )) n unit
  if [ "$minutes" -lt 90 ]; then n=$(( minutes > 0 ? minutes : 1 )); unit=minute
  elif [ "$minutes" -lt 2880 ]; then n=$(( (minutes + 30) / 60 )); unit=hour
  else n=$(( (minutes + 720) / 1440 )); unit=day; fi
  [ "$n" -eq 1 ] && echo "1 $unit" || echo "$n ${unit}s"
}
# keep <file> <text>: whole or not at all, so a full disk or a crash never leaves half a line.
keep() { printf '%s\n' "$2" >"$1.new" && mv -f "$1.new" "$1"; }

answer=$(curl -q -sS -m 10 --connect-timeout 5 -H 'Accept: application/json' -H 'Cache-Control: no-cache' "${url%/}/health/php" 2>/dev/null | head -c 200)
case "$answer" in '{"ok":true}'|'{"ok":false}') saw=ok ;; *) saw=miss ;; esac

was='' times=0
[ -f "$row" ] && read -r was times <"$row"
times=$(whole "$times")
[ "$was" = "$saw" ] && times=$(( times + 1 )) || times=1
[ "$times" -gt "$IN_A_ROW" ] && times=$IN_A_ROW
keep "$row" "$saw $times"
[ "$saw" = ok ] || ops_log "the website did not answer ($times in a row)"
[ "$times" -ge "$IN_A_ROW" ] || exit 0

number='' since=0 told=0 tried=0
[ -f "$problem" ] && read -r number since told tried <"$problem"
since=$(whole "$since") told=$(whole "$told") tried=$(whole "$tried")
due() { [ $(( now - tried )) -ge "$RETRY_SECONDS" ]; }

if [ "$saw" = miss ]; then
  alert website firing "the website did not answer $IN_A_ROW times in a row"
  if [ -z "$number" ]; then
    number=$(od -An -N2 -tx1 /dev/urandom | tr -d ' \n' | tr 'a-f' 'A-F')
    since=$now told=0 tried=0
    keep "$problem" "$number $since $told $tried"
  fi
  before=$(whole "$(cat "$last" 2>/dev/null)")
  if [ "$told" -eq 0 ] && due && [ $(( now - before )) -ge "$REPEAT_SECONDS" ]; then
    keep "$problem" "$number $since 0 $now"
    if ops_mail "Problem $number: the website does not answer" \
      "The website does not answer. The server in Malaysia asked it three times." \
      "The website does not open, and the apps cannot send or load anything. New recordings stay on the person's device and are sent later." \
      "We bring the website back and look for the cause."; then
      keep "$problem" "$number $since 1 0"
      keep "$last" "$now"
    fi
  fi
  exit 0
fi

alert website ok "the website answers"
[ -n "$number" ] || exit 0
if [ "$told" -eq 0 ]; then
  rm -f "$problem"   # over before anybody was told: nothing to say
elif due; then
  keep "$problem" "$number $since 1 $now"
  if ops_mail "Over $number: the website does not answer" \
    "Nothing any more. It was: The website did not answer." "It works again." "Nothing more to do. It lasted $(lasted $(( now - since )))."; then
    rm -f "$problem"
    keep "$last" "$now"
  fi
fi
exit 0
