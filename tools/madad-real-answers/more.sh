#!/bin/sh
# Two things that were only measured with a pretend model, once with the real one. How they count stands in the files named here.
#
#   sh tools/madad-real-answers/more.sh missed <highest cost in US$>   "What did I miss?": services/assist-relay/tests/real/minutes.rs
#   sh tools/madad-real-answers/more.sh web <highest cost in US$>      questions to the web: services/assist-relay/tests/real/public.rs
#                                                                      REAL_WEB=haiku-5.5 or opus-5.5: only this model
#
# The key comes in MADAD_CLAUDE_TEST_KEY. It is taken out of the environment before anything else starts and goes to the program
# through a pipe. Without a key only the answers that are already in the file are counted, and nothing is asked or paid.
# The highest cost is for everything in the file of answers, so a second run never pays more on top of it.
# At most 4 questions are on their way at the same time.
# The answers and the report are kept outside of the project: REAL_FOLDER, else ~/EchoLedgerTeam/madad-real-answers.
set -eu

key=${MADAD_CLAUDE_TEST_KEY:-}
unset MADAD_CLAUDE_TEST_KEY
case ${1:-} in
  missed) program=minutes::play_the_minutes ;;
  web) program=public::ask_the_web ;;
  *) echo "missed or web" >&2; exit 2 ;;
esac
export REAL_MOST_USD="${2:?the highest cost in US\$}" REAL_KEY=pipe

cd "$(dirname "$0")/../../services/assist-relay"
export REAL_FOLDER="${REAL_FOLDER:-$HOME/EchoLedgerTeam/madad-real-answers}"
export CARGO_INCREMENTAL=0
[ -d /opt/homebrew/opt/rustup/bin ] && export PATH="/opt/homebrew/opt/rustup/bin:$PATH"

cargo test --locked --quiet --test real_more --no-run
printf '%s' "$key" | cargo test --locked --quiet --test real_more "$program" -- --exact --ignored --nocapture
