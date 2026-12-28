# Microsoft Store: submission checklist

Everything Partner Center asks for, in the order it asks, with the answer to paste. The rules and their sources are
in [LAUNCH.md §4](../LAUNCH.md#4-microsoft-partner-center-msix-in-the-microsoft-store). The Store gets the MSIX
package (full trust), which the Store signs itself, so no code-signing certificate is needed. `<domain>` is the
product's own domain.

Owner steps are marked **Owner**: each takes under 5 minutes. The team does the rest in the owner's browser, in its own
tab.

## 0. What waits on what

1. The domain, with `support@<domain>` receiving mail. Partner Center accepts only a work address on the company's
   domain, never Gmail.
2. **Owner:** the company account (§1, the owner's step 3).
3. The name, the package identity and a Store package from CI (§2).
4. The [review account](review-account.md), with its sample content.

## 1. The company account (Owner, about 5 minutes plus Microsoft's checks)

1. Open [storedeveloper.microsoft.com](https://storedeveloper.microsoft.com), then Get started, then
   **Company account**. It is free.
2. Sign in with the Microsoft account the company will keep. Two-step sign-in goes to the owner's phone.
3. Business verification:
   - the D-U-N-S number, if it has arrived (faster);
   - otherwise the company's registration certificate as an official document (manual review, 3 to 5 business days).
4. Contact details:
   - the company's name exactly as registered;
   - the work email `support@<domain>`;
   - the support contact, which the listing shows: `support@<domain>`.
5. Accept the agreement.
6. Microsoft checks the company. Each check finishes in about a minute, or goes to a manual review of 2 to 5 business
   days. Then **Publish to Store** opens Partner Center.

## 2. Name, identity and package (team)

1. **Reserve the name.** Apps and games › New product › MSIX or PWA app › `EchoLedger`. A reserved name is kept for
   three months.
2. **Identity.** Product management › Product identity gives three values. Copy them exactly, as they are
   case-sensitive:
   - `Package/Identity/Name` → repository variable `MSIX_IDENTITY_NAME`;
   - `Package/Identity/Publisher` → repository variable `MSIX_PUBLISHER`;
   - `Package/Properties/PublisherDisplayName` → repository variable `MSIX_PUBLISHER_DISPLAY_NAME`. The package must
     carry exactly this name; without the variable it is `SkillLeo`, the default in `desktop/scripts/make-msix.ps1`.
3. **Build.** The release tag's run of `.github/workflows/desktop-windows.yml` makes the artifact
   `EchoLedger-windows-x64-msix`:
   - `msix/store/EchoLedger-x64.msix` is the one to upload. It is unsigned, and the Store signs it.
   - `msix/EchoLedger-test-x64.msix` is CI's own install check, signed with a certificate made for that run and then
     deleted. Never upload it.
   - The artifact is kept for 14 days: upload within that time, or run the build again.
   - The MSIX check (`desktop/scripts/msix-check.ps1`) never runs for a tag. Upload only after it has passed on a
     manual run of the same commit.
4. **What the package is.**
   - The app's version from `desktop/src-tauri/tauri.conf.json` with `.0` added. Each new submission needs a higher
     version.
   - x64 only for the first submission. Windows 11 on Arm runs it under emulation; Windows 10 on Arm can't run x64
     apps, so those PCs can't install it until there is an Arm64 package.
   - Windows 10 version 1809 or later.
   - The app's own updater stays off in the package, because the Store updates it.

## 3. The submission (team fills in, Owner submits)

### Pricing and availability

- Markets: all. Visibility: public.
- Pricing: free, with no free trial. Paid plans are asked for inside the app and paid outside the Store, which Store
  policy 10.8.1 allows for apps that are not games.
- Publish: "Don't publish this submission until I select Publish now", so the owner chooses the moment on launch day.

### Properties

- Category: Productivity.
- Privacy policy: `https://<domain>/privacy`. Website: `https://<domain>`. Support: `support@<domain>`.
- The product accesses, collects or transmits personal information: yes.
- System requirements: Microphone **Required**.

### Age ratings (IARC questionnaire)

Answer it here rather than reusing the Play rating ID: the Windows app offers paid plans, while the Play build doesn't.
- Category: all other app types (utility, productivity, communication).
- No to violence, fear, sexuality, nudity, bad language, drugs, alcohol, tobacco, crude humour and gambling.
- Users can interact or share content: **yes** (share links, sending a recording to a teammate).
- Shares the user's location with other users: no.
- Digital purchases: **yes** (paid plans).
- AI-generated content, if asked: **yes**, with "Report this answer" on every answer.
- The answers describe what is in the app. EchoLedger is for people of 18 and over by its Terms, and the sign-up asks for
  that tick; the rating that comes out may be lower.

The owner confirms the answers before they are saved.

### Packages

Upload `EchoLedger-x64.msix` from the artifact. Device family: Windows 10/11 Desktop.

### Store listing, English (United States)

The package lists English only, so Partner Center offers only an English listing. An Urdu listing needs Urdu added to
the package's resources first (`desktop/src-tauri/windows/msix/AppxManifest.xml`); that comes after launch.

- **Description, What's new, Short description, Product features and Search terms:** §4.
- **Screenshots and their captions:** the five desktop pictures in [ASSETS.md](ASSETS.md), in that order.
- **Store logos:** the 300 × 300 tile, and the 1,920 × 1,080 hero art from the same table.
- **Copyright:** `© 2026 SkillLeo`.
- **Additional license terms:** `https://<domain>/terms`.
- **Developed by:** SkillLeo.

### Submission options

- **Notes for certification:** the review account's email, its password pasted from the password manager, and the
  text from [review-account.md](review-account.md#microsoft-store-submission-options--notes-for-certification).
- **Restricted capabilities.** `runFullTrust`, explained as:

  ```
  EchoLedger is a classic Windows desktop app, packaged as MSIX with full trust. It records the microphone, and the
  call audio of apps the person chooses, to make transcripts. It needs full trust for what a desktop app does: its
  notification area icon, keyboard shortcuts, starting at login (off until the person turns it on), echoledger://
  links from the browser, and "Transcribe with EchoLedger" on audio files.
  ```

**Owner:** press Submit for certification. Partner Center shows the progress, and the owner presses Publish now on
launch day.

## 4. Listing text

Never in the listing:
- prices;
- "best", "#1", ratings or awards;
- any word that sells hiding or deceiving (the words rule in `tools/repo-policy.test.mjs` checks this page);
- any promise about exams or tests.

Short description (shown first, about 270 characters):

```
Record calls, meetings and voice notes on your computer, and get accurate transcripts in Urdu, English and mixed
speech. One library on your computer, your phone and the web.
```

Description:

```
EchoLedger turns your calls, meetings and voice notes into a written record you can search, share and keep.

Record a meeting with one click, or let EchoLedger record the calls of the apps you choose, such as Teams, Zoom,
Google Meet and WhatsApp. Transcripts work for English, Urdu, Hindi and mixed speech, with readable versions in Roman
Urdu, Urdu and English.

Get ready for important calls with the Call Assistant: tell it about an interview or a client call, practise out
loud, and see short suggestions on a private card while you talk.

Keep a client's or a project's recordings, files and notes together, ask questions about them, and share them with
your team. Export to Word, PDF, text and subtitles.

Private by design: recordings are encrypted on the way to our server and in storage, there are no ads and no
tracking, and you can delete any recording, or your whole account, at any time. Recording laws differ by country:
tell the people you record where the law requires it.

Some features need a paid plan.
```

Product features (one per line in Partner Center):

```
Record calls in the apps you choose, and meetings with one click
Accurate transcripts in English, Urdu, Hindi and mixed speech
Read, search and correct transcripts, and play back from any line
Call Assistant: get ready, practise out loud, and see suggestions during a call
Projects: a client's recordings, files and notes together, shared with your team
Export to Word, PDF, text and subtitles (SRT, VTT)
The same library on your computer, your phone and the web
English and Urdu in the app
```

Search terms (7 at most): `transcription`, `meeting notes`, `voice to text`, `Urdu`, `call recording`,
`interview practice`, `dictation`.

What's new in this version:

```
First release in the Microsoft Store. Record calls and meetings, read accurate transcripts in Urdu, English and mixed
speech, keep a client's recordings together in projects, and get ready for important calls with the Call Assistant.
```
