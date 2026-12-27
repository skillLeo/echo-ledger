#!/bin/sh
# Which tests a run makes: what was asked for by hand (ONLY, CALLS, MINUTES), else the lines "only: …", "calls: …" and "minutes: …"
# of build.txt, else the usual ones. Letters and commas, or digits, only: the answer goes into the workflow's own values.
#   sh which.sh build.txt
set -eu
choose() {
  chosen=${2:-$(sed -n "s/^$1: *//p" "$file" | tr -d '\r' | head -1)}
  chosen=${chosen:-$3}
  case "$chosen" in *[!$4]*) echo "$1: only $5" >&2; exit 1 ;; esac
  echo "$1=$chosen"
}
file=$1
choose only "${ONLY:-}" plain,typing,clock,killed,changes,screen,narrow,busy,shared a-z, "letters and commas"
choose calls "${CALLS:-}" headset,held,server a-z, "letters and commas"
# How long "calls: long" records, and how long the window alone stands beside it.
choose minutes "${MINUTES:-}" 180 0-9 digits
