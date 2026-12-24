#!/usr/bin/env bash
# Checks that an APK is a release build fit for people's phones (mobile/RELEASE.md, "Before publishing").
# Usage: check-release-apk.sh <apk> [--unsigned-ok]
#   --unsigned-ok  for CI, which builds without the release key: the signature checks are skipped when unsigned.
# Needs the Android SDK's build-tools (aapt2, apksigner) and unzip and strings. Exits 1 on the first failure.
set -euo pipefail

apk=${1:?usage: check-release-apk.sh <apk> [--unsigned-ok]}
unsigned_ok=false
[ "${2:-}" = "--unsigned-ok" ] && unsigned_ok=true

sdk=${ANDROID_HOME:-${ANDROID_SDK_ROOT:-$HOME/Library/Android/sdk}}
tools=$(ls -d "$sdk"/build-tools/* 2>/dev/null | sort -V | tail -1)
[ -x "$tools/aapt2" ] || { echo "FAIL  no aapt2 under $sdk/build-tools" >&2; exit 1; }

# The certificate that signed the website's debug builds up to 2.2.0.
old_debug=d217d196652559760dc0a9f2380a0169ff1e07ccaf2093ff6deb597ab1271415
# The release key's certificate: installed phones take an update signed only with it (the server's publish-release
# pins the same, from ECHOLEDGER_ANDROID_FINGERPRINTS). RELEASE_CERT_SHA256 names another for a rehearsal's throwaway key.
release_cert=$(printf '%s' "${RELEASE_CERT_SHA256:-0372a09e106b8ecea9637e0a241ea221cbb2d1dcb92b9c02cbaaaf36294e3e3f}" | tr -d ': ' | tr 'A-F' 'a-f')

fail() { echo "FAIL  $1" >&2; exit 1; }
pass() { echo "ok    $1"; }

badging=$("$tools/aapt2" dump badging "$apk")
grep -q "application-debuggable" <<<"$badging" && fail "debuggable: this is a debug build"
pass "not debuggable"
grep -q "testOnly" <<<"$badging" && fail "marked test-only"
pass "not test-only"

dex=$( (unzip -p "$apk" 'classes*.dex' 2>/dev/null || true) | strings -n 6)
grep -q '~~R8{[^}]*"compilation-mode":"release"' <<<"$dex" || fail "not minified: no R8 release marker in the dex"
grep -q '~~D8{[^}]*"compilation-mode":"debug"' <<<"$dex" && fail "has dex compiled in debug mode"
pass "minified by R8 in release mode"
grep -qx "DebugProbesKt.bin" <<<"$(unzip -Z1 "$apk")" && fail "carries kotlinx-coroutines' debug agent (DebugProbesKt.bin)"
pass "no debug agent"
grep -q "10\.0\.2\.2" <<<"$dex" && fail "names the emulator's host (10.0.2.2): a debug-only path is in the release code"
pass "no emulator host"

if ! verify=$("$tools/apksigner" verify --verbose --print-certs "$apk" 2>&1); then
  $unsigned_ok && echo "$verify" | grep -qi "no signature\|not signed\|DOES NOT VERIFY.*signature" && { pass "unsigned (signature checks left to the signer)"; exit 0; }
  $unsigned_ok && echo "$verify" | grep -qi "Missing META-INF\|no signatures" && { pass "unsigned (signature checks left to the signer)"; exit 0; }
  fail "signature does not verify: $(echo "$verify" | head -1)"
fi
grep -q "certificate DN: .*CN=Android Debug" <<<"$verify" && fail "signed with an Android debug key"
grep -qi "certificate SHA-256 digest: $old_debug" <<<"$verify" && fail "signed with the debug key of the builds up to 2.2.0"
if lineage=$("$tools/apksigner" lineage --in "$apk" --print-certs 2>/dev/null); then
  grep -q "CN=Android Debug" <<<"$lineage" && fail "an Android debug key is in the signing history"
  grep -qi "$old_debug" <<<"$lineage" && fail "the debug key of the builds up to 2.2.0 is in the signing history"
fi
pass "signed, and with no debug key"
# apksigner up to 36 says "Signer #1 certificate …"; 37 says "V2 Signer: certificate …" (and V3, V3.1).
signers=$( (grep -iE "^(Signer #[0-9]+|V[0-9.]+ Signer:) certificate SHA-256 digest: " <<<"$verify" || true) | sed 's/.*digest: //' | tr 'A-F' 'a-f' | sort -u)
[ -n "$signers" ] || fail "no signer certificate in apksigner's answer"
while read -r digest; do
  [ "$digest" = "$release_cert" ] || fail "signed with another key ($digest), not the release key: phones would refuse this update"
done <<<"$signers"
pass "signed with the release key"
