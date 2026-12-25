#!/bin/sh
# EchoLedger and EchoLedger Test on one Mac (docs/DESKTOP_TEST_BUILDS.md): both run at the same time, neither writes into
# the other's folder or settings, and removing EchoLedger Test leaves EchoLedger running with everything it had. Only on
# GitHub's runners: it starts the released EchoLedger for real, which on a person's Mac would be their own.
#   sh desktop/scripts/side-by-side-mac.sh path/to/EchoLedger.app "path/to/EchoLedger Test.app"
set -u
[ "${GITHUB_ACTIONS:-}" = "true" ] || { echo "side-by-side-mac.sh runs on GitHub's runners only."; exit 1; }
REAL=${1:?usage: side-by-side-mac.sh EchoLedger.app "EchoLedger Test.app"}
TEST=${2:?usage: side-by-side-mac.sh EchoLedger.app "EchoLedger Test.app"}
SUPPORT="$HOME/Library/Application Support"
OWN="$SUPPORT/com.echoledger.desktop"
OTHER="$SUPPORT/com.echoledger.desktop.test"
WORK=$(mktemp -d)
REAL_PID=
TEST_PID=

fail() {
  echo "Side by side failed: $*"
  for log in "$WORK"/*.log; do echo "== $log"; tail -40 "$log"; done
  exit 1
}
cleanup() {
  [ -n "$REAL_PID" ] && kill "$REAL_PID" 2>/dev/null
  [ -n "$TEST_PID" ] && kill "$TEST_PID" 2>/dev/null
  rm -rf "$WORK"
}
trap cleanup EXIT

program() { echo "$1/Contents/MacOS/$(/usr/libexec/PlistBuddy -c 'Print :CFBundleExecutable' "$1/Contents/Info.plist")"; }
runs() { kill -0 "$1" 2>/dev/null; }
wait_for() {
  waited=0
  until [ -e "$1" ]; do
    [ "$waited" -ge 60 ] && fail "$1 was not made in 60 s"
    sleep 1
    waited=$((waited + 1))
  done
}

# Never cleared here: a folder of EchoLedger's own that is there already is not this script's to touch.
[ -e "$OWN" ] && fail "EchoLedger has been used here before: $OWN"
rm -rf "$OTHER"
VOICE="${TMPDIR:-/tmp}"
VOICE="${VOICE%/}/echoledger-voice-sidebyside.wav"

"$(program "$REAL")" > "$WORK/real.log" 2>&1 &
REAL_PID=$!
wait_for "$OWN/recordings"
sleep 15
runs "$REAL_PID" || fail "EchoLedger ended by itself"
[ -e "$OTHER" ] && fail "EchoLedger made the other's folder"
# What EchoLedger has: a recording, and a voice note being made this moment.
echo kept > "$OWN/recordings/side-by-side.marker"
echo kept > "$VOICE"

"$(program "$TEST")" > "$WORK/test.log" 2>&1 &
TEST_PID=$!
wait_for "$OTHER/recordings"
echo kept > "$OTHER/recordings/side-by-side-test.marker"
sleep 20
runs "$REAL_PID" || fail "EchoLedger ended when EchoLedger Test started"
runs "$TEST_PID" || fail "EchoLedger Test ended by itself"
[ -e "$OTHER/recordings/side-by-side.marker" ] && fail "EchoLedger Test has EchoLedger's recording"
[ -e "$OWN/recordings/side-by-side-test.marker" ] && fail "EchoLedger has EchoLedger Test's recording"
[ -e "$VOICE" ] || fail "EchoLedger Test deleted EchoLedger's voice note"
# Which of the two macOS gives a link to.
opens() {
  osascript -l JavaScript -e 'ObjC.import("AppKit"); function run(a) { const app = $.NSWorkspace.sharedWorkspace.URLForApplicationToOpenURL($.NSURL.URLWithString(a[0])); return app.isNil() ? "nothing" : ObjC.unwrap(app.lastPathComponent); }' "$1"
}
for app in "$REAL" "$TEST"; do
  /System/Library/Frameworks/CoreServices.framework/Frameworks/LaunchServices.framework/Support/lsregister -f "$app"
done
LINK=$(opens "echoledger://open")
TEST_LINK=$(opens "echoledger-test://open")
[ "$LINK" = "$(basename "$REAL")" ] || fail "echoledger:// opens $LINK"
[ "$TEST_LINK" = "$(basename "$TEST")" ] || fail "echoledger-test:// opens $TEST_LINK"
echo "Both run: EchoLedger ($REAL_PID) and EchoLedger Test ($TEST_PID), each in its own folder."

[ "$(cat "$OTHER/recordings/side-by-side-test.marker")" = kept ] || fail "EchoLedger Test's recording is gone"
kill "$TEST_PID"
wait "$TEST_PID" 2>/dev/null
TEST_PID=
rm -rf "$TEST" "$OTHER"
sleep 5
runs "$REAL_PID" || fail "EchoLedger ended when EchoLedger Test was removed"
[ "$(cat "$OWN/recordings/side-by-side.marker")" = kept ] || fail "EchoLedger's recording is gone"
[ "$(opens "echoledger://open")" = "$(basename "$REAL")" ] || fail "echoledger:// does not open EchoLedger any more"
rm -f "$VOICE"
echo "EchoLedger Test is removed; EchoLedger still runs and has its recording and its link."
echo "Side by side on $(sw_vers -productVersion): passed" >> "${GITHUB_STEP_SUMMARY:-/dev/null}"
