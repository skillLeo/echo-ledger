#!/usr/bin/env bash
# Shared by the ops checks on the relay VPS (deploy/vps/README.md). Sourced, not run.
#
# alert <key> <firing|ok> <message>
#   Writes the message to the journal (tag echoledger-ops) and, when /etc/echoledger-ops/alert.env sets ALERT_URL, posts it
#   there. A condition is told once when it starts and once when it clears, never every few minutes in between: its state
#   lives in $OPS_STATE/<key>. Messages hold the host, the check and numbers only: never anything a person said or typed,
#   no tokens, no keys.
#
# alert.env (root only, 0600; never in the repo):
#   ALERT_URL=https://ntfy.sh/<a long random topic>      or a Slack / Discord incoming webhook
#   ALERT_KIND=ntfy | slack | discord                    (ntfy by default: the message as the body)
#   ALERT_MAIL_URL, ALERT_MAIL_USER, ALERT_MAIL_PASSWORD, ALERT_MAIL_FROM, ALERT_MAIL_TO: the mails of website-watch.sh

OPS_ETC=${OPS_ETC:-/etc/echoledger-ops}
OPS_STATE=${OPS_STATE:-/var/lib/echoledger-ops}
ALERT_URL=""
ALERT_KIND=ntfy
# shellcheck disable=SC1091
[ -r "$OPS_ETC/alert.env" ] && . "$OPS_ETC/alert.env"
# shellcheck disable=SC1091
[ -r "$OPS_ETC/ops.env" ] && . "$OPS_ETC/ops.env"

ops_log() {
  if command -v logger >/dev/null 2>&1 && [ -z "${OPS_NO_JOURNAL:-}" ]; then
    logger -t echoledger-ops -- "$*"
  else
    echo "echoledger-ops: $*" >&2
  fi
}

ops_send() {
  local text="$1" body type
  [ -n "${ALERT_URL:-}" ] || return 0
  case "${ALERT_KIND:-ntfy}" in
    slack) type=application/json; body=$(jq -cn --arg t "$text" '{text: $t}') ;;
    discord) type=application/json; body=$(jq -cn --arg t "$text" '{content: $t}') ;;
    *) type=text/plain; body="$text" ;;
  esac
  if [ -n "${ALERT_CMD:-}" ]; then
    # Tests: hand the message to a command instead of the network.
    printf '%s' "$body" | $ALERT_CMD >/dev/null
    return 0
  fi
  curl -fsS -m 10 --retry 2 -H "Content-Type: $type" --data-binary "$body" "$ALERT_URL" >/dev/null 2>&1 \
    || ops_log "alert not delivered (the alert URL did not answer)"
}

alert() {
  local key="$1" state="$2" message="$3" file before host
  file="$OPS_STATE/$key"
  before=$( [ -f "$file" ] && cat "$file" || echo ok )
  host=$(hostname -s 2>/dev/null || hostname)
  mkdir -p "$OPS_STATE"
  if [ "$state" = firing ]; then
    if [ "$before" != firing ]; then
      echo firing >"$file"
      ops_log "ALERT $key: $message"
      ops_send "[$host] ALERT: $message"
    fi
  elif [ "$before" = firing ]; then
    echo ok >"$file"
    ops_log "RECOVERED $key: $message"
    ops_send "[$host] OK again: $message"
  fi
}

# ops_mail <subject> <what is broken> <what the customer sees> <what we do>
#   One mail in three lines, the same as the website's own alarms, over SMTP with curl. 0 only when the mail server took it.
#   The settings stand in alert.env (deploy/vps/README.md, "The mail of the watch"), the password never in the process list:
#   curl reads it from its standard input.
ops_mail_ready() {
  [ -n "${ALERT_MAIL_URL:-}" ] && [ -n "${ALERT_MAIL_FROM:-}" ] && [ -n "${ALERT_MAIL_TO:-}" ]
}

ops_mail() {
  local subject="$1" file result quoted
  if ! ops_mail_ready; then
    ops_log "no mail sent: ALERT_MAIL_URL, ALERT_MAIL_FROM or ALERT_MAIL_TO is not set"
    return 1
  fi
  case "$ALERT_MAIL_URL" in
    smtps://*|smtp://*) ;;
    *) ops_log "no mail sent: ALERT_MAIL_URL must begin with smtps:// or smtp://"; return 1 ;;
  esac
  file=$(mktemp "$OPS_STATE/mail.XXXXXX") || return 1
  {
    printf 'From: EchoLedger <%s>\r\nTo: <%s>\r\nSubject: [EchoLedger] %s\r\n' "$ALERT_MAIL_FROM" "$ALERT_MAIL_TO" "$subject"
    printf 'Date: %s\r\nMessage-ID: <%s.%s@%s>\r\n' "$(LC_ALL=C date -u '+%a, %d %b %Y %H:%M:%S +0000')" "$(date +%s)" "$$" "${ALERT_MAIL_FROM##*@}"
    printf 'MIME-Version: 1.0\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n'
    printf 'What is broken: %s\r\nWhat the customer sees: %s\r\nWhat we do: %s\r\n' "$2" "$3" "$4"
  } >"$file"
  # --ssl-reqd: smtp:// has to change to TLS before the password goes out, or nothing is sent.
  {
    if [ -n "${ALERT_MAIL_USER:-}" ]; then
      quoted=$(printf '%s' "$ALERT_MAIL_USER:${ALERT_MAIL_PASSWORD:-}" | sed 's/[\\"]/\\&/g')
      printf 'user = "%s"\n' "$quoted"
    fi
  } | curl -q -sS -m 30 --connect-timeout 10 --ssl-reqd -K - --url "$ALERT_MAIL_URL" \
    --mail-from "$ALERT_MAIL_FROM" --mail-rcpt "$ALERT_MAIL_TO" --upload-file "$file" >/dev/null 2>&1
  result=$?
  rm -f "$file"
  [ "$result" -eq 0 ] || ops_log "the mail did not go (curl says $result): it is tried again"
  return "$result"
}
