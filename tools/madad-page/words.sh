#!/bin/sh
# Lets the real Claude write an owner's typed words in the other language of a page, the way of the product, and counts what does not say the same.
#
#   sh tools/madad-page/words.sh <highest cost in US$> [--only=en-ar,ur-en]
#
# Ten invented lines in six directions. The key comes in MADAD_CLAUDE_TEST_KEY. It is taken out of the environment before anything else starts and
# goes to the program through a pipe. Without a key nothing is asked or paid: the kept answers are counted again with the rules of today.
# The highest cost is for everything in the folder of answers, and no question is paid twice.
# The answers stay outside of the project: REAL_FOLDER, else ~/EchoLedgerTeam/madad-real-answers.
set -eu

key=${MADAD_CLAUDE_TEST_KEY:-}
unset MADAD_CLAUDE_TEST_KEY
most=${1:?the highest cost in US\$}
shift

here=$(cd "$(dirname "$0")" && pwd)
runs="${REAL_FOLDER:-$HOME/EchoLedgerTeam/madad-real-answers}/page/words"
mkdir -p "$runs"
chmod 700 "$runs"
printf '%s' "$key" | php -d memory_limit=1G "$here/words.php" "$runs" "--most=$most" "$@"
