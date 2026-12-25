#!/usr/bin/env bash
# Builds the phone's library from source (README.md). Nothing it writes is ever committed.
#
#   build.sh            the release's two processors   → out/release/<abi>/libmadad_phone.so and out/release.sha256
#   build.sh --debug    the virtual phone's, for debug builds only                        → out/debug/x86_64/
#   build.sh --here     this computer's, for unit tests, with the crate's own answers     → out/here/
#   build.sh --inputs   one number for everything that goes in: the key under which GitHub keeps a result
set -euo pipefail
cd "$(dirname "$0")"

RUST=1.99.1
NDK=28.2.13676358
MIN_SDK=29
OUT=$PWD/out
export CARGO_TARGET_DIR=${CARGO_TARGET_DIR:-$PWD/target}

# No path of who built it and no random mark of the linker in it: two builds in one folder are equal, byte for byte.
FLAGS="--remap-path-prefix=$(cd .. && pwd)=services --remap-path-prefix=${CARGO_HOME:-$HOME/.cargo}=cargo"

# This crate and every crate it is made of, as their Cargo.toml say.
crates() {
  local all=madad-phone more
  while more=$(for crate in $all; do
    echo "$crate"
    sed -n 's|.*path = "\.\./\([a-z-]*\)".*|\1|p' "../$crate/Cargo.toml"
  done | sort -u | tr '\n' ' ') && [ "$more" != "$all" ]; do all=$more; done
  echo "$all"
}

inputs() {
  # Their sources, this script with its pinned tools, and the invented call with its reader (out/here has the answers to it).
  # shellcheck disable=SC2046  # the crates are words
  (cd .. && find $(cd madad-phone && crates) -type f \
    \( -path '*/src/*' -o -path '*/data/*' -o -name Cargo.toml -o -name Cargo.lock -o -name build.rs -o -name build.sh \
    -o -name call.jsonl -o -name answers.rs \) \
    -not -path '*/target/*' -not -path '*/out/*' | LC_ALL=C sort | xargs shasum -a 256 | shasum -a 256 | cut -d' ' -f1)
}

ndk() {
  local sdk=${ANDROID_HOME:-${ANDROID_SDK_ROOT:-$HOME/Library/Android/sdk}}
  if [ ! -d "$sdk/ndk/$NDK" ]; then
    # It asks for the licence once; then `yes` is stopped, which is no fault.
    (yes 2>/dev/null || true) | "$sdk/cmdline-tools/latest/bin/sdkmanager" "ndk;$NDK" >/dev/null
  fi
  ls -d "$sdk/ndk/$NDK/toolchains/llvm/prebuilt/"*/bin
}

# <rust target> <clang's name of it> <Android's name> <folder> [cargo's options]
android() {
  local target=$1 clang=$2 abi=$3 to=$4 bin=$NDK_BIN
  shift 4
  local name=${target//-/_}
  # 16 KB pages: phones from Android 15 on refuse a library made for 4 KB alone.
  env "CARGO_TARGET_$(printf '%s' "$name" | tr 'a-z' 'A-Z')_LINKER=$bin/$clang$MIN_SDK-clang" \
    RUSTFLAGS="$FLAGS -C link-arg=-Wl,-z,max-page-size=16384 -C link-arg=-Wl,--build-id=none" \
    cargo "+$RUST" build --quiet --release --locked --lib --target "$target" "$@"
  mkdir -p "$to/$abi"
  cp "$CARGO_TARGET_DIR/$target/release/libmadad_phone.so" "$to/$abi/"
}

rust() {
  grep -q "^$RUST" <<< "$(rustup toolchain list)" || rustup toolchain install "$RUST" --profile minimal --no-self-update
  [ $# = 0 ] || rustup target add --toolchain "$RUST" "$@"
}

# Beside the folder: Gradle packs everything inside, and with two folders it stops at two files of one name.
sums() { (cd "$1" && find . -name '*.so' | LC_ALL=C sort | xargs shasum -a 256 > "$1.sha256" && cat "$1.sha256"); }

case "${1:-}" in
  '')
    rust aarch64-linux-android armv7-linux-androideabi
    NDK_BIN=$(ndk)
    rm -rf "$OUT/release"
    android aarch64-linux-android aarch64-linux-android arm64-v8a "$OUT/release"
    android armv7-linux-androideabi armv7a-linux-androideabi armeabi-v7a "$OUT/release"
    sums "$OUT/release"
    ;;
  --debug)
    rust x86_64-linux-android
    NDK_BIN=$(ndk)
    rm -rf "$OUT/debug"
    android x86_64-linux-android x86_64-linux-android x86_64 "$OUT/debug" --features trial
    sums "$OUT/debug"
    ;;
  --here)
    rust
    rm -rf "$OUT/here" && mkdir -p "$OUT/here"
    cargo "+$RUST" build --quiet --release --locked --lib --example answers --features trial
    for library in libmadad_phone.so libmadad_phone.dylib madad_phone.dll; do
      [ ! -f "$CARGO_TARGET_DIR/release/$library" ] || cp "$CARGO_TARGET_DIR/release/$library" "$OUT/here/"
    done
    "$CARGO_TARGET_DIR/release/examples/answers" tests/call.jsonl > "$OUT/here/call.answers"
    ls "$OUT/here"
    ;;
  --inputs) inputs ;;
  *) sed -n '2,9p' "$0" >&2; exit 2 ;;
esac
