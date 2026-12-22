#!/usr/bin/env bash
# Checks the nginx settings docs/DEPLOY_VPS.md gives for the console (SW-12): nginx adds no Referrer-Policy of its own
# (the app sends one on every page, no-referrer where the address holds a secret, and a second header from nginx would
# win over it), and nginx does not show its version.
#
#   deploy/tests/test-vps-guide.sh
set -euo pipefail

guide="$(cd "$(dirname "$0")/../.." && pwd)/docs/DEPLOY_VPS.md"
# Only the lines inside code blocks of the "## Nginx" section: what an admin copies into nginx.
config=$(awk '/^## Nginx/{on=1; next} on && /^## /{on=0} on' "$guide" | awk '/^```/{inside=!inside; next} inside')
failures=0
fail() { echo "FAIL: $*"; failures=$((failures + 1)); }

[ -n "$config" ] || fail "no nginx settings found under \"## Nginx\" in $guide"
if grep -qiE '^[[:space:]]*(add_header|more_set_headers)[[:space:]]+"?Referrer-Policy' <<<"$config"; then
  fail "the nginx settings add a Referrer-Policy: it would override the app's no-referrer on invitation, share and request-link pages"
else
  echo "ok: nginx adds no Referrer-Policy"
fi
if grep -qE '^[[:space:]]*server_tokens[[:space:]]+off;' <<<"$config"; then
  echo "ok: server_tokens off"
else
  fail "the nginx settings do not turn server_tokens off: nginx shows its version"
fi

if [ "$failures" != 0 ]; then echo "$failures FAILED"; exit 1; fi
echo "ALL PASSED"
