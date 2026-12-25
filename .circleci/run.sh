#!/bin/bash
cd "$(dirname "$0")/.."
if ! command -v cargo > /dev/null; then
  curl -sSf https://static.rust-lang.org/rustup/archive/1.29.4/x86_64-unknown-linux-gnu/rustup-init -o /tmp/rustup-init && chmod +x /tmp/rustup-init && /tmp/rustup-init -y --profile minimal -c clippy --default-toolchain stable > /tmp/rustup.txt 2>&1 || tail -5 /tmp/rustup.txt
  . "$HOME/.cargo/env"
fi
SHA1=a7d1ef4a2eb1d3ccdce14886c52c226f02781a20
R=$PWD
(while sleep 60; do echo "."; done) & beat=$!
trap 'kill $beat' EXIT
bash .github/scripts/apt-install.sh libwebkit2gtk-4.1-dev libgtk-3-dev libayatana-appindicator3-dev librsvg2-dev libasound2-dev libxdo-dev libdbus-1-dev > /tmp/out/apt.txt 2>&1 || tail -5 /tmp/out/apt.txt
mkdir -p desktop/dist && echo '<!doctype html>' > desktop/dist/index.html
cd desktop/src-tauri
export CARGO_INCREMENTAL=1
echo "== BUILDS $(date +%T)"
cargo test --locked --no-run --test madad_link > /tmp/out/build.txt 2>&1; cargo test --locked --no-run --test madad_piece >> /tmp/out/build.txt 2>&1; cargo test --locked --no-run --test capture_control >> /tmp/out/build.txt 2>&1
grep -A6 -E '^error' /tmp/out/build.txt
what=mine; few sleep agree place pause muted relay longer_than
echo "== ALL $(date +%T)"
cargo test --locked --no-fail-fast > /tmp/out/full.txt 2>&1
grep -E '^warning: unused|^error|FAILED|test result' /tmp/out/full.txt
grep -E 'sleep|asleep|agree|longer_than_the_server' /tmp/out/full.txt | grep '^test '
few() { for of in "--lib" "--test recording_lifecycle" "--test capture_control" "--test madad_link" "--test madad_piece"; do echo "-- $of"; cargo test --locked $of -- "$@"; done > /tmp/out/$what.txt 2>&1; grep -E '^--|^error|FAILED|test result|NOTHING' /tmp/out/$what.txt; }
change() { cp "$1" /tmp/kept; sed -i "$2" "$1"; cmp -s "$1" /tmp/kept && echo "NOTHING CHANGED in $1"; }
what=as-an-instant; echo "== THE CLOCK RUNS ON IN A SLEEP $(date +%T)"
change src/audio/sleep.rs 's/Awake(Duration::from_nanos(self.awake_ns))/Awake(Duration::from_nanos(self.awake_ns + self.asleep_ns))/'
few sleep agree place pause muted relay longer_than
git checkout -q -- src
what=the-others; echo "== WITHOUT THE OTHER PROTECTIONS $(date +%T)"
change src/audio/clock.rs 's/now.since(at).as_millis()/now.awake().since(at.awake()).as_millis()/'
change src/audio/notes.rs 's/\.min(MAX_PAUSE_MS)//'
change src/madad/recorded.rs 's/read.awake_ns.saturating_add(read.asleep_ns)/read.awake_ns/'
change src/madad/piece.rs 's/read.since(then) >= RESTS/read.awake().since(then.awake()) >= RESTS/'
few sleep agree place pause muted relay longer_than
git checkout -q -- src
echo "== THE FIRST COMMIT ON THE LIVE VERSION $(date +%T)"
git fetch -q origin v1.1 && git worktree add -q --detach /tmp/live FETCH_HEAD && cd /tmp/live && git log -1 --format=%h && git cherry-pick -n $SHA1 && git diff --cached --stat | tail -1
mkdir -p desktop/dist && echo '<!doctype html>' > desktop/dist/index.html; cd desktop/src-tauri
CARGO_TARGET_DIR=$R/desktop/src-tauri/target cargo test --locked --no-fail-fast > /tmp/out/live.txt 2>&1
grep -E '^warning: unused|^error|FAILED|test result: F|sleep_tests|agree' /tmp/out/live.txt; grep -c 'test result: ok' /tmp/out/live.txt
echo "== END $(date +%T)"
