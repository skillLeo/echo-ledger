#!/bin/sh
# Two more things of the product, once with the real Claude, and counted. How: more.php.
#
#   sh tools/madad-facts/more.sh before <highest cost in US$> [options of more.php]   ten questions of the page before a call: how many sentences pass the check, and what one costs
#   sh tools/madad-facts/more.sh papers <highest cost in US$> [options of more.php]   the papers of the open part of the old calls (OLD_CALLS, else ~/EchoLedgerTeam/locked/old-calls)
#   sh tools/madad-facts/more.sh papers-2 <highest cost in US$> [options of more.php] the papers that nobody who builds has seen (NEW_PAPERS, else ~/EchoLedgerTeam/locked/papers-2): only numbers are printed
#
# The key comes in MADAD_CLAUDE_TEST_KEY. It is taken out of the environment before anything else starts and goes to the program through a pipe.
# Without a key nothing is asked or paid: the kept answers are counted again.
# The highest cost is for everything in the folder of answers, so a second run never pays more on top of it, and no question is paid twice.
# The answers stay outside of the project: REAL_FOLDER, else ~/EchoLedgerTeam/madad-real-answers.
set -eu

key=${MADAD_CLAUDE_TEST_KEY:-}
unset MADAD_CLAUDE_TEST_KEY
which=${1:?before, papers or papers-2}
most=${2:?the highest cost in US\$}
shift 2

here=$(cd "$(dirname "$0")" && pwd)
runs="${REAL_FOLDER:-$HOME/EchoLedgerTeam/madad-real-answers}/$which"
sheets="${OLD_CALLS:-$HOME/EchoLedgerTeam/locked/old-calls}"
mkdir -p "$runs"
# What somebody who does not build said of the facts that no answer knows (papers.mjs --more).
judged=--none; [ -f "$runs/judged.json" ] && judged="--more=$runs/judged.json"
chmod 700 "$runs"
case $which in
  before) printf '%s' "$key" | php -d memory_limit=1G "$here/more.php" before "$runs" "--most=$most" "$@" ;;
  papers)
    printf '%s' "$key" | php -d memory_limit=1G "$here/more.php" papers "$runs" "$sheets" "--most=$most" "$@"
    node "$here/papers.mjs" "$sheets" "$runs/read.json" "$judged" > "$runs/report.txt"
    cat "$runs/report.txt" ;;
  papers-2)
    sheets="${NEW_PAPERS:-$HOME/EchoLedgerTeam/locked/papers-2}"
    printf '%s' "$key" | php -d memory_limit=1G "$here/more.php" papers "$runs" "$sheets" "--most=$most" "$@" 2> /dev/null
    node "$here/papers.mjs" "$sheets" "$runs/read.json" --counts "$judged" > "$runs/report.txt"
    cat "$runs/report.txt" ;;
  *) echo "before, papers or papers-2" >&2; exit 2 ;;
esac
