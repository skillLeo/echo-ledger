#!/bin/sh
# Writes and checks the page of made-up finished calls with the real Claude, the way of the product, and counts what is wrong or missing.
#
#   sh tools/madad-page/real.sh short|open|closed|both <highest cost in US$> [--only=ID,ID] [--languages=ar,en]
#
# short: the 40 short calls of tools/madad-facts. open: the open part of the old calls (OLD_CALLS, else ~/EchoLedgerTeam/locked/old-calls).
# closed: long calls that nobody who writes these rules has read (CLOSED_CALLS, else ~/EchoLedgerTeam/locked/closed-3). Their file SEAL has the
# sum of every sheet: with one changed, added or taken away nothing is asked. Only numbers are printed. Who looks at a single answer opens the set.
# both: no calls, only whether the second reader sees that two languages of a line do not say the same (invented rows: both.json and the marked
# ones of web/tests/Unit/Madad/Agreed/Support/draft_cases.json).
# The key comes in MADAD_CLAUDE_TEST_KEY. It is taken out of the environment before anything else starts and goes to the program through a pipe.
# Without a key nothing is asked or paid: the kept answers are counted again with the rules of today.
# The highest cost is for everything in the folder of answers, so a second run never pays more on top of it, and no question is paid twice.
# The answers stay outside of the project: REAL_FOLDER, else ~/EchoLedgerTeam/madad-real-answers.
set -eu

key=${MADAD_CLAUDE_TEST_KEY:-}
unset MADAD_CLAUDE_TEST_KEY
which=${1:?short, open, closed or both}
most=${2:?the highest cost in US\$}
shift 2

here=$(cd "$(dirname "$0")" && pwd)
case $which in
  short) sheets="$here/../madad-facts/short" ;;
  open) sheets="${OLD_CALLS:-$HOME/EchoLedgerTeam/locked/old-calls}" ;;
  closed)
    sheets="${CLOSED_CALLS:-$HOME/EchoLedgerTeam/locked/closed-3}"
    (cd "$sheets" && shasum -a 256 -c SEAL >/dev/null 2>&1 && [ "$(ls open | wc -l)" -eq "$(wc -l < SEAL)" ]) || { echo "The sheets in $sheets are not those of their SEAL: nothing was asked." >&2; exit 1; }
    echo "Sealed: $(shasum -a 256 < "$sheets/SEAL" | cut -c1-64)"
    set -- --numbers=1 "$@" ;;
  both)
    sheets="$here/../madad-facts/short"
    set -- --both=1 "$@" ;;
  *) echo "short, open, closed or both" >&2; exit 2 ;;
esac
runs="${REAL_FOLDER:-$HOME/EchoLedgerTeam/madad-real-answers}/page/$which"
mkdir -p "$runs"
chmod 700 "$runs"
printf '%s' "$key" | php -d memory_limit=1G "$here/real.php" "$sheets" "$runs" "--most=$most" "$@"
