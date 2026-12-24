# Signing the desktop app

Three different signatures matter for EchoLedger on Windows and the Mac:

| Signature | Who checks it | Without it |
|---|---|---|
| Windows code signing (Authenticode) | Windows, SmartScreen | "Windows protected your PC" and "Unknown publisher" on the installer |
| Apple Developer ID + notarization | macOS Gatekeeper | "EchoLedger cannot be opened" the first time, and on macOS 15 and later right-click → Open no longer gets past it: System Settings → Privacy & Security → Open Anyway. macOS may also forget the app's permissions after each update |
| The updater key (minisign) | EchoLedger's own updater | Nothing is installed: the app only installs packages signed with this key |

The first two are bought; the updater key is ours (made 2026-11-04, see `desktop/RELEASE.md`). The GitHub Actions
workflows build signed apps when the secrets below exist and unsigned ones otherwise, so nothing breaks while no
certificate is bought.

## What the workflows do

| Workflow | Secrets present | Result |
|---|---|---|
| Desktop (Windows) | none | Unsigned NSIS installer (the run's summary says so), installed, smoke-tested and uninstalled on each Windows runner; on a v* tag attached to the tag's GitHub Release |
| Desktop (Windows) | `WINDOWS_CERTIFICATE`, `WINDOWS_CERTIFICATE_PASSWORD` | The certificate is imported into the runner's user store for the build; the Tauri bundler signs the app, the installer and the uninstaller with signtool by its thumbprint (SHA-256, timestamped); the step after the build fails unless Windows reports the installer as validly signed |
| Desktop (macOS) | none | Unsigned `.dmg` for Apple Silicon and Intel, each built, tested and smoke-tested on a real runner of its chip; on a v* tag both are attached to the tag's GitHub Release |
| Desktop (macOS) | `APPLE_CERTIFICATE`, `APPLE_CERTIFICATE_PASSWORD`, `APPLE_ID`, `APPLE_PASSWORD`, `APPLE_TEAM_ID` (all five) | Signed with the Developer ID certificate and the hardened runtime, notarized by Apple and stapled; `codesign`, `spctl` and `stapler` check it after the build |
| Desktop (macOS) | `MACOS_SELF_SIGNED_P12`, `MACOS_SELF_SIGNED_P12_PASSWORD`, and not the five `APPLE_*` secrets (since v1.8.1) | Signed with the self-signed identity "EchoLedger Development Signing" and the hardened runtime, not notarized; the check fails unless the app's designated requirement pins that certificate (`certificate leaf = H"…"`), so macOS keeps Screen Recording and the keychain across updates. With the `APPLE_*` secrets the Developer ID path wins |
| Both | `TAURI_SIGNING_PRIVATE_KEY` (and `TAURI_SIGNING_PRIVATE_KEY_PASSWORD`, empty for our key) | Also the updater package and its `.sig` (Windows: the installer; Mac: `EchoLedger.app.tar.gz`), uploaded with the run's artifacts |

Secrets go in GitHub → the repository → Settings → Secrets and variables → Actions. They are never printed, and runs
of pull requests from forks do not get them. A secret that is missing or empty counts as not there.

Only runs on `main`, `v1.1` and `v*` tags are given a signing secret (`SIGNING_REF` in both workflows): the Windows
certificate, the Developer ID or self-signed identity, and the updater key alike. Every other branch builds unsigned
even when the secrets are there, so no branch's code is handed one; the run's summary says which it was.

### Windows secrets
- `WINDOWS_CERTIFICATE`: the certificate with its private key as a `.pfx` file, base64. PowerShell:
  `[Convert]::ToBase64String([IO.File]::ReadAllBytes("echoledger.pfx")) | Set-Clipboard`; macOS:
  `base64 -i echoledger.pfx | pbcopy`.
- `WINDOWS_CERTIFICATE_PASSWORD`: the `.pfx` file's password.
- Optional repository variable (not a secret) `WINDOWS_TIMESTAMP_URL`: the certificate authority's timestamp server;
  DigiCert's `http://timestamp.digicert.com` otherwise. The timestamp keeps signatures valid after the certificate
  expires.

A `.pfx` file only exists for certificates whose key may leave the hardware: since June 2023 certificate authorities
issue new OV and EV code-signing keys only on a hardware token or in a cloud HSM (CA/Browser Forum rule). For those,
the bundler signs through a command instead of the thumbprint (`bundle.windows.signCommand`, where `%1` is the file),
for example with Azure Trusted Signing:

```json
{ "bundle": { "windows": { "signCommand": "trusted-signing-cli -e https://eus.codesigning.azure.net -a <account> -c <profile> -d EchoLedger %1" } } }
```

The import step in `.github/workflows/desktop-windows.yml` then writes this config instead of the thumbprint one
(the service's own secrets, such as `AZURE_CLIENT_ID`, `AZURE_CLIENT_SECRET` and `AZURE_TENANT_ID`, go in the step's
`env`). SSL.com eSigner (CodeSignTool), DigiCert KeyLocker (smctl) and Certum SimplySign work the same way with their
own tools. A USB token cannot be used from GitHub's runners: with one, releases are signed on the Windows laptop
(`npm run tauri build` with `certificateThumbprint` set to the token's certificate).

### Mac secrets
- `APPLE_CERTIFICATE`: the "Developer ID Application" certificate with its private key, exported from Keychain
  Access as a `.p12`, base64 (`base64 -i developer-id.p12 | pbcopy`).
- `APPLE_CERTIFICATE_PASSWORD`: the `.p12` file's password.
- `APPLE_ID`: the Apple Account email of the developer account.
- `APPLE_PASSWORD`: an app-specific password for it (appleid.apple.com → Sign-In and Security → App-Specific
  Passwords), never the account's own password.
- `APPLE_TEAM_ID`: the 10-character team id (developer.apple.com → Account → Membership details).
- Optional `APPLE_SIGNING_IDENTITY`: the certificate's name, e.g. `Developer ID Application: <Name> (<TEAM ID>)`;
  the bundler reads it from the certificate when it is not set.

### The Mac's self-signed identity (until the Developer ID)

An unsigned (ad hoc) Mac build has a new identity with every build, so macOS forgets its Screen Recording permission
after each update (v1.8 0.1 found the installed app with Screen Recording off for this reason). Until the Apple
Developer ID exists (Needs Hassam H9), every Mac build is signed with one self-signed certificate instead:

- Common name **EchoLedger Development Signing**, code-signing purpose only, RSA 2048, valid until 13 Nov 2036, SHA-256
  fingerprint `E4:E5:22:F7:CA:98:AC:2A:CA:82:59:0C:CB:7B:DF:84:FE:84:B7:30:1E:64:62:DB:A8:DA:E4:46:43:39:39:56`.
- Made on 2026-11-16 with `/usr/bin/openssl req -x509 -newkey rsa:2048 -nodes -days 3650` (extensions:
  `basicConstraints = critical, CA:false`, `keyUsage = critical, digitalSignature`, `extendedKeyUsage = critical,
  codeSigning`) and `/usr/bin/openssl pkcs12 -export` (LibreSSL; with OpenSSL 3 add `-legacy`, or `security import`
  can't read it). The .p12 (base64) is the secret `MACOS_SELF_SIGNED_P12`, its password `MACOS_SELF_SIGNED_P12_PASSWORD`.
- It exists only in those two GitHub secrets: no copy is kept anywhere else. Losing or renewing it costs every Mac one
  more "allow Screen Recording" (the requirement pins this certificate), so keep the secrets; make a new one only when
  it expires or leaks.
- Everyone allows the microphone, system audio and Screen Recording once more on the first self-signed build (the
  requirement changes once, from the build's hash to the certificate), and the stored sign-in may ask once for keychain
  access; after that all of them stay allowed across updates.
- Gatekeeper still treats the app as from an unidentified developer (first open: System Settings → Privacy & Security
  → Open Anyway) until the Developer ID and notarization replace it.

### The updater key
The workflows can make the updater's packages only with the private key in `TAURI_SIGNING_PRIVATE_KEY`. Today the key
stays outside GitHub (and outside the Mac): releases are built and signed in the release shell (`desktop/RELEASE.md`)
and the CI builds carry no `.sig`. Decided for v1.8.1: the key stays out of GitHub. CI builds the self-signed `.dmg` and `.app.tar.gz`; the release
shell signs that `.app.tar.gz` with `tauri signer sign` (keeping the version binding) and checks, before
`echoledger:publish-release`, that `codesign -d -r-` on the packaged app shows the pinned certificate leaf. Putting the
key in a secret instead would let every tagged build be
published as an update, but whoever can read the repository's secrets (or change a workflow on a branch that runs
with them) can then sign an update every installed app accepts. If it ever leaks, make a new key pair, ship one
release signed with the old key that carries the new public key, and only then retire the old one.

## Windows certificate options and costs

Approximate yearly prices, mid-2025, before tax; check the vendor's page before buying.

| Option | Who it is for | Cost per year | CI signing | Notes |
|---|---|---|---|---|
| OV code signing, cloud key (SSL.com eSigner, Certum SimplySign, DigiCert KeyLocker, GlobalSign) | A person or a company, identity checked | about $130–$500 for the certificate, plus the cloud signing plan where it is separate (SSL.com eSigner: about $20–$100 a month by volume) | Yes, through the vendor's signing tool (`signCommand`) | The usual choice for a solo developer. Shows the publisher name; SmartScreen warnings fade as the installer gains reputation with downloads |
| OV code signing on a USB token (Sectigo resellers, Certum) | Same | about $100–$300, token often included or about $50–$100 | No (sign on the Windows laptop) | Cheapest; releases must be built where the token is plugged in |
| EV code signing (token or cloud) | A registered company only | about $300–$700 | Cloud: yes | Since 2024 Microsoft no longer gives EV certificates instant SmartScreen reputation, so EV mostly buys stricter vetting, not fewer warnings |
| Azure Trusted Signing | Organisations with 3 years of history in the US, Canada, the EU or the UK, and individuals in the US and Canada (2025 terms) | $9.99 a month (Basic, 5,000 signatures) | Yes (`trusted-signing-cli`) | The cheapest managed option where it is offered; check whether it accepts us before planning on it |
| Self-signed certificate | Tests only | free | Yes | Windows treats it like no signature |

What we recommend: an OV certificate for "SkillLeo" (or Hassam as an individual) from a vendor with cloud signing, so
the "Desktop (Windows)" workflow can sign every tagged build; the token option if cost matters more than CI. The
publisher name in `tauri.conf.json` (`bundle.publisher`, now "SkillLeo") should be the certificate's name.

## The Microsoft Store's MSIX (Windows, first)

Windows ships through the Microsoft Store first, as an MSIX package with full trust. The Store signs what it publishes,
so Store installs show no SmartScreen warning and need no certificate of ours. The direct installer (NSIS) stays as
"Download the installer".

- **What CI makes.** Every "Desktop (Windows)" build packs `desktop/msix/EchoLedger-test-<chip>.msix`: the manifest is
  `desktop/src-tauri/windows/msix/AppxManifest.xml` and the script is `desktop/scripts/make-msix.ps1`. It uses a test
  identity (`EchoLedger.Test`, publisher `CN=EchoLedger Test`) and is signed with a throwaway certificate made inside
  the job. The "MSIX check" job installs it on Server 2025 and Server 2022 and proves, in the packaged app, sound
  capture, the microphone, a global shortcut, windows hidden from capture, start at login, links, file types, the tray
  icon and the updater being off (`desktop/scripts/msix-check.ps1`).
- **Once Partner Center gives the identity.** Set the repository variables `MSIX_IDENTITY_NAME` (Package/Identity/Name),
  `MSIX_PUBLISHER` (Package/Identity/Publisher, the `CN=…` string) and `MSIX_PUBLISHER_DISPLAY_NAME`
  (Package/Properties/PublisherDisplayName) from Partner Center › Product identity. Builds
  then also pack `desktop/msix/store/EchoLedger-<chip>.msix`, unsigned: that is the file to upload in the submission.
  They are variables, not secrets: they appear in the Store listing anyway.
- **What a package changes in the app** (`desktop/src-tauri/src/package.rs`):
  - start at login is the manifest's StartupTask, not the Run value;
  - Open with, "Transcribe with EchoLedger" and `echoledger://` links come from the manifest;
  - EchoLedger's own updater never runs, because the Store updates the app.

  The installer's EchoLedger keeps all of these as before.

## Apple Developer ID and notarization

| Item | Cost | Notes |
|---|---|---|
| Apple Developer Program (individual or organisation) | $99 a year | Needed for a Developer ID certificate. An organisation needs a D-U-N-S number; an individual signs as their own name |
| Developer ID Application certificate | included | Made by the Account Holder in Xcode → Settings → Accounts, or on developer.apple.com → Certificates; up to five per team |
| Notarization | included | Apple's notary service scans the app (usually a few minutes) and the ticket is stapled to it |

Without it the app works, with two costs, and the $99 a year fixes both:

1. **First launch.** Every person has to allow it once by hand: on macOS 15 and later right-click → Open no longer works,
   so it is System Settings → Privacy & Security → Open Anyway (docs/USER_GUIDE.md).
2. **Permissions after an update.** macOS ties a permission to the app's signature, and an unsigned app's changes with
   every build, so it may forget the microphone, system audio and Screen Recording after each update. The app re-checks
   them at every start and, when one that was granted is gone, says so once with the guided steps; a person still has to
   allow them again.

The signing and notarization workflow already exists (`.github/workflows/desktop-mac.yml`, "What the workflows do"
above): put the five `APPLE_*` secrets in place and the next build is signed and notarized, with nothing else to change.

## Checks after a signed build
- Windows: `Get-AuthenticodeSignature .\EchoLedger_*_x64-setup.exe` (Status `Valid`) or `signtool verify /pa /v
  <installer>`; on a clean Windows 11 machine the installer shows the publisher name.
- Mac: `codesign --verify --deep --strict --verbose=2 EchoLedger.app`, `spctl --assess --type execute --verbose=4
  EchoLedger.app` ("source=Notarized Developer ID"), `xcrun stapler validate EchoLedger.app`; a download opened on
  another Mac starts without the warning.
- Updates: the `.sig` next to each package goes to `echoledger:publish-release --signature=<file.sig>`, which refuses
  a signature made with another key, for another file or another version (the same checks as
  `desktop/scripts/check-updater-signature.mjs`); an installed app finds the update under Settings → About → Check for
  updates.
