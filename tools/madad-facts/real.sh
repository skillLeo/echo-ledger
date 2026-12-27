#!/bin/sh
# Reads made-up finished calls with the real Claude, the way of the product, and counts what stands in the file of each call at the end.
#
#   sh tools/madad-facts/real.sh short|open|closed <highest cost in US$> [options of real.php, such as --rules=COMMIT]
#
# short: the 40 short calls beside this file. open: the open part of the old calls (OLD_CALLS, else ~/EchoLedgerTeam/locked/old-calls).
# closed: long calls whose answers were written before anything was read or changed for them (CLOSED_CALLS, else ~/EchoLedgerTeam/locked/closed-mx16). Their file
# SEAL has the sum of every sheet: with a sheet changed, added or taken away nothing is read. Only the count is printed. Who looks at single answers opens the set.
# The key comes in MADAD_CLAUDE_TEST_KEY. It is taken out of the environment before anything else starts and goes to the program through a pipe.
# Without a key nothing is asked or paid: the kept answers are read again with the rules of today, or of --rules.
# The highest cost is for everything in the folder of answers, so a second run never pays more on top of it, and no question is paid twice.
# The answers stay outside of the project: REAL_FOLDER, else ~/EchoLedgerTeam/madad-real-answers.
set -eu

key=${MADAD_CLAUDE_TEST_KEY:-}
unset MADAD_CLAUDE_TEST_KEY
which=${1:?short, open or closed}
most=${2:?the highest cost in US\$}
shift 2

here=$(cd "$(dirname "$0")" && pwd)
case $which in
  # A short call needs little room for its answer. So one question can cost at most a tenth of what the product allows, and more of them fit.
  short) sheets="$here/short"; set -- --room=6000 "$@" ;;
  open) sheets="${OLD_CALLS:-$HOME/EchoLedgerTeam/locked/old-calls}" ;;
  closed)
    sheets="${CLOSED_CALLS:-$HOME/EchoLedgerTeam/locked/closed-mx16}"
    (cd "$sheets" && shasum -a 256 -c SEAL >/dev/null 2>&1 && [ "$(ls open | wc -l)" -eq "$(wc -l < SEAL)" ]) || { echo "The sheets in $sheets are not those of their SEAL: nothing was read." >&2; exit 1; }
    echo "Sealed: $(shasum -a 256 < "$sheets/SEAL" | cut -c1-64)" ;;
  *) echo "short, open or closed" >&2; exit 2 ;;
esac
runs="${REAL_FOLDER:-$HOME/EchoLedgerTeam/madad-real-answers}/facts/$which"
mkdir -p "$runs"
chmod 700 "$runs"

printf '%s' "$key" | php -d memory_limit=1G "$here/real.php" "$sheets" "$runs" "--most=$most" "$@" > "$runs/last-run.txt" || { cat "$runs/last-run.txt"; exit 1; }
cat "$runs/last-run.txt"
read=$(tail -n 1 "$runs/last-run.txt")
[ ! -f "$read" ] || node "$here/end.mjs" "$sheets" "$read"
