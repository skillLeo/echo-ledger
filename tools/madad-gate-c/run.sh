#!/bin/sh
# Plays a set of short talks with their right answers through the running relay and counts the cards of Madad (gate C).
# What it does and how it counts stands in services/assist-relay/tests/gate_c.rs.
#
#   sh tools/madad-gate-c/run.sh <folder of the set> <nobody, sheet, literal or real> <highest cost in US$>
#
# sheet: the first look of the sheet. literal: the same with "part" where the sheet calls a deposit so.
#
# GATE_EVERY=20      only each 20th row: a small run before the big one
# GATE_LIVE=yes      an answer takes as long as it really took, as in a call
# GATE_WRITES=ready  with the ready sentences of the code at each card, and more by "Say it another way": as people have it
# GATE_WRITES=cards  with the sentence of the model at each card. yes: and with "Help me" behind the last line, which people do not have today
# GATE_ROWS="a b"    only these rows, in this order
# GATE_LANES=4       so many talks at the same moment
# GATE_MODEL=haiku-5.5-thinks  another model takes the first look (the names stand in tests/real/mod.rs)
# GATE_DARES=yes     the first look without "when you are not sure, take none"
#
# The key comes in MADAD_CLAUDE_TEST_KEY. It is taken out of the environment before anything else starts and goes to the program
# through a pipe. Without a key only the answers that are already in the file are counted, and nothing is asked or paid.
# The highest cost is for everything in the file of answers, so a second run never pays more on top of it.
# Only numbers and the ids of rows are printed. The answers are kept outside of the project: REAL_FOLDER/gate-c.
set -eu

key=${MADAD_CLAUDE_TEST_KEY:-}
unset MADAD_CLAUDE_TEST_KEY
export GATE_SET="${1:?the folder of the set}" GATE_LOOKS="${2:?nobody, sheet, literal or real}" REAL_MOST_USD="${3:?the highest cost in US\$}" REAL_KEY=pipe

cd "$(dirname "$0")/../../services/assist-relay"
export REAL_FOLDER="${REAL_FOLDER:-$HOME/EchoLedgerTeam/madad-real-answers}"
export CARGO_INCREMENTAL=0
[ -d /opt/homebrew/opt/rustup/bin ] && export PATH="/opt/homebrew/opt/rustup/bin:$PATH"

cargo test --locked --quiet -j 3 --test gate_c --no-run
printf '%s' "$key" | cargo test --locked --quiet -j 3 --test gate_c play_the_set -- --exact --ignored --nocapture
