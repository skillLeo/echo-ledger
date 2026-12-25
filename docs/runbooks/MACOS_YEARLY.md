# macOS: the yearly check

Apple shows the next macOS in June (first developer beta) and releases it in September. Each year, check before the
release that the Mac app still works, what Apple is taking away, and whether the Intel half can go. About half a day in
June, one hour in September.

## The dates that drive this

| What | When | What it means for us |
|---|---|---|
| macOS 26 is the last macOS for Intel Macs | since September 2025 | Intel Macs stay on macOS 26. Apple said they get security updates for about three years: until about autumn 2028. |
| macOS 27 is the last macOS with full Rosetta | since September 2026 | An Intel-only copy still opens on an Apple silicon Mac, through Rosetta, with a warning (macOS 26.4 and later warn already). |
| macOS 28 keeps only a small Rosetta for old games | expected September 2027 | An Intel-only copy of EchoLedger will **not open** on an Apple silicon Mac. Every Apple silicon Mac must run an Apple silicon or Universal copy by then. |

Sources: Apple's developer news ["Upcoming changes to Rosetta support"](https://developer.apple.com/news/?id=w5ngl9k2)
and ["About the Rosetta translation environment"](https://developer.apple.com/documentation/apple-silicon/about-the-rosetta-translation-environment).
Check both again each June: Apple has changed details before (macOS 27.2 stopped upgrades from removing Rosetta).

## Every June: the new macOS beta

Never on the owner's daily Mac. Use a spare Apple silicon Mac, a second APFS volume, or a macOS virtual machine (the
Virtualization framework runs a macOS beta on Apple silicon). The person who drives the test devices does it, in the
agreed Mac hours.

1. **Install** the first developer beta, then the latest signed release of EchoLedger (check it first with
   `sh desktop/scripts/check-mac-signature.sh path/to/EchoLedger.app --pinned`).
2. **Smoke test:** `sh desktop/scripts/smoke-mac.sh path/to/EchoLedger.app`. It must exit 0 with no new crash report.
   GitHub's runners only have released macOS versions, so CI cannot do this step.
3. **By hand**, each a short check, written in the log below:
   - the microphone and the other side's audio in a test call (the system audio tap needs macOS 14.4 or later);
   - Screen Recording: the permission prompt and a screen moment of a meeting window (ScreenCaptureKit);
   - the floating windows over a full-screen meeting app and across Spaces;
   - notifications with their buttons, Touch ID (if the Mac has it), Send to WhatsApp, and the update check;
   - `sysctl -n sysctl.proc_translated` in Terminal prints `0` on Apple silicon for a native app.
4. **Deprecations:** read the "Deprecations" and "Known issues" parts of Apple's release notes for the beta and compare
   them with the list below. Then build the desktop app with the newest objc2 crates (they follow the new SDK headers
   and mark deprecated calls) and read the warnings of `cargo clippy --target aarch64-apple-darwin`.
5. **Write down** what broke on the board as BUG lines for the desktop owner, with the beta's build number. A problem
   that would stop recording or the floating windows is at least S1: it must be fixed before the September release.

### Apple calls to watch

Refresh the list each June:
`grep -rhoE '\bCG[A-Z][A-Za-z]+|\bAudioHardware[A-Za-z]+|NSSharingService[A-Za-z]*' desktop/src-tauri/src | sort | uniq -c`
and `grep -rn 'allow(deprecated)' desktop/src-tauri/src`.

| Call | Where | Why it is on the list | If Apple removes or changes it |
|---|---|---|---|
| `NSSharingService.sharingServicesForItems` | share_sheet/mac.rs | Deprecated since macOS 13 (still works) | Send to WhatsApp would need the standard share picker instead |
| `CGSMainConnectionID`, `CGSCopyManagedDisplaySpaces` | spaces.rs | Private WindowServer functions, looked up by name when the app starts | The lookup finds nothing and the app goes on without Spaces information: check that the floating windows still show over full-screen apps |
| `CGWindowListCopyWindowInfo`, `CGWindowListCreateDescriptionFromArray` | privacy/ and mac_check.rs: which windows are in front, and whether a window is hidden from screen capture; after_call_card.rs: whether a full-screen app is in front when a call ends (then no card is shown) | Apple moves window lists to ScreenCaptureKit (the window image calls went in macOS 15) | These checks must move to `SCShareableContent` |
| `AudioHardwareCreateProcessTap` and the aggregate device calls | system audio | New in macOS 14.2 and still changing | The other side's audio stops: S0 for calls |
| `CGPreflightScreenCaptureAccess`, `CGRequestScreenCaptureAccess` | permissions | Screen Recording rules change most years (monthly re-prompts in macOS 15) | The permission screen and its help text change |
| `CGEventSourceKeyState`, `CGEventSourceButtonState`, `CGEventCreate` | overlay/pointer.rs: the pointer and the Enter key over the floating windows | Input monitoring rules | The floating windows stop reacting to the pointer or Enter |

## Every September: the release

1. On release day, run the smoke test again on the released version (same steps as June, items 2 and 3).
2. **Xcode and SDK:** GitHub adds the new Xcode to its `macos-15` and `macos-15-intel` images a few weeks after the
   release, and a new image (`macos-26` and so on) later. Read `xcodebuild -version` in the desktop CI log; when the
   new Xcode is the default, run one CI build and the smoke test. Move `.github/workflows/desktop-mac.yml` to a newer
   image only after a green run on it.
3. **Lowest macOS:** stays 14.4 (`desktop/src-tauri/tauri.macos.conf.json`, checked by `tests/app_config.rs`): the
   system audio tap needs it. Raise it only when the owner decides, and say so on the downloads page.
4. **Signing:** the app is self-signed until the owner's Apple Developer account exists; then Developer ID signing and
   notarization come first, before any wide release. Each year check that a downloaded copy still opens the way
   docs/USER_GUIDE.md says (since macOS 15 a blocked app opens from System Settings → Privacy & Security → Open
   Anyway, not with Control-click).

## The Intel half

- Ship Intel code (the Intel build today, the Universal build's Intel half later) **as long as Apple ships security
  updates for macOS 26 on Intel Macs**. Check Apple's security releases page each June; expected end: about autumn 2028.
- Every release has both halves until then: `lipo -archs` on every Mach-O in the app lists `arm64` (and `x86_64` for
  the Universal build). `desktop/scripts/release-mac.sh` checks the chip of each build.
- **The owner decides** when to drop the Intel half. The plan when it goes: the downloads page loses the Intel line,
  `/downloads/desktop.json` keeps pointing Intel Macs at the last Intel build, and the release notes say which version
  was the last for Intel Macs.
- An Intel copy must never be installed on an Apple silicon Mac, and never on the owner's Mac.

## Log

| Date | macOS (build) | Mac | Smoke test | By hand | Deprecations found | Done by |
|---|---|---|---|---|---|---|
| | | | | | | |
