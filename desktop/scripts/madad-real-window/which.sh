#!/bin/sh
# Which tests a run makes: what was asked for by hand (ONLY, CALLS), else the lines "only: …" and "calls: …" of build.txt, else
# the usual ones. Letters and commas only: the answer goes into the workflow's own values.
#   sh which.sh build.txt
set -eu
choose() {
  chosen=${2:-$(sed -n "s/^$1: *//p" "$file" | tr -d '\r' | head -1)}
  chosen=${chosen:-$3}
  case "$chosen" in *[!a-z,]*) echo "$1: only letters and commas" >&2; exit 1 ;; esac
  echo "$1=$chosen"
}
file=$1
choose only "${ONLY:-}" plain,typing,clock,killed,screen,narrow,busy,shared
choose calls "${CALLS:-}" headset,held,server
