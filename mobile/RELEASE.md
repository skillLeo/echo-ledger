# Releasing EchoLedger for Android

EchoLedger for Android is distributed as a signed APK that you sideload (the website build, flavor `full`). Since
v1.5 there is also a Google Play build (flavor `play`) without the features Play does not allow: call capture through
the shell-UID helper, the special-use foreground services and the call log. See DISTRIBUTION.md for what each build
has, the Play Console drafts and how the website build updates itself.

## Build

Prerequisites: JDK 21 (the one bundled with Android Studio works) and Android SDK platform 37 with build-tools 37.

```powershell
# Windows
$env:JAVA_HOME = "$env:LOCALAPPDATA\Android\Sdk\jdk"   # or Android Studio's jbr folder
.\gradlew.bat assembleFullDebug                         # app/build/outputs/apk/full/debug/app-full-debug.apk
.\gradlew.bat assembleFullRelease                       # needs signing, see below
.\gradlew.bat bundlePlayRelease                         # the Google Play bundle (DISTRIBUTION.md)
```

```bash
# macOS / Linux
./gradlew assembleFullRelease
```

Release builds are minified with R8 and resource-shrunk. `proguard-rules.pro` keeps the classes that are reached
by reflection:

- the AIDL stubs;
- the helper entry point `HelperMain`, launched by `app_process`;
- the Shizuku user-service class;
- the kotlinx-serialization models.

## Signing

Every build people install is signed with the release key; a debug key never signs one, and no signing history
(v3 rotation proof) names one: with a debug key in the history, `PackageManager.checkSignatures` would match any
debug-signed APK to the release app, so a debug-signed test APK could run its code inside the app.

- **Website build:** `assembleFullRelease` with no keystore configured gives
  `app/build/outputs/apk/full/release/app-full-release-unsigned.apk`. The person who holds the release key aligns and
  signs it with that key alone (APK Signature Scheme v3), then runs the check below. On release day that file comes
  from CI, so the APK that passed CI's checks is the one released: "Android release build" keeps it as the artifact
  `EchoLedger-android-full-release-unsigned` (14 days). Only this repository's own green run of the tag counts:
  ```bash
  export GH_REPO=skillLeo/echo-ledger TAG="v$v"
  commit=$(git rev-parse "$TAG^{commit}")
  run=$(gh api -X GET "repos/$GH_REPO/actions/workflows/android-release.yml/runs" -f head_sha="$commit" -f status=success \
    --jq '[.workflow_runs[] | select(.head_repository.full_name == env.GH_REPO and .head_branch == env.TAG and (.event == "push" or .event == "workflow_dispatch"))][0].id // empty')
  gh run download "${run:?no green run of the tag yet}" -n EchoLedger-android-full-release-unsigned -D ../release/android
  cd ../release/android
  zipalign -P 16 -f 4 app-full-release-unsigned.apk app-full-release-aligned.apk
  apksigner sign --ks <release keystore> --ks-key-alias <alias> --v2-signing-enabled true --v3-signing-enabled true \
    --out app-full-release.apk app-full-release-aligned.apk
  ```
  (`zipalign` and `apksigner` are in the Android SDK's build-tools 37; `-P 16` keeps native libraries on 16 KB pages.)
- **Google Play build:** `bundlePlayRelease` gives `app/build/outputs/bundle/playRelease/app-play-release.aab`, signed
  with the upload key. Play App Signing signs what people install with our release key, which is handed to Play once
  with Play's PEPK tool (an encrypted export), so the Play and website builds carry the same certificate.
- **Version code:** always higher than every build installed anywhere (2.2.0 was 42; the highest installed is 43). The
  release branch sets it.

Gradle can also sign the website build itself, from `mobile/keystore.properties` (`storeFile`, `storePassword`,
`keyAlias`, `keyPassword`) or the environment variables `ECHOLEDGER_KEYSTORE`, `ECHOLEDGER_KEYSTORE_PASSWORD`,
`ECHOLEDGER_KEY_ALIAS` and `ECHOLEDGER_KEY_PASSWORD`. Neither is committed (`*.jks` and `keystore.properties` are
ignored); without them the release APK is unsigned, which Android will not install.

### Before publishing

```bash
bash scripts/check-release-apk.sh app-full-release.apk --library release.sha256 # the run's EchoLedger-android-library-checksums
apksigner verify --print-certs app-full-release.apk     # publish the certificate digest next to the download
```

The check refuses a debuggable or test-only APK, one that R8 did not minify in release mode, one that carries
kotlinx-coroutines' debug agent or the emulator's host address (a debug-only path left in), and one signed with a
debug key or with a debug key in its signing history. It also refuses one without the library that holds the rules of a
call, with the library made for tests, or with another one than the run built from this source
(`services/madad-phone/README.md`). A build on a computer needs `services/madad-phone/build.sh` first. CI runs it when `mobile/` changes on v1.1 or main, and on any
branch by hand (the unsigned APK, `.github/workflows/android-release.yml`), and `php artisan echoledger:publish-release`
refuses the same APKs on the server.

Always sign updates with the same key: Android refuses an update whose certificate does not match the installed app.
2.2.0 and earlier were signed with a debug key, so they cannot update to a release-signed build: they are uninstalled
once (after checking that every recording shows as uploaded) and the new build installed. The downloads page says so.

### Publish

The version and code come from the signed APK itself, never typed by hand. The server reads them from the APK too and
refuses a `--code` that disagrees; the code is passed only as digits, so a badging line without one publishes nothing:

```bash
badging=$(aapt2 dump badging app-full-release.apk | head -1)   # package: name='…' versionCode='43' versionName='2.3.0' …
code=$(printf '%s' "$badging" | sed -nE "s/.*versionCode='([0-9]+)'.*/\1/p")   # digits, or empty
name=$(printf '%s' "$badging" | sed -nE "s/.*versionName='([^']+)'.*/\1/p")
if [ "$name" = "$v" ]; then
  case "$code" in
    '' | *[!0-9]*) echo "No version code read from the APK: nothing published." ;;
    *) php artisan echoledger:publish-release app-full-release.apk --platform=android --app-version="$v" --code="$code" ;;
  esac
else
  echo "The APK says ${name:-no version name}, not $v: nothing published."
fi
```

### Testing beside the release app

Debug builds are another app, `com.echoledger.mobile.debug`, named "EchoLedger Debug": they install beside the release
app, never over it, each with its own data, sign-in, helper hand-off (`com.echoledger.mobile.debug.handoff`) and
Shizuku permission. Instrumented tests target the debug app, and their `clearPackageData` clears only its data; Android
refuses a debug-signed test APK against the release app ("Permission Denial … does not have a signature matching the
target"). For App Links and phone passkeys against a local server, that server's `.env` sets
`ECHOLEDGER_ANDROID_PACKAGE=com.echoledger.mobile.debug` and the debug key's SHA-256 in
`ECHOLEDGER_ANDROID_FINGERPRINTS`.

## Sideloading

1. Copy the APK to the phone, or serve it over HTTPS from your EchoLedger server.
2. Open it and allow **Install unknown apps** for the browser or file manager when Android asks.
3. On Android 14 and later, Play Protect may warn about an app from an unknown developer: choose **More details →
   Install anyway**. Android 15 can also ask for a one-time confirmation.
4. Open EchoLedger and pair it from **Admin → Devices → Pair a device**: tap **Scan QR code** and point the camera at
   the code, or enter the server address and the code by hand. Scanning with the phone's own camera app only shows
   the QR text; use the scanner inside EchoLedger.

ADB alternative: `adb install -r app-full-release.apk`.

## Call capture setup (Android 14+)

Recording the far side of WhatsApp calls needs the capture helper running as the shell user. The in-app **Setup**
screen walks through it. You can start the helper with Shizuku or with ADB.

**Option A: Shizuku (recommended)**

1. Install Shizuku from its official GitHub releases or Play listing.
2. Start Shizuku with **Wireless debugging**. Pairing uses a 6-digit code and is needed only the first time.
3. In EchoLedger, tap **Connect via Shizuku** and grant the permission.

The helper runs as a Shizuku user service until the phone reboots. After a reboot, start Shizuku again; you do not
need to pair again.

**Option B: ADB from a computer**

Run the command shown in Setup once after every reboot (it names the app it is for: a debug build's says
`com.echoledger.mobile.debug`):

```bash
adb shell "CLASSPATH=$(pm path com.echoledger.mobile | cut -d: -f2) nohup app_process /system/bin \
  com.echoledger.mobile.capture.HelperMain com.echoledger.mobile.handoff >/dev/null 2>&1 &"
```

The helper hands its binder to the app through `BinderHandoffProvider`. The provider accepts calls only from UID
2000 (shell), UID 0 or the app itself. Reinstalling the app changes its `pm path`, so run the command again after
every update.

**Keep-alive on Samsung and other OEM builds**

- Set **Settings → Apps → EchoLedger → Battery** to **Unrestricted**.
- Remove EchoLedger from **Sleeping apps** and **Deep sleeping apps**.
- See dontkillmyapp.com for instructions specific to your phone model.

## Updates

1. Bump `versionCode` (always increasing) and `versionName` in `app/build.gradle.kts`.
2. Rebuild and re-sign with the same key.
3. Publish it on the server (`php artisan echoledger:publish-release`): installed website builds offer it within
   12 hours (DISTRIBUTION.md). Or install over the existing app. Local recordings stay in `noBackupFilesDir`, encrypted with the app's Keystore
   key, so they survive updates but not uninstalls.

The Shizuku user service is versioned by `versionCode`. After an update, EchoLedger restarts the helper on the
next connect.

## Privacy checklist per release

- **No analytics or telemetry SDKs.** `.\gradlew.bat :app:dependencies --configuration fullReleaseRuntimeClasspath`
  (and `playReleaseRuntimeClasspath`) must not list Firebase, Crashlytics or other analytics libraries. The one
  reporting library is `io.sentry:sentry-android-core` (with `io.sentry:sentry`) for error and crash reports; no
  `sentry-android-ndk`, `-replay`, `-fragment`, `-okhttp`, `-timber` or the Sentry Gradle plugin.
- **Error reports.** Build with the phone project's DSN: `-PSENTRY_DSN_PHONE=https://…@….ingest.de.sentry.io/…` (or the
  `SENTRY_DSN_PHONE` environment variable; not a secret, never committed). Without it the build sends nothing.
  Reports start only while Settings › Privacy & data › Send error reports is on (on by default) and are scrubbed on
  the phone (`reports/ErrorScrub.kt`: no message text, user, request, breadcrumbs, device name, screenshots or view
  hierarchy).
- **No provider keys in the APK.** `unzip -p app-full-release.apk classes*.dex | strings` must not contain `sk_`,
  `xi-api-key` or AssemblyAI keys. The app receives only short-lived streaming tokens from the server.
- **Cleartext traffic is off** in release builds (`network_security_config.xml`). Only the debug build allows
  `localhost` and `10.0.2.2`.
- **Secrets are encrypted at rest.** The device token is sealed with a Tink AEAD keyset wrapped by the Android
  Keystore. Recordings are encrypted with Tink streaming AEAD in no-backup storage, and
  `data_extraction_rules.xml` excludes them from cloud backup and device transfer.
- **Capture is always visible.** A notification is shown whenever capture is armed or recording. Voice notes are
  never recorded automatically; they are imported only when you share them to EchoLedger.
