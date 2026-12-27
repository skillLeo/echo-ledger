#!/usr/bin/env bash
# One command in the folder of every crate in $CRATES. It goes on when one fails: the failed crates are named at the end,
# and the step is red.
#   CRATES="madad-say madad-sound" bash .github/scripts/each-crate.sh [--with tests/speed.rs] <command> …
#   --with: only in a crate that has this file
set -uo pipefail
with=''
if [ "${1:-}" = --with ]; then with=$2; shift 2; fi
if [ -z "${CRATES:-}" ] || [ $# -eq 0 ]; then echo "Which crates (CRATES), and which command?" >&2; exit 2; fi
red=''
for crate in $CRATES; do
  crate=${crate#services/}
  if [ -n "$with" ] && [ ! -f "services/$crate/$with" ]; then continue; fi
  echo "::group::$crate: $*"
  (cd "services/$crate" && "$@") || red="$red $crate"
  echo '::endgroup::'
done
for crate in $red; do echo "::error title=$crate::services/$crate: $* failed"; done
[ -z "$red" ]
