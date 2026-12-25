#!/bin/bash
# make.sh <…/desktop/src-tauri> <new folder>: a small crate named desktop_lib from the real files of the Call Assistant's connection and their real tests,
# without the tests that need the rest of the app. Then: cargo test in that folder.
set -euo pipefail
A=$(cd "$1" && pwd); D=$2; mkdir -p "$D/src" "$D/tests"
{ sed -n '/^\[package\]/,/^$/p' <<< $'[package]\nname = "desktop_lib"\nversion = "0.0.0"\nedition = "2024"\n'; echo '[dependencies]'
  grep -E '^(serde|serde_json|futures-util|rustls|rustls-webpki|webpki-roots|ring|tokio-tungstenite|base64|uuid|chrono) = ' "$A/Cargo.toml"
  echo 'tokio = { version = "1", features = ["net", "io-util", "macros", "rt-multi-thread", "time", "sync", "fs"] }'
  echo '[dev-dependencies]'; grep -E '^rcgen = ' "$A/Cargo.toml"; } > "$D/Cargo.toml"
cp "$A/Cargo.lock" "$D/Cargo.lock"
cat > "$D/src/lib.rs" <<R
#![allow(dead_code)]
pub mod assist {
    #[path = "$A/src/assist/client.rs"]
    pub mod client;
    #[path = "$A/src/assist/outbox.rs"]
    pub mod outbox;
    #[path = "$A/src/assist/protocol.rs"]
    pub mod protocol;
}
/// A stand-in: none of the kept tests opens a pinned connection (the whole app's own tests do).
pub mod net {
    pub mod pinning {
        pub fn relay_tls_config(_pins: &[String]) -> Result<rustls::ClientConfig, String> {
            Err("a stand-in".into())
        }
    }
}
R
python3 - "$A/tests/assist_client.rs" "$D/tests/assist_client.rs" <<'P'
import re, sys
s = open(sys.argv[1]).read()
parts = re.split(r'(?m)^(?=#\[tokio::test\])', s)
stop = next(i for i, p in enumerate(parts) if 'fn a_relay_without_the_pinned_key' in p)
kept = [parts[0]] + [p for p in parts[1:stop] if 'ui_flags' not in p]
# A helper that stands behind a test left out comes along when a kept test (or another helper) uses it.
rest = [p.split('\n}\n', 1)[1] for p in parts[1:] if p not in kept and '\n}\n' in p]
tests, more = len(kept) - 1, True
while more:
    text = ''.join(kept)
    more = [h for h in rest if any(re.search(rf'\b{n}\b', text) for n in re.findall(r'(?m)^(?:async )?(?:fn|struct|const) (\w+)', h))]
    kept += more; rest = [h for h in rest if h not in more]
print(f"{tests} of {len(parts) - 1} tests"); open(sys.argv[2], 'w').write(''.join(kept))
P
