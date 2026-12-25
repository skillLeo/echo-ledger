#!/bin/sh
# Runs the built Mac app's smoke test (src-tauri/src/smoke.rs): the app starts against a temporary folder with no
# account, opens its windows, waits until they are ready, quits and exits 0. The test fails on a non-zero exit, on a
# hang past the limit, and on a new EchoLedger crash report in ~/Library/Logs/DiagnosticReports.
# Outside CI (a build about to be installed) the app must first pass check-mac-signature.sh --pinned (D-168): macOS
# keeps the microphone, system audio and Screen Recording for the pinned certificate's app only, and gives any other
# build silent buffers while EchoLedger still thinks it may record. CI checks its own builds' signatures in their own step
# (branch builds are ad hoc on purpose), so there GITHUB_ACTIONS=true skips this.
# The words of a third argument are handed to the app: --call-window runs the call window's own test (overlay/call) instead,
# and with '--stands 60 --words 3000' behind it that window is measured (src-tauri/src/smoke/words.rs).
#   sh desktop/scripts/smoke-mac.sh path/to/EchoLedger.app [seconds] ['--call-window ...']
set -u
APP=${1:?usage: smoke-mac.sh path/to/EchoLedger.app [seconds]}
LIMIT=${2:-180}
MORE=${3:-}
REPORTS="$HOME/Library/Logs/DiagnosticReports"
BINARY="$APP/Contents/MacOS/$(/usr/libexec/PlistBuddy -c 'Print :CFBundleExecutable' "$APP/Contents/Info.plist")"
WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT

if [ "${GITHUB_ACTIONS:-}" != "true" ]; then
  if ! sh "$(dirname "$0")/check-mac-signature.sh" "$APP" --pinned; then
    echo "Smoke test failed: $APP is not signed with the pinned EchoLedger certificate, so macOS would give it silence from the microphone and system audio (docs/SIGNING.md). Build it with scripts/release-mac.sh, or check it with: sh scripts/check-mac-signature.sh <app> --pinned"
    exit 1
  fi
fi

mkdir -p "$REPORTS"
ls -1 "$REPORTS" | sort > "$WORK/before"

# shellcheck disable=SC2086 # several words
"$BINARY" --smoke-test $MORE > "$WORK/log" 2>&1 &
PID=$!
WAITED=0
while kill -0 "$PID" 2>/dev/null; do
  if [ "$WAITED" -ge "$LIMIT" ]; then
    kill -9 "$PID" 2>/dev/null
    wait "$PID" 2>/dev/null
    cat "$WORK/log"
    echo "Smoke test failed: the app was still running after $LIMIT s."
    exit 1
  fi
  sleep 1
  WAITED=$((WAITED + 1))
done
wait "$PID"
CODE=$?
cat "$WORK/log"

# The crash reporter writes a moment after the process died. After an abort (134) or another signal it says where, so it
# is waited for longer.
sleep 5
WAITED_FOR_REPORT=5
while [ "$CODE" -gt 128 ] && [ "$WAITED_FOR_REPORT" -lt "${REPORT_LIMIT:-60}" ]; do
  ls -1 "$REPORTS" | sort | comm -13 "$WORK/before" - | grep -qiE 'echoledger' && break
  sleep 5
  WAITED_FOR_REPORT=$((WAITED_FOR_REPORT + 5))
done
ls -1 "$REPORTS" | sort > "$WORK/after"
CRASHES=$(comm -13 "$WORK/before" "$WORK/after" | grep -iE 'echoledger' || true)
if [ -n "$CRASHES" ]; then
  echo "Smoke test failed: new crash reports:"
  echo "$CRASHES"
  echo "$CRASHES" | while read -r report; do sed -n '1,60p' "$REPORTS/$report"; done
  exit 1
fi
if [ "$CODE" -ne 0 ]; then
  echo "Smoke test failed: the app exited with $CODE."
  exit 1
fi
# Exit 0 alone could be something else ending the process early: the test says it finished.
if ! grep -q 'smoke test: ok' "$WORK/log"; then
  echo "Smoke test failed: the app ended without saying its windows were ready."
  exit 1
fi
echo "Smoke test passed in about $WAITED s."
