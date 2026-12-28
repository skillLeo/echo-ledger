# Releasing EchoLedger Desktop

## Build
```bash
npm ci
npm run tauri build            # Windows: NSIS installer (tauri.windows.conf.json); macOS: .app + .dmg
```
Prerequisites: Rust stable (MSVC on Windows) + Visual Studio Build Tools "Desktop development with C++";
WebView2 (preinstalled on Windows 10 1803+). macOS: Xcode Command Line Tools; build on macOS 14.4+ hardware.

## Smoke test
`<the app> --smoke-test` (or `ECHOLEDGER_SMOKE_TEST=1`) starts the built app against a temporary folder with no account,
opens its windows, waits until they are ready, quits and exits 0 (`src-tauri/src/smoke.rs`; no network, capture, keychain
or permission prompt, and a running EchoLedger is left alone). Both workflows run it on the app as it ships with
`scripts/smoke-mac.sh` and `scripts/smoke-windows.ps1`, on every runner GitHub offers: on a Mac from the opened .dmg, on
Windows after the NSIS installer installed it silently (it is uninstalled again after). A crash, a hang or a new crash
report fails the job. On a `v*` tag "Desktop (macOS)" attaches both DMGs, and "Desktop (Windows)" its installer, to the
tag's hidden GitHub Release page, which a person makes before the tag ("The release page" below).

## Windows on Arm
Every Windows PC runs the x64 installer (Arm PCs under Windows' emulation), and only it is released. On main, v1.1
and runs by hand on a branch, "Desktop (Windows)" also builds a native Arm64 app on the Windows 11 Arm runner, with the
same tests, checks its chip, installs it and smoke-tests it there (artifact `EchoLedger-windows-arm64`). A tag never
builds it, so a failing Arm64 build can't hold up the release. It is not released yet: an installed Arm64 app asks the server for the `windows-aarch64` package
(`src-tauri/src/updates.rs` `this_target`), and the server's update list has only `windows-x86_64`
(`web/app/Models/AppRelease.php` `UPDATER_KEYS`), so an Arm64 install would never be updated. Releasing it needs that
key on the server and its upload first.

## Code signing and notarization
See `docs/SIGNING.md`: the certificate options and costs, the GitHub secrets the "Desktop (Windows)" and
"Desktop (macOS)" workflows sign and notarize with when they exist (unsigned builds otherwise), and the checks.
- Hardened runtime entitlements: `src-tauri/Entitlements.plist`: `com.apple.security.device.audio-input` (the
  microphone), `com.apple.security.automation.apple-events` (the Apple events osascript sends for "Read browser tab
  addresses"; without it the hardened runtime refuses them and the switch silently reads nothing) and
  `com.apple.security.network.client`. A signed build is checked by `scripts/check-mac-signature.sh`: `codesign -dv`
  shows the runtime flag and `codesign -d --entitlements - --xml` allows the microphone and Apple events.
- `Info.plist` adds `NSMicrophoneUsageDescription` + `NSAudioCaptureUsageDescription` (system audio tap) +
  `NSAppleEventsUsageDescription` (the browser's tab address).

## Signed auto-updates (since v1.5)
The app looks for updates on the server it is signed in to: `<server>/downloads/desktop.json` (Tauri's static
manifest, served by the web app from the builds `echoledger:publish-release` stored). It checks soon after it starts
and every 6 hours (since v1.6), and on Settings → About → Check for updates, downloads a newer version over HTTPS, only
from that same server (with its pins, when it lists any), verifies its minisign signature against the public key in
`tauri.conf.json → plugins.updater.pubkey`, shows "Update ready — Restart", and installs it the next time EchoLedger
starts, or at once on "Restart" (never while recording).

What an installed app needs to update itself (v1.6, P3.2):
- A build that has the updater: 1.5.0 and later. **1.1.0 has none** (the updater came in v1.5), so a computer on 1.1.0
  is updated once by hand: download the Windows installer from `<server>/downloads` and run it over the old one (the
  per-user install keeps the settings and the sign-in). From then on it updates itself.
- Signed in to the https server whose `/downloads/desktop.json` lists the new version (the app reads the manifest of
  the server it is signed in to, and only takes a package from that server).
- A version above the installed one in `tauri.conf.json` and `Cargo.toml` (semver: `1.6.0-beta.1` is below `1.6.0`).
- The `.sig` beside the package: made only when `TAURI_SIGNING_PRIVATE_KEY` (and `_PASSWORD`, empty for our key) is
  set, in the release shell or as the repository secrets; without them CI skips "Turn on the signed updater package" and
  makes no `.sig`. The key must be the private half of the public key in `tauri.conf.json` (key id `FBF4156A0A9B5B35`).
- Publishing: nothing in CI uploads to the server. Run `echoledger:publish-release` on the server with the installer
  and its `.sig` (below); only then does `/downloads/desktop.json` offer it.

- `requireSignedVersion: true`: each signature names the version it was made for (`tauri build` records it), so an
  old signed package cannot be offered under a newer version number.
- The private key (`desktop-updater.key`, made with `npx tauri signer generate --ci`) never enters the repo or GitHub.
  The release shell sets `TAURI_SIGNING_PRIVATE_KEY` to the key file's content and `TAURI_SIGNING_PRIVATE_KEY_PASSWORD`
  to an empty string. On release day the Windows installer CI attached to the GitHub Release is signed there ("Release
  day" below, step 3), so the download and the update are one build. A Windows release shell can instead build and
  sign it with the release config, which turns the updater artifacts on:
  ```bash
  npm run tauri build -- --config src-tauri/tauri.release.conf.json            # Windows: the NSIS installer + .sig
  ```
  A build without that config (local tries, CI without the key) makes no `.sig` and is never offered as an update.
- Publish: `php artisan echoledger:publish-release <installer> --platform=windows --app-version=1.5.1
  --signature=<installer>.sig`. The Mac is released from CI's self-signed build (below).
- Losing the private key means no more updates for installed apps (they only trust that key): keep the offline backup.

## The release page: hidden first, public last
Everybody downloads through four short links that never change,
`https://github.com/skillLeo/echo-ledger/releases/latest/download/<file>`, and they lead to the page that is public and
"latest". So a person makes the page and a person publishes it, never a build. The jobs "Attach ..." of "Desktop (macOS)"
and "Desktop (Windows)" put their files on the tag's one hidden page (a draft). They stop, say why and change nothing when
the tag has no page, when its page is public already, when it has more than one, and when a beta's page is not a
pre-release. When GitHub gives no answer they stop too: that is no reason to make a page, run the job again.

1. **Before the tag, make the hidden page.** `--notes ""` has to be there: without it `gh` asks questions, and one of the
   answers is "Publish release".
   ```bash
   export GH_REPO=skillLeo/echo-ledger v=1.9.0
   gh release create "v$v" --draft --latest=false --title "EchoLedger $v" --notes ""
   ```
   A beta (`v=1.9.0-beta.1`) is a pre-release from the start and never "latest": add `--prerelease` to that command. A
   hidden page that was made without it gets it with `gh release edit "v$v" --prerelease`.
2. **Then the tag.** Its builds attach the first three files below. A job that stopped is started again ("Re-run failed
   jobs") once the page is right.
3. **Add the other five by hand** with `gh release upload "v$v" <files>`: the same three under the names of the short
   links, the signed APK and the checksums. This names each one that is not on the page:
   ```bash
   have=$(gh release view "v$v" --json assets --jq '.assets[].name')
   for file in "EchoLedger_${v}_aarch64.dmg" "EchoLedger_${v}_x64.dmg" "EchoLedger_${v}_x64-setup.exe" \
     EchoLedger-Mac-AppleSilicon.dmg EchoLedger-Mac-Intel.dmg EchoLedger-Windows-Setup.exe EchoLedger-Android.apk SHA256SUMS.txt; do
     printf '%s\n' "$have" | grep -qxF "$file" || echo "MISSING: $file"
   done
   ```
4. **Make it public** only when nothing is missing and every file was tried. `--verify-tag` looks only together with
   `--tag`, and without a tag on GitHub publishing would make one from the main branch:
   ```bash
   gh release edit "v$v" --draft=false --prerelease=false --latest --tag "v$v" --verify-tag
   ```
   A beta instead: `gh release edit "v$v" --draft=false --prerelease --latest=false --tag "v$v" --verify-tag`.
5. **Right after it, look at the four links:**
   ```bash
   for file in EchoLedger-Mac-AppleSilicon.dmg EchoLedger-Mac-Intel.dmg EchoLedger-Windows-Setup.exe EchoLedger-Android.apk; do
     link="https://github.com/$GH_REPO/releases/latest/download/$file"
     echo "$(curl -sIL -o /dev/null -w '%{http_code}' "$link") $(curl -sI -o /dev/null -w '%{redirect_url}' "$link")"
   done
   ```
   Each line has to begin with `200` and name `/download/v$v/` (after a beta: still the last final version). GitHub keeps
   each answer for one or two minutes, so look a second time after that.
6. **The way back,** as soon as a link does not answer `200`, with `old` standing for the version before, whose page stays
   public for this:
   ```bash
   gh release edit "v$old" --latest
   gh release edit "v$v" --draft
   ```
   The first line brings the four links back, the second hides the new page. Look at the links again (step 5). The page is
   hidden now, so the files can be repaired and the jobs can attach again. They replace only their own three, and step 3
   compares names, not contents: put the other five there again as well, `gh release upload "v$v" <files> --clobber`.

## Releasing the Mac build (since v1.8.1)
Decided for v1.8.1 (docs/SIGNING.md): CI builds the self-signed `.dmg` and `EchoLedger.app.tar.gz`, the release shell
signs that `.app.tar.gz` with `tauri signer sign` (keeping the version binding; the updater key never goes to GitHub),
and before `echoledger:publish-release` it checks that `codesign -d -r-` on the packaged app pins the self-signed
certificate. A Mac build from a branch other than main or v1.1 is ad hoc and is never released.

1. Make the hidden page first, `gh release create v1.8.1 --draft --latest=false --title "EchoLedger 1.8.1" --notes ""`
   ("The release page" above). Then tag the release on main or v1.1 (`git tag v1.8.1 && git push origin v1.8.1`) and wait
   for "Desktop (macOS)" to pass on both chips. Its "Check the signature" step must say "Signed with the self-signed
   identity".
2. In the release shell, download both chips' artifacts of that run, one folder each. Only this repository's own green
   run of the tag at the tag's commit counts (the tag's push, or a run started by hand on the tag), never a pull
   request's and never another branch's at the same commit:
   ```bash
   export GH_REPO=skillLeo/echo-ledger TAG=v1.8.1
   commit=$(git rev-parse "$TAG^{commit}")
   run=$(gh api -X GET "repos/$GH_REPO/actions/workflows/desktop-mac.yml/runs" -f head_sha="$commit" -f status=success \
     --jq '[.workflow_runs[] | select(.head_repository.full_name == env.GH_REPO and .head_branch == env.TAG and (.event == "push" or .event == "workflow_dispatch"))][0].id // empty')
   gh run download "${run:?no green run of the tag yet}" -n EchoLedger-mac-apple-silicon -D release/mac-arm
   gh run download "$run" -n EchoLedger-mac-intel -D release/mac-intel
   ```
3. With the updater key in the environment (`TAURI_SIGNING_PRIVATE_KEY` = the key file's content,
   `TAURI_SIGNING_PRIVATE_KEY_PASSWORD` = empty), check and sign each chip from `desktop/`:
   ```bash
   sh scripts/release-mac.sh ../release/mac-arm 1.8.1
   sh scripts/release-mac.sh ../release/mac-intel 1.8.1
   ```
   For each, `scripts/release-mac.sh` first checks the downloaded `EchoLedger.app.tar.gz` holds `EchoLedger.app` and
   nothing else (`scripts/check-mac-archive.sh`: every entry under `EchoLedger.app/`, no `..` or absolute path, no path
   twice, no hard link, no symbolic link out of the app) and only then unpacks it; it mounts the `.dmg` read-only and
   stops unless both apps are this version, pass `scripts/check-mac-signature.sh --pinned` and are the same build (one
   CDHash). The check means: valid and strict (`codesign --verify --deep --strict`), the hardened runtime
   (`codesign -dv`), the microphone and Apple events allowed (`codesign -d --entitlements - --xml`), signed with the
   certificate whose SHA-256 is the one in docs/SIGNING.md, and `codesign -d -r-` reads
   `designated => identifier "com.echoledger.desktop" and certificate leaf = H"<that certificate's SHA-1>"`. It then packs
   a fresh `release/EchoLedger.app.tar.gz` from the checked app (sorted names, owner root, no extended attributes, so the
   same app gives the same file), checks it the same way and that it unpacks to the same CDHash, and only then runs
   `npx tauri signer sign --app-version 1.8.1 release/EchoLedger.app.tar.gz` (the version is bound into the signature,
   as `tauri build` does for `requireSignedVersion`), which writes `release/EchoLedger.app.tar.gz.sig`. The downloaded
   archive is never signed.
4. Copy each folder's `.dmg`, `release/EchoLedger.app.tar.gz` and `release/EchoLedger.app.tar.gz.sig` to the server and
   run the command the script printed, once per chip:
   ```bash
   php artisan echoledger:publish-release EchoLedger_1.8.1_aarch64.dmg --platform=macos-arm --app-version=1.8.1 \
     --updater-file=EchoLedger.app.tar.gz --signature=EchoLedger.app.tar.gz.sig
   ```
   (`--platform=macos-intel` with the Intel folder's files.) Only then does `/downloads/desktop.json` offer it.
5. On a Mac with the previous self-signed version: Settings → About → Check for updates, restart, and the microphone,
   system audio and Screen Recording are still allowed (the first self-signed build asks once for all three).

## Release day: the update feed, step by step
What installed apps read is `<server>/downloads/desktop.json`. Nobody writes that file: `DownloadsController::desktop`
builds it on each request from the releases that `echoledger:publish-release` stored with a signature. It offers the
newest signed version and lists only the platforms published at that version (`darwin-aarch64`, `darwin-x86_64`,
`windows-x86_64`). Each package URL is `<address>/downloads/files/<name>`, on the address the feed was asked on when
it is `APP_URL` or one of `ECHOLEDGER_OTHER_URLS` (`web/app/Support/ServerNames.php`), else on `APP_URL`. The app takes
a package only from the server it is signed in to (same scheme, host and port), so the address apps sign in to must be
one of those. Today `APP_URL` and the repository variable `ECHOLEDGER_DEFAULT_SERVER` are the same address (checked
24 Dec 2026). If the main host ever moves (to echoledger.app, say), change the two together and list the old address
in `ECHOLEDGER_OTHER_URLS`: installed apps keep signing in to the old address, and their feed keeps listing packages
on it. The answer may be cached for 5 minutes (`Cache-Control: max-age=300`). Apps check about 45 s after they start and then every 6 hours,
so every running app has the update within about 6 hours of the publish. A Microsoft Store (MSIX) install never checks:
the Store updates it (`updates::runs`, and the "updater off" row of `src-tauri/src/package_check.rs`, which passed on a
real MSIX install).

The order, with `v=1.9.0` standing for the release's version:
1. **The version, the hidden page, then the tag.** The release commit carries `$v` everywhere:
   `node tools/release-version.mjs "$v" <phone version code>` sets it in the seven files that hold it
   (desktop/package.json and its lock, Cargo.toml and its lock, tauri.conf.json, the test that holds it, and the phone's
   versionName and versionCode), and refuses a version that is not above the newest `v*` tag or a phone code that is not
   above every installed build (installed apps would never update to it). Run the desktop tests and commit. Make the
   hidden page, `gh release create "v$v" --draft --latest=false --title "EchoLedger $v" --notes ""` ("The release page"
   above, also for a beta), and only then `git tag "v$v" && git push origin "v$v"` on main or v1.1. "Desktop (macOS)" and
   "Desktop (Windows)" build it and attach the `.dmg` files and the Windows installer to that page. It stays hidden until
   step 5.
2. **Sign the Mac packages** in the release shell, one folder per chip ("Releasing the Mac build" above, steps 2 and 3:
   `scripts/release-mac.sh`).
3. **Sign the Windows installer that is on the GitHub Release.** CI has no updater key, so its installer has no `.sig`.
   Sign that exact file in the same release shell, so the GitHub download and the update are the same build. The
   updater installs the NSIS installer itself:
   Like the Mac's, only this repository's own green run of the tag at its commit; and the installer is signed only when
   it is byte for byte a file of the tag's GitHub Release (its SHA-256 is one of the Release's asset digests, whatever
   the file is called there):
   ```bash
   export GH_REPO=skillLeo/echo-ledger TAG="v$v"
   commit=$(git rev-parse "$TAG^{commit}")
   run=$(gh api -X GET "repos/$GH_REPO/actions/workflows/desktop-windows.yml/runs" -f head_sha="$commit" -f status=success \
     --jq '[.workflow_runs[] | select(.head_repository.full_name == env.GH_REPO and .head_branch == env.TAG and (.event == "push" or .event == "workflow_dispatch"))][0].id // empty')
   gh run download "${run:?no green run of the tag yet}" -n EchoLedger-windows-x64 -D ../release/windows
   setup=$(find ../release/windows -name "EchoLedger_${v}_x64-setup.exe")
   sum=$(shasum -a 256 "$setup" | cut -d' ' -f1)
   if gh release view "$TAG" --json assets --jq '.assets[].digest' | grep -qx "sha256:$sum"; then
     npx --no-install tauri signer sign --app-version "$v" "$setup"     # writes "$setup.sig"
   else
     echo "Not a file of the GitHub Release $TAG: nothing signed." >&2
   fi
   ```
4. **Check every signature as the installed apps will**, before anything goes to the server (from `desktop/`):
   ```bash
   node scripts/check-updater-signature.mjs --version "$v" \
     ../release/mac-arm/release/EchoLedger.app.tar.gz ../release/mac-arm/release/EchoLedger.app.tar.gz.sig \
     ../release/mac-intel/release/EchoLedger.app.tar.gz ../release/mac-intel/release/EchoLedger.app.tar.gz.sig \
     "$setup" "$setup.sig"
   ```
   One `ok` line per package, or `REFUSED` with why. It checks what every installed app checks: the key is the one
   in `src-tauri/tauri.conf.json` (key id `FBF4156A0A9B5B35`), the signature is of that very file with its trusted
   comment intact, and it names `version:$v` (`requireSignedVersion`). A refused signature would be refused by every
   app, so nothing goes to the server until each line says `ok`.
5. **Make the page public, then publish on the server.** The page goes first ("The release page" above, steps 3 to 5:
   the files, public, the four links). It offers no app an update, only the server does. Then copy the files there and
   publish the three desktop builds one after the other (Android as in mobile/RELEASE.md):
   ```bash
   php artisan echoledger:publish-release "EchoLedger_${v}_x64-setup.exe" --platform=windows --app-version="$v" \
     --signature="EchoLedger_${v}_x64-setup.exe.sig"
   php artisan echoledger:publish-release "EchoLedger_${v}_aarch64.dmg" --platform=macos-arm --app-version="$v" \
     --updater-file=EchoLedger.app.tar.gz --signature=EchoLedger.app.tar.gz.sig     # files of release/mac-arm
   php artisan echoledger:publish-release "EchoLedger_${v}_x64.dmg" --platform=macos-intel --app-version="$v" \
     --updater-file=EchoLedger.app.tar.gz --signature=EchoLedger.app.tar.gz.sig     # files of release/mac-intel
   ```
   While only some are published, the other apps read "Your server has an update, but not for this computer yet" and
   stay as they are.
6. **Check the feed:** the version, the three platforms, each URL on the server's own address, and each URL downloads,
   then each package against its signature exactly as the feed gives them
   (`node scripts/check-updater-signature.mjs --manifest "https://<server>/downloads/desktop.json"`):
   ```bash
   curl -s "https://<server>/downloads/desktop.json" | jq '{version, platforms: (.platforms | map_values(.url))}'
   curl -s "https://<server>/downloads/desktop.json" | jq -r '.platforms[].url' | while read -r url; do
     curl -sI "$url" | head -1
   done
   ```
7. **On a test device with the previous version:** Settings → About → Check for updates, Restart, and the new version
   starts. Then remove older GitHub Releases, but keep the one before this version: it is the way back.

To see the whole update work without real keys, run "Desktop (update dry run)"
(`.github/workflows/desktop-update-dryrun.yml`, `scripts/update-dryrun.sh`) on a GitHub macOS runner. It builds N
and N+1 with throwaway keys, signs N+1 as `scripts/release-mac.sh` does, and serves a feed shaped like the server's on
localhost. It checks that N finds N+1, verifies, keeps, installs and restarts as N+1, and that a package signed with
another key, or offered under another version, is refused. It passed every case on 24 Dec 2026 (1.6.0 to 1.6.1).

## Privacy checklist per release
- No telemetry or analytics crates (`cargo tree | findstr /i "analytics telemetry"` must be empty). The one exception is
  `sentry` (error reports, `src/error_reports.rs`, owner's decision of 23 Dec): `cargo tree -e features -i sentry` shows
  only the features `backtrace`, `contexts`, `panic` and `reqwest`, and a release build gets its DSN only from the
  repository variable `SENTRY_DSN_DESKTOP` (docs/runbooks/MONITORING.md).
- Provider keys never in the binary: `strings` the installer for `sk_`, `xi-api-key`, AssemblyAI key formats.
- Device token lives only in the OS keychain (Windows Credential Manager / macOS Keychain).
