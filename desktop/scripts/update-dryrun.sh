#!/bin/sh
# The desktop auto-update from start to end, with throwaway keys, on a clean GitHub macOS runner only
# (.github/workflows/desktop-update-dryrun.yml). It writes the app's settings and keychain items for
# com.echoledger.desktop, so it refuses to run anywhere else.
#
#   1. Two throwaway updater key pairs (the app's and another), a throwaway CA and a localhost certificate it signs.
#   2. A change made in this job's copy only, never committed: the app also trusts that CA (net/pinning.rs `roots`),
#      as it trusts the public CAs that sign the real server's certificate. Nothing else in the app changes.
#   3. Builds version N and N+1 for Apple silicon with the throwaway public key (lipo: arm64 only), packs N+1 as
#      release-mac.sh packs a release and signs it as release-mac.sh does (`tauri signer sign --app-version`).
#   4. Serves a desktop.json shaped like the server's (DownloadsController::desktop) on https://localhost:8443.
#   5. A good update: N, signed in to that server, finds N+1 at its quiet check, downloads and verifies it, keeps it; at
#      its next start it installs it and starts N+1 (the bundle on disk is N+1, the same build, and it runs).
#   6. A package signed with another key is downloaded and refused: nothing is kept and N stays.
#   7. A package signed for N+1 but offered as N+2 is refused (requireSignedVersion): nothing is kept and N stays.
#
# Only logs are kept (the job uploads $RUNNER_TEMP/update-dryrun/logs): no key, no CA, no signed package, no app.
#   sh scripts/update-dryrun.sh            (from desktop/, after npm ci)
set -eu

fail() {
  echo "update-dryrun: FAILED: $*" >&2
  echo "- **Failed:** $*" >> "${GITHUB_STEP_SUMMARY:-/dev/null}"
  exit 1
}
pass() {
  echo "update-dryrun: ok: $*"
  echo "- $*" >> "$GITHUB_STEP_SUMMARY"
}

[ "${GITHUB_ACTIONS:-}" = true ] && [ -n "${RUNNER_TEMP:-}" ] || fail "this runs on a GitHub runner only: it writes the app's settings and keychain items"
[ "$(uname -s)/$(uname -m)" = Darwin/arm64 ] || fail "an Apple silicon Mac runner only, not $(uname -s)/$(uname -m)"
[ -f src-tauri/tauri.conf.json ] || fail "run it from desktop/"

target=aarch64-apple-darwin
identifier=$(node -p 'require("./src-tauri/tauri.conf.json").identifier')
data="$HOME/Library/Application Support/$identifier"
[ ! -e "$data" ] || fail "$data already exists: not a clean runner"
work="$RUNNER_TEMP/update-dryrun"
logs="$work/logs"
rm -rf "$work"
mkdir -p "$logs" "$work/keys" "$work/tls" "$work/feed" "$work/builds" "$work/installed"
port=8443
server="https://localhost:$port"

server_pid=
kc="$work/dryrun.keychain-db"
kc_password=$(openssl rand -hex 16)
security list-keychains -d user | tr -d '"' | awk '{ print $1 }' > "$work/keychains-before"
default_before=$(security default-keychain -d user | tr -d '" ')
cleanup() {
  status=$?
  [ -z "$server_pid" ] || kill "$server_pid" 2>/dev/null || true
  pkill -f "$work/installed/" 2>/dev/null || true
  # shellcheck disable=SC2046 # one keychain path per word
  security list-keychains -d user -s $(cat "$work/keychains-before") 2>/dev/null || true
  [ -z "$default_before" ] || security default-keychain -d user -s "$default_before" 2>/dev/null || true
  security delete-keychain "$kc" 2>/dev/null || true
  # Nothing secret or signed outlives the job's logs, even on a runner that is thrown away.
  rm -rf "$work/keys" "$work/tls" "$work/feed" "$work/builds" "$work/installed" "$data"
  exit "$status"
}
trap cleanup EXIT

echo "## Desktop update dry run" >> "$GITHUB_STEP_SUMMARY"

# 1. Throwaway keys and TLS. Their output is not printed.
CI=true npx --no-install tauri signer generate --ci -p "" -w "$work/keys/app.key" > /dev/null 2>&1 || fail "the app's throwaway updater key was not made"
CI=true npx --no-install tauri signer generate --ci -p "" -w "$work/keys/other.key" > /dev/null 2>&1 || fail "the other throwaway updater key was not made"
pubkey=$(cat "$work/keys/app.key.pub")
[ -n "$pubkey" ] || fail "no throwaway public key"
cat > "$work/tls/tls.cnf" <<'CNF'
[req]
distinguished_name = dn
prompt = no
[dn]
CN = EchoLedger update dry run CA
[ca]
basicConstraints = critical, CA:TRUE
keyUsage = critical, keyCertSign, cRLSign
subjectKeyIdentifier = hash
[leaf]
basicConstraints = critical, CA:FALSE
keyUsage = critical, digitalSignature
extendedKeyUsage = serverAuth
subjectAltName = DNS:localhost
authorityKeyIdentifier = keyid
CNF
(
  cd "$work/tls"
  openssl ecparam -name prime256v1 -genkey -noout -out ca.key
  openssl req -new -x509 -key ca.key -days 2 -config tls.cnf -extensions ca -out ca.pem
  openssl ecparam -name prime256v1 -genkey -noout -out leaf.key
  openssl req -new -key leaf.key -subj /CN=localhost -config tls.cnf -out leaf.csr
  openssl x509 -req -in leaf.csr -CA ca.pem -CAkey ca.key -CAcreateserial -days 2 -extfile tls.cnf -extensions leaf -out leaf.pem
  openssl x509 -in ca.pem -outform der -out ca.der
  openssl verify -CAfile ca.pem leaf.pem
) > "$logs/tls.log" 2>&1 || fail "the throwaway CA or certificate was not made (logs/tls.log)"
pass "Throwaway updater keys (the app's and another) and a throwaway CA with a localhost certificate, made in this job."

# 2. This job's copy of the app also trusts the dry run's CA. The job never commits or pushes.
python3 -I - src-tauri/src/net/pinning.rs <<'PY' || fail "net/pinning.rs roots() changed: update the dry run's trust change to match"
import sys
path = sys.argv[1]
text = open(path, encoding="utf-8").read()
old = "    Arc::new(RootCertStore { roots: webpki_roots::TLS_SERVER_ROOTS.to_vec() })\n"
new = (
    "    let mut store = RootCertStore { roots: webpki_roots::TLS_SERVER_ROOTS.to_vec() };\n"
    "    store.add(CertificateDer::from(include_bytes!(env!(\"DRYRUN_CA_DER\")).to_vec())).expect(\"the dry run's CA\");\n"
    "    Arc::new(store)\n"
)
if text.count(old) != 1:
    sys.exit(1)
open(path, "w", encoding="utf-8").write(text.replace(old, new))
PY
export DRYRUN_CA_DER="$work/tls/ca.der"
git diff --stat
[ "$(git diff --name-only)" = desktop/src-tauri/src/net/pinning.rs ] || fail "the trust change touched more than net/pinning.rs"
git diff > "$logs/trust-change.diff"
pass "This job's copy of the app also trusts the dry run's CA (logs/trust-change.diff); nothing is committed."

# 3. Version N and N+1 (and the number N+2, offered for N+1's package in step 7).
version=$(node -p 'require("./src-tauri/tauri.conf.json").version')
# shellcheck disable=SC2016 # JavaScript template strings
next=$(node -e 'const [a, b, c] = process.argv[1].split("-")[0].split(".").map(Number); console.log(`${a}.${b}.${c + 1}`)' "$version")
# shellcheck disable=SC2016 # JavaScript template strings
after=$(node -e 'const [a, b, c] = process.argv[1].split("-")[0].split(".").map(Number); console.log(`${a}.${b}.${c + 2}`)' "$version")
bundle="src-tauri/target/$target/release/bundle/macos/EchoLedger.app"
plist() {
  /usr/libexec/PlistBuddy -c "Print :$2" "$1/Contents/Info.plist"
}
binary_of() {
  printf '%s/Contents/MacOS/%s' "$1" "$(plist "$1" CFBundleExecutable)"
}
cdhash() {
  codesign -dvvv "$1" 2>&1 | sed -n 's/^CDHash=//p'
}
build() {
  config=$(printf '{"version":"%s","plugins":{"updater":{"pubkey":"%s"}}}' "$1" "$pubkey")
  npx --no-install tauri build --target "$target" --bundles app --config "$config" > "$logs/build-$1.log" 2>&1 || {
    tail -60 "$logs/build-$1.log"
    fail "building $1 failed (logs/build-$1.log)"
  }
  [ "$(plist "$bundle" CFBundleShortVersionString)" = "$1" ] || fail "the build of $1 says $(plist "$bundle" CFBundleShortVersionString)"
  archs=$(lipo -archs "$(binary_of "$bundle")")
  [ "$archs" = arm64 ] || fail "the build of $1 is for $archs, not Apple silicon only"
  rm -rf "$work/builds/$1"
  mkdir -p "$work/builds/$1"
  ditto "$bundle" "$work/builds/$1/EchoLedger.app"
}
build "$version"
build "$next"
pass "Built $version (N) and $next (N+1) for Apple silicon (lipo: arm64) with the throwaway public key."

# N+1's package, packed as release-mac.sh packs a release and signed as it signs one.
pack() {
  (cd "$work/builds/$next" && find EchoLedger.app -print | LC_ALL=C sort) > "$work/names"
  (cd "$work/builds/$next" && COPYFILE_DISABLE=1 tar --no-mac-metadata --uid 0 --gid 0 --uname root --gname wheel \
    --options gzip:!timestamp -czf "$1" -n -T "$work/names")
  rm -rf "$work/check"
  mkdir "$work/check"
  sh scripts/check-mac-archive.sh "$1" "$work/check" > /dev/null || fail "$(basename "$1") does not pass check-mac-archive.sh"
  diff -rq "$work/check/EchoLedger.app" "$work/builds/$next/EchoLedger.app" > /dev/null || fail "$(basename "$1") does not unpack to the N+1 build"
  rm -rf "$work/check"
}
sign() {
  TAURI_SIGNING_PRIVATE_KEY_PATH="$2" TAURI_SIGNING_PRIVATE_KEY_PASSWORD="" \
    npx --no-install tauri signer sign --app-version "$3" "$1" > /dev/null 2>&1 || fail "signing $(basename "$1") failed"
  [ -s "$1.sig" ] || fail "no signature for $(basename "$1")"
}
good="EchoLedger-$next-mac-apple-silicon.app.tar.gz"
stranger="EchoLedger-$next-other-key.app.tar.gz"
pack "$work/feed/$good"
cp "$work/feed/$good" "$work/feed/$stranger"
sign "$work/feed/$good" "$work/keys/app.key" "$next"
sign "$work/feed/$stranger" "$work/keys/other.key" "$next"
signed_for=$(base64 -d < "$work/feed/$good.sig" | sed -n 's/^trusted comment: .*version:\([^[:space:]]*\).*/\1/p')
[ "$signed_for" = "$next" ] || fail "the signature names version '$signed_for', not $next"
pass "N+1 packed as release-mac.sh packs it (check-mac-archive.sh passes) and signed with \`tauri signer sign --app-version $next\`; the signature names version $next."

# 4. The feed: what DownloadsController::desktop serves, on https://localhost:8443.
feed() {
  # $1 announced version, $2 package file, $3 its signature file
  node -e '
    const [version, url, sig] = process.argv.slice(1);
    const signature = require("fs").readFileSync(sig, "utf8").trim();
    const manifest = { version, notes: "Dry run.", pub_date: new Date().toISOString().replace(/\.\d+Z$/, "+00:00"),
      platforms: { "darwin-aarch64": { url, signature } } };
    require("fs").writeFileSync(process.argv[4], JSON.stringify(manifest));
  ' "$1" "$server/downloads/files/$2" "$work/feed/$3" "$work/feed/desktop.json"
}
cat > "$work/serve.py" <<'PY'
import http.server, json, os, ssl, sys
root, cert, key, log, port = sys.argv[1], sys.argv[2], sys.argv[3], sys.argv[4], int(sys.argv[5])
FILES = "/downloads/files/"
class Handler(http.server.BaseHTTPRequestHandler):
    def do_GET(self):
        path = self.path.split("?", 1)[0]
        name = "desktop.json" if path == "/downloads/desktop.json" else path[len(FILES):] if path.startswith(FILES) else ""
        full = os.path.join(root, name)
        if name and "/" not in name and not name.startswith(".") and not name.endswith(".sig") and os.path.isfile(full):
            body = open(full, "rb").read()
            self.send_response(200)
            self.send_header("Content-Type", "application/json" if name == "desktop.json" else "application/octet-stream")
        else:
            body = json.dumps({"message": "Not found.", "code": "not_found"}).encode()
            self.send_response(404)
            self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)
    do_POST = do_PUT = do_PATCH = do_DELETE = do_GET
    def log_message(self, fmt, *args):
        with open(log, "a") as out:
            out.write("%s %s\n" % (self.log_date_time_string(), fmt % args))
context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
context.load_cert_chain(cert, key)
httpd = http.server.ThreadingHTTPServer(("127.0.0.1", port), Handler)
httpd.socket = context.wrap_socket(httpd.socket, server_side=True)
httpd.serve_forever()
PY
feed "$next" "$good" "$good.sig"
python3 -I "$work/serve.py" "$work/feed" "$work/tls/leaf.pem" "$work/tls/leaf.key" "$logs/server.log" "$port" 2> "$logs/server-errors.log" &
server_pid=$!
tries=0
until curl -sf --cacert "$work/tls/ca.pem" "$server/downloads/desktop.json" > /dev/null; do
  tries=$((tries + 1))
  [ "$tries" -lt 30 ] || fail "the local feed did not start (logs/server-errors.log)"
  sleep 1
done
pass "The feed serves desktop.json (version, notes, pub_date, platforms.darwin-aarch64 url and signature) and the package on $server."

# The app's own state on this runner: a throwaway keychain as the default (the keychain the app uses), and settings
# signed in to the local server. The token is a stand-in; the local server answers every other request with 404.
new_keychain() {
  security delete-keychain "$kc" 2>/dev/null || true
  security create-keychain -p "$kc_password" "$kc"
  security set-keychain-settings "$kc"
  security unlock-keychain -p "$kc_password" "$kc"
  # shellcheck disable=SC2046 # one keychain path per word
  security list-keychains -d user -s "$kc" $(cat "$work/keychains-before")
  security default-keychain -d user -s "$kc"
}
signed_in() {
  new_keychain
  security add-generic-password -s "$identifier" -a device-token -w "dry-run-stand-in-token" -A "$kc"
  mkdir -p "$data"
  printf '{"serverUrl":"%s","onboardingDone":true}\n' "$server" > "$data/settings.json"
}
installed="$work/installed/EchoLedger.app"
install_n() {
  pkill -f "$work/installed/" 2>/dev/null || true
  rm -rf "$installed"
  ditto "$work/builds/$version/EchoLedger.app" "$installed"
  # Checked before anything starts: Apple silicon only.
  [ "$(lipo -archs "$(binary_of "$installed")")" = arm64 ] || fail "the installed copy is not Apple silicon only"
}
start() {
  # As at login: no window. $1 names the log.
  "$(binary_of "$installed")" --autostart > "$logs/$1.log" 2>&1 &
  app_pid=$!
  started_at=$(date +%s)
}
stop() {
  kill "$app_pid" 2>/dev/null || true
  waited=0
  while kill -0 "$app_pid" 2>/dev/null; do
    waited=$((waited + 1))
    if [ "$waited" -ge 15 ]; then kill -9 "$app_pid" 2>/dev/null || true; fi
    sleep 1
  done
}
requested() {
  count=$(grep -c "\"GET /downloads/files/$1 " "$logs/server.log" 2>/dev/null) || true
  echo "${count:-0}"
}
kept="$data/updates/update.bin"

# 5. A good update.
signed_in
install_n
start good-1
waited=0
until [ -s "$data/updates/update.json" ] && [ -s "$kept" ]; do
  kill -0 "$app_pid" 2>/dev/null || fail "N quit before it kept the update (logs/good-1.log)"
  waited=$((waited + 2))
  [ "$waited" -lt 300 ] || fail "N kept no update within 300 s (logs/server.log, logs/good-1.log)"
  sleep 2
done
found_after=$(($(date +%s) - started_at))
sleep 2
stop
[ "$(requested "$good")" -ge 1 ] || fail "N kept an update it never downloaded"
cmp -s "$kept" "$work/feed/$good" || fail "the kept package is not the published one"
grep -q "\"version\":\"$next\"" "$data/updates/update.json" || fail "the kept update is not $next"
pass "N ($version) found $next at its quiet check (kept ${found_after} s after start), downloaded it from the feed, verified it and kept it."

# The next start installs it. The keychain is emptied first: N+1 is another ad hoc build, and macOS would ask for the
# password before it may read the item N wrote (not part of the update; signed builds keep their keychain access).
new_keychain
start good-2
waited=0
while kill -0 "$app_pid" 2>/dev/null; do
  waited=$((waited + 1))
  [ "$waited" -lt 120 ] || fail "N did not install the kept update and restart within 120 s (logs/good-2.log)"
  sleep 1
done
[ "$(plist "$installed" CFBundleShortVersionString)" = "$next" ] || fail "the installed app is $(plist "$installed" CFBundleShortVersionString) after the restart, not $next"
diff -rq "$installed" "$work/builds/$next/EchoLedger.app" > "$logs/installed-vs-signed.txt" 2>&1 || fail "the installed app is not the N+1 build that was signed (logs/installed-vs-signed.txt)"
echo "CDHash installed: $(cdhash "$installed"), N+1 build: $(cdhash "$work/builds/$next/EchoLedger.app")" >> "$logs/good-2.log"
[ ! -e "$kept" ] || fail "the kept package was not removed after the install"
waited=0
until pgrep -f "$(binary_of "$installed")" > /dev/null; do
  waited=$((waited + 1))
  [ "$waited" -lt 60 ] || fail "N+1 did not start after the install"
  sleep 1
done
sleep 15
pgrep -f "$(binary_of "$installed")" > /dev/null || fail "N+1 started after the install but did not keep running"
pgrep -fl "$(binary_of "$installed")" >> "$logs/good-2.log" || true
pkill -f "$work/installed/" 2>/dev/null || true
pass "At its next start N installed it and restarted: the app on disk is $next (file for file the build that was signed), the kept package is gone, and $next runs."

# 6. Another key's signature, and 7. a signature for N+1 offered as N+2: downloaded, refused, nothing kept, N stays.
refused() {
  # $1 the case's name, $2 the package file
  rm -rf "$data"
  signed_in
  install_n
  before=$(requested "$2")
  start "$1"
  waited=0
  until [ "$(requested "$2")" -gt "$before" ]; do
    kill -0 "$app_pid" 2>/dev/null || fail "$1: the app quit (logs/$1.log)"
    waited=$((waited + 2))
    [ "$waited" -lt 300 ] || fail "$1: the package was never downloaded (logs/server.log)"
    sleep 2
  done
  sleep 20
  kill -0 "$app_pid" 2>/dev/null || fail "$1: the app quit after the download (logs/$1.log)"
  stop
  [ ! -e "$kept" ] && [ ! -e "$data/updates/update.json" ] || fail "$1: the update was kept"
  start "$1-restart"
  sleep 20
  stop
  [ "$(plist "$installed" CFBundleShortVersionString)" = "$version" ] || fail "$1: the installed app changed"
}
feed "$next" "$stranger" "$stranger.sig"
refused other-key "$stranger"
pass "A package signed with another key: downloaded, refused, nothing kept, and after a restart the app is still $version."
feed "$after" "$good" "$good.sig"
refused other-version "$good"
pass "N+1's package offered as $after (a valid signature for $next): downloaded, refused, nothing kept, and the app is still $version."

echo "update-dryrun: every case passed."
