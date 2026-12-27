# Desktop test builds: EchoLedger Test

A build of a branch named `ci/madad-…` is not EchoLedger. It is **EchoLedger Test**, an app of its own that can be installed beside EchoLedger on the same computer. It has its own recordings, sign-in and settings, and removing it leaves EchoLedger as it was.

Every other build (`main`, `v1.1`, `madad/main`, a `v*` tag, a pull request, any other branch) is EchoLedger, with the names every installed one has.

| | EchoLedger | EchoLedger Test |
|---|---|---|
| Identifier | `com.echoledger.desktop` | `com.echoledger.desktop.test` |
| Program file | `echoledger-desktop` | `echoledger-test` |
| Link | `echoledger://` | `echoledger-test://` |
| Updates itself | yes | never |
| Error reports | as its settings say | none |
| "Open with" and "Transcribe with EchoLedger" (Windows) | yes | never |
| Sign in with the browser | yes | no |

`desktop/src-tauri/tauri.test.conf.json` holds these names. `build.rs` tells the code which of the two it is (`TEST_APP` in `package.rs`).

## Switches that are always on

A test build can have switches built in (`ECHOLEDGER_TEST_FLAGS` in the two desktop workflows). **The server cannot turn these off**, and nor can a setting on the computer. To be rid of them, remove the app. The first line the app writes to its log names them. `build.rs` stops any build that would put such a switch into EchoLedger itself.

## Get one and start it

1. Open the run of "Desktop (macOS)" or "Desktop (Windows)" for the `ci/madad-…` branch and download its artifact: `EchoLedger-mac-apple-silicon` or `EchoLedger-windows-x64`.
2. Start it only if the step **EchoLedger Test beside EchoLedger** is green in that run. That step installs the released EchoLedger and the test build on one machine, runs both, removes one and looks at the other.
3. **Mac:** open the `.dmg` and copy "EchoLedger Test" into Applications. The build is not signed with our certificate, so the first start goes through System Settings → Privacy & Security → Open Anyway. macOS asks for the microphone and the system sound again after every new test build.
4. **Windows:** run the `…-setup.exe`. Windows may warn about an unknown publisher.

## Sign in

Use an email and a password, or a code. The browser sign-in is not offered: the server sends the browser back to `echoledger://`, and that opens EchoLedger.

With the repository variable `ECHOLEDGER_TEST_SERVER` set, that server is built in. While it is empty, the app asks for the address at its first start. It never uses EchoLedger's own server by itself. `http://` works only for this computer (`http://localhost:8000`).

## Tell the two apart

- The name in the Dock, in the taskbar and on the main window is "EchoLedger Test".
- The icon is the same for now, in the menu bar and by the clock too.

## With both open

- Neither takes the other's microphone for a call. On Windows this needs both apps to be new enough: an EchoLedger from before this page still sees EchoLedger Test as an unknown program that uses the microphone.
- **Both can record the same call.** Quit one of them, or turn off automatic recording in one, before a test call.
- **Both ask for the same keyboard shortcuts.** What one press does with both open has not been tried yet. Change them in one of the two.

## Remove it with everything it wrote

**Mac:** quit it, then delete:

- "EchoLedger Test" in Applications
- `~/Library/Application Support/com.echoledger.desktop.test`
- `~/Library/Caches/com.echoledger.desktop.test`
- `~/Library/WebKit/com.echoledger.desktop.test`
- `~/Library/LaunchAgents/EchoLedger Test.plist` (only when start at login was on)
- the items named `com.echoledger.desktop.test` in Keychain Access

`tccutil reset All com.echoledger.desktop.test` takes back its permissions.

**Windows:** Settings → Apps → EchoLedger Test → Uninstall, and tick the box that deletes its data. That covers `%APPDATA%\com.echoledger.desktop.test` and `%LOCALAPPDATA%\com.echoledger.desktop.test`. Its sign-in is in Credential Manager, in the entries whose names hold `com.echoledger.desktop.test`.

Every path here ends in `.test`. The same path without `.test` is EchoLedger's: leave it alone.
