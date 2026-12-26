#!/bin/sh
# Writes and checks the page of made-up finished calls with the real Claude, the way of the product, and counts what is wrong or missing.
#
#   sh tools/madad-page/real.sh short|open <highest cost in US$> [--only=ID,ID] [--languages=ar,en]
#
# short: the 40 short calls of tools/madad-facts. open: the open part of the old calls (OLD_CALLS, else ~/EchoLedgerTeam/locked/old-calls).
# The key comes in MADAD_CLAUDE_TEST_KEY. It is taken out of the environment before anything else starts and goes to the program through a pipe.
# Without a key nothing is asked or paid: the kept answers are counted again with the rules of today.
# The highest cost is for everything in the folder of answers, so a second run never pays more on top of it, and no question is paid twice.
# The answers stay outside of the project: REAL_FOLDER, else ~/EchoLedgerTeam/madad-real-answers.
set -eu

key=${MADAD_CLAUDE_TEST_KEY:-}
unset MADAD_CLAUDE_TEST_KEY
which=${1:?short or open}
most=${2:?the highest cost in US\$}
shift 2

here=$(cd "$(dirname "$0")" && pwd)
case $which in
  short) sheets="$here/../madad-facts/short" ;;
  open) sheets="${OLD_CALLS:-$HOME/EchoLedgerTeam/locked/old-calls}" ;;
  *) echo "short or open" >&2; exit 2 ;;
esac
runs="${REAL_FOLDER:-$HOME/EchoLedgerTeam/madad-real-answers}/page/$which"
mkdir -p "$runs"
chmod 700 "$runs"
printf '%s' "$key" | php -d memory_limit=1G "$here/real.php" "$sheets" "$runs" "--most=$most" "$@"
