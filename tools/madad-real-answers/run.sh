#!/bin/sh
# Plays the made-up calls of services/assist-relay/tests/real with the real Claude: which model takes the best first look, and which
# one writes the best sentence. What it does and how it counts stands in services/assist-relay/tests/real_answers.rs.
#
#   sh tools/madad-real-answers/run.sh <how many calls> <highest cost in US$> [en, refused]
#
# The key comes in MADAD_CLAUDE_TEST_KEY. It is taken out of the environment before anything else starts and goes to the program
# through a pipe. Without a key only the answers that are already in the file are counted, and nothing is asked or paid.
# The highest cost is for everything in the file of answers, so a second run never pays more on top of it.
# The answers and the report are kept outside of the project: REAL_FOLDER, else ~/EchoLedgerTeam/madad-real-answers.
set -eu

key=${MADAD_CLAUDE_TEST_KEY:-}
unset MADAD_CLAUDE_TEST_KEY
calls=${1:?how many calls}
most=${2:?the highest cost in US\$}

cd "$(dirname "$0")/../../services/assist-relay"
export REAL_CALLS="$calls" REAL_MOST_USD="$most" REAL_LANG="${3:-en}" REAL_KEY=pipe
export REAL_FOLDER="${REAL_FOLDER:-$HOME/EchoLedgerTeam/madad-real-answers}"
export CARGO_INCREMENTAL=0
[ -d /opt/homebrew/opt/rustup/bin ] && export PATH="/opt/homebrew/opt/rustup/bin:$PATH"

cargo test --locked --quiet --test real_answers --no-run
printf '%s' "$key" | cargo test --locked --quiet --test real_answers ask_the_real_claude -- --ignored --nocapture
