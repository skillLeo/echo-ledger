#!/usr/bin/env bash
# Which crates of services/madad-* a push tests, and which of them share a machine: the matrix of madad-crates.yml, as
# [{"name":"madad-say, madad-sound","crates":"madad-say madad-sound"},…], or [] when no crate has to run.
#
# Every crate had a machine of its own on every push: 14 jobs of a minute, half of it spent on the checkout, in the line
# before everything else. Now the push of a working branch tests the crates it changes itself and those built with them.
# All of them run on madad/main, on a joined branch and by hand (ALL=true), when a file outside of the crates that they
# read changed, and whenever there is nothing to compare with.
set -euo pipefail

all=''
for file in services/madad-*/Cargo.toml; do
  if [ -f "$file" ]; then crate=${file%/Cargo.toml}; all="$all ${crate#services/}"; fi
done
# No crate at all is a mistake in this file or a folder that was renamed, not a green run.
[ -n "$all" ] || { echo "No crate found in services/madad-*" >&2; exit 1; }

# Where the branch left the others: the nearest of madad/main and the joined branches, so that what it only took in from
# them is not counted as its own. One that holds this commit already says nothing about it.
near=''
if [ "${ALL:-}" != true ]; then
  head=$(git rev-parse HEAD)
  fewest=''
  for ref in origin/madad/main $(git for-each-ref --format='%(refname:short)' 'refs/remotes/origin/ci/madad-[0-9]*'); do
    base=$(git merge-base HEAD "$ref" 2> /dev/null) || continue
    [ "$base" != "$head" ] || continue
    count=$(git rev-list --count "$base..HEAD")
    if [ -z "$fewest" ] || [ "$count" -lt "$fewest" ]; then fewest=$count; near=$base; fi
  done
fi

if [ -z "$near" ] || ! git diff --quiet "$near" HEAD -- .github/workflows/madad-crates.yml .github/scripts/madad-crates.sh \
  .github/scripts/each-crate.sh tools/madad-pretend-call tools/madad-pretend-engines docs/madad-samples docs/MADAD_CONTRACT.md docs/MADAD_PACK.md \
  desktop/src/lib/devanagari.ts desktop/src/lib/devanagari.test.ts web/resources/madad/facts; then
  wanted=$all
else
  own=" $(git diff --name-only "$near" HEAD -- services | cut -d/ -f2 | sort -u | tr '\n' ' ') "
  wanted=''
  for crate in $all; do
    case "$own" in *" $crate "*) wanted="$wanted $crate" ;; esac
  done
  # And every crate that is built with one of them: "<crate> <one it is built with>", a line for each.
  needs=$(grep -HoE 'path *= *"\.\./madad-[a-z0-9-]+' services/madad-*/Cargo.toml | sed -E 's|^services/([^/]+)/.*/|\1 |' || true)
  grown=true
  while [ "$grown" = true ]; do
    grown=false
    while read -r crate need; do
      case " $wanted " in *" $crate "*) continue ;; esac
      case " $wanted " in *" $need "*) wanted="$wanted $crate"; grown=true ;; esac
    done <<< "$needs"
  done
  echo "Changed since $near, with what is built with it:${wanted:- nothing}" >&2
fi

# Seconds of tests, clippy and speed in a green run (25 Dec 2026). A machine takes crates for about 200 of them; its
# checkout and its Rust are 35 more. A crate that is not named here counts as 60.
seconds() {
  case $1 in
    madad-engines) echo 185 ;;
    madad-say | madad-agreed) echo 75 ;;
    madad-answers | madad-checks | madad-core | madad-record) echo 45 ;;
    madad-missed | madad-sound | madad-translate) echo 35 ;;
    madad-days) echo 12 ;;
    madad-file) echo 3 ;;
    *) echo 60 ;;
  esac
}
for crate in $wanted; do echo "$(seconds "$crate") $crate"; done | sort -k1,1nr -k2,2 | awk '
  {
    for (i = 1; i <= n; i++) if (sum[i] + $1 <= 200) break
    if (i > n) n = i
    sum[i] += $1
    list[i] = list[i] (list[i] == "" ? "" : " ") $2
  }
  END {
    printf "["
    for (i = 1; i <= n; i++) {
      name = list[i]
      gsub(/ /, ", ", name)
      printf "%s{\"name\":\"%s\",\"crates\":\"%s\"}", (i > 1 ? "," : ""), name, list[i]
    }
    print "]"
  }'
