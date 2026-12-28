# Google Play: submission checklist

Everything Play Console asks for, in the order it asks, with the answer to paste. The rules and their sources are in
[LAUNCH.md §2](../LAUNCH.md#2-google-play-console-organization-us25); this page is what to type. Only the Play build
(`bundlePlayRelease`) goes to Google Play. Its permissions are checked on every test run (`PlayBuildTest`). `<domain>`
is the product's own domain.

Owner steps are marked **Owner**: each takes under 5 minutes. The team does the rest in the owner's browser, in its own
tab.

## 0. What waits on what

1. The D-U-N-S number, then the Play Console account: **Owner** pays US$25, accepts the agreement and passes the
   identity check.
2. The domain, with `support@<domain>` receiving mail.
3. The [review account](review-account.md), with its sample content.
4. The Play bundle on the internal testing track.
   - The two foreground service videos (§3.13) are recorded with that bundle, in a phone slot, with sample content only.

## 1. Create the app

Play Console › Create app. The two declarations on this page are agreements, so this is an **Owner** click.

| Field | Answer |
|---|---|
| App name | `EchoLedger: Transcripts, Notes` (30 of 30 characters) |
| Default language | English (United States), en-US |
| App or game | App |
| Free or paid | Free (paid plans are bought on the website, never in the Play build) |
| Declarations | Developer Program Policies, and US export laws: both ticked |

## 2. Store listing

Grow users › Store presence › Main store listing. For Urdu, use Manage translations › Add your own translations ›
Urdu (ur).

- **Category:** Productivity. **Tags:** Productivity, Business, Tools.
- **Contact:** website `https://<domain>`, email `support@<domain>`, no phone.
- **Graphics:** everything is in [ASSETS.md](ASSETS.md): the icon, the feature graphic and the phone screenshots, made
  and checked by `desktop/scripts/storeKit.mjs`. Run the kit again after any design change, and always just before
  the upload, so the phone shots show today's look.
- **Never in the listing:**
  - call recording or the website build;
  - prices, or "free" in the title;
  - "best", "#1", ratings or awards;
  - any word that sells hiding or deceiving (the words rule in `tools/repo-policy.test.mjs` checks this page);
  - any promise about exams or tests.

### English

Short description (78 of 80):

```
Record meetings and voice notes, get accurate transcripts in Urdu and English.
```

Full description:

```
EchoLedger turns what you record into a written record you can search, share and keep.

Record a meeting or a voice note with one tap, or share voice notes and audio files from other apps to EchoLedger.
Transcripts work for English, Urdu, Hindi and mixed speech, with readable versions in Roman Urdu, Urdu and English.

• One library on your phone, your computer and the web
• Search every word of every transcript
• Speakers, bookmarks and notes
• Export to Word, PDF, text and subtitles (SRT, VTT)
• Share a recording with a link that expires, with an optional password
• Projects: keep a client's recordings and files together, and ask questions about them
• Call Assistant: get ready for an interview or a client call, practise out loud, and see suggestions while you talk
• Voice keyboard: dictate into any app
• Watch and game translate: subtitles for a video or a game's voice chat, using Android's screen-audio capture after
  you agree

Private by design
• Recordings are encrypted on your phone, on the way to our server and in storage
• No ads and no tracking
• Lock the app with your fingerprint or face
• Delete any recording, or your whole account, at any time

A notification is always shown while EchoLedger records. Recording laws differ by country: tell the people you record
where the law requires it.

Some features need a paid plan.
```

### Urdu (اردو)

App name: `EchoLedger: ٹرانسکرپٹ اور نوٹس`

Short description (76 of 80):

```
میٹنگز اور وائس نوٹس ریکارڈ کریں، اردو اور انگریزی میں درست ٹرانسکرپٹ پائیں۔
```

Full description:

```
EchoLedger آپ کی ریکارڈنگ کو ایک تحریری ریکارڈ بنا دیتا ہے جسے آپ تلاش کر سکیں، شیئر کر سکیں اور محفوظ رکھ سکیں۔

ایک ٹیپ سے میٹنگ یا وائس نوٹ ریکارڈ کریں، یا دوسری ایپس سے وائس نوٹس اور آڈیو فائلیں EchoLedger میں شیئر کریں۔
ٹرانسکرپٹ انگریزی، اردو، ہندی اور ملی جلی گفتگو کے لیے کام کرتے ہیں، اور رومن اردو، اردو اور انگریزی میں پڑھنے کے قابل
صورت میں ملتے ہیں۔

• آپ کے فون، کمپیوٹر اور ویب پر ایک ہی لائبریری
• ہر ٹرانسکرپٹ کا ہر لفظ تلاش کریں
• بولنے والے، بُک مارکس اور نوٹس
• Word، PDF، ٹیکسٹ اور سب ٹائٹلز (SRT، VTT) میں ایکسپورٹ
• ریکارڈنگ ایسے لنک سے شیئر کریں جو ختم ہو جاتا ہے، چاہیں تو پاس ورڈ کے ساتھ
• پروجیکٹس: کسی کلائنٹ کی ریکارڈنگز اور فائلیں ایک جگہ رکھیں اور ان کے بارے میں سوال پوچھیں
• کال اسسٹنٹ: انٹرویو یا کلائنٹ کال کی تیاری کریں، بول کر مشق کریں، اور بات کرتے ہوئے مشورے دیکھیں
• وائس کی بورڈ: کسی بھی ایپ میں بول کر لکھیں
• ویڈیو اور گیم ترجمہ: ویڈیو یا گیم کی وائس چیٹ کے سب ٹائٹلز، آپ کی اجازت کے بعد اینڈرائیڈ کی اسکرین آڈیو سے

پرائیویسی کو سامنے رکھ کر بنایا گیا
• ریکارڈنگز آپ کے فون پر، ہمارے سرور تک جاتے ہوئے اور اسٹوریج میں انکرپٹ رہتی ہیں
• نہ اشتہار، نہ ٹریکنگ
• ایپ کو اپنے فنگر پرنٹ یا چہرے سے لاک کریں
• کوئی بھی ریکارڈنگ، یا پورا اکاؤنٹ، جب چاہیں حذف کریں

EchoLedger جب بھی ریکارڈ کرتا ہے، ایک نوٹیفکیشن ہمیشہ دکھائی دیتا ہے۔ ریکارڈنگ کے قانون ہر ملک میں الگ ہیں: جہاں
قانون کہے، جن لوگوں کو آپ ریکارڈ کر رہے ہیں انہیں بتائیں۔

کچھ فیچرز کے لیے پیڈ پلان چاہیے۔
```

## 3. App content

Policy and programs › App content, top to bottom. Each answer is a draft until the owner confirms it.

1. **Privacy policy:** `https://<domain>/privacy`. It is public, not a PDF, and linked inside the app.
2. **App access:** All or some functionality is restricted. Add one entry named `Review account`:
   - username `review@<domain>`;
   - the password, pasted from the password manager;
   - the instructions from [review-account.md](review-account.md#google-play-app-content--app-access--any-other-instructions).
3. **Ads:** No, my app does not contain ads.
4. **Content rating** (IARC questionnaire):
   - Email: `support@<domain>`. Category: All other app types.
   - No to violence, fear, sexuality, nudity, bad language, drugs, alcohol, tobacco, crude humour, gambling and
     simulated gambling.
   - Users can interact or share content: **Yes** (share links, sending a recording to a teammate).
   - Shares the user's current location with other users: No.
   - Purchase of digital goods: No (the Play build has no prices or payments).
   - Web browser or search engine: No.
   - The answers describe what is in the app, not who may use it: the rating that comes out may be lower than 18. The age
     limit is the target audience in 5.
   - AI-generated content, if asked: **Yes**. Summaries and answers are written with AI, and every answer can be
     reported in the app.
5. **Target audience and content:**
   - Target age: tick **18 and over** only, every other age empty. The Terms, the Privacy Policy and the sign-up tick
     say the same.
   - On the same screen, the box that restricts users Google has determined to be minors (Restrict Minor Access):
     **ticked**. Whoever has the app already can go on using it.
   - Could the store listing appeal to children, if asked: **No**.
6. **News app:** No. **COVID-19 contact tracing or status app:** No.
7. **Data safety:** §4 below.
8. **Government app:** No.
9. **Financial features:** My app doesn't provide any financial features.
10. **Health:** My app does not have any health features (required for testing tracks too).
11. **Advertising ID:** No. The Play build has no `AD_ID` permission and no ads or analytics library.
12. **Photo and video permissions:** not asked. Screenshots are added with Android's photo picker, which needs no
    permission.
13. **Foreground service permissions:** two types.

    | Type | Feature | If delayed | If stopped | Use case |
    |---|---|---|---|---|
    | Microphone | Records a voice note, an in-person meeting, or a Call Assistant session that the person starts with the Record button. A notification with Stop shows for the whole recording. | The first words are not recorded. | The rest of the meeting is not recorded. | Audio recording started by the user |
    | Media projection | Two features, each started by a tap and Android's own screen-capture prompt, which asks every time. Watch and game translate shows translated subtitles of another app's sound (a video, a game's voice chat) in a floating window, with a notification with Stop. Look at screen, on the Call Assistant's card during a recording, works once the person has turned on screen help: it takes one picture of the screen, sends it to get an answer about it and stops at once, with a notification while it looks. The app saves the picture only if the person taps Keep. | The first sentences are not translated; the picture shows the screen a moment after the tap. | Subtitles stop mid-video; no picture is taken, and the card says so. | Capturing another app's audio for live subtitles, and one picture of the screen for an answer the user asks for |

    Videos: one per type, from the Play build with sample content, 30 to 60 seconds for each feature, uploaded to
    YouTube as Unlisted. The media projection video shows both of its features, one after the other. The steps are in
    [LAUNCH.md §2.7](../LAUNCH.md#27-foreground-service-declarations-and-demo-videos).

    **Look at screen** is in the form because screen help goes on for everyone at launch, once the new privacy page is
    live ([LAUNCH_DAY.md, step 4](../runbooks/LAUNCH_DAY.md#step-4-the-flags-admin--interface-flags-last)). Before the
    video and before every submission, `ca_card_v2` and `ca_screen_help` must be on for the review account, so that a
    reviewer finds what the form names. If screen help is still off at a submission, take Look at screen out of the row
    and out of the video.

    **Take a screenshot** is not in the form: the recording pill offers it only while both sides of a call are
    recorded, which the Play build never does.

## 4. Data safety

Overview:
- Collects or shares required data types: Yes.
- Encrypted in transit: Yes. HTTPS only; plain HTTP is refused in release builds.
- Account creation: an email with a one-time code, Google sign-in, and a password the person can add later.
- Delete account URL: `https://<domain>/account/delete`.
- Users can delete some data without deleting the account: Yes. Recordings and projects can be deleted on their own,
  and Trash keeps them 7 days.
- Independent security review: leave unticked.

"Shared" is **No** and "Processed ephemerally" is **No** for every row. Google doesn't count data sent to a company
working for us (a service provider), or sharing the person starts, as sharing. The reasons for each row, with the code
behind it, are in [LAUNCH.md §2.9](../LAUNCH.md#data-safety-play-build--draft-hassam-confirms-every-row).

| Data type | Required or optional | Purposes |
|---|---|---|
| Personal info › Name | Required | App functionality, Account management |
| Personal info › Email address | Required | App functionality, Account management |
| Personal info › User IDs | Required | App functionality, Account management |
| Location › Approximate location (the country, from the sign-in address) | Required | Fraud prevention, security, and compliance |
| Messages › Other in-app messages (a note sent with a recording, Contact support, Send feedback) | Optional | App functionality |
| Photos and videos › Photos (profile picture, screenshots added to a recording, Get ready photos, the one picture Look at screen sends) | Optional | App functionality, Account management |
| Audio › Voice or sound recordings | Required | App functionality |
| Audio › Other audio files (shared into the app) | Optional | App functionality |
| Files and docs (project files, Get ready documents) | Optional | App functionality |
| App activity › App interactions | Required | App functionality, Account management |
| App activity › In-app search history | Optional | App functionality |
| App activity › Other user-generated content (transcripts, notes, questions, reports of AI answers) | Required | App functionality |
| App info and performance › Crash logs (Settings › Privacy & data › Send error reports, on by default) | Optional | Analytics |
| App info and performance › Diagnostics (the device check the person sends, error reports) | Optional | App functionality |
| App info and performance › Other app performance data (Call Assistant answer times) | Required | App functionality, Analytics |
| Device or other IDs (a random install id, the device model) | Required | App functionality, Account management, Fraud prevention, security, and compliance |

Leave every other type unticked. If Play Console ever asks for SMS, call log, contacts, all files or the advertising
ID after an upload, the wrong build was uploaded: fix the build, don't fill in the form.

## 5. Permissions the Play build asks for

| Permission | Asked on screen | Why |
|---|---|---|
| Microphone | The first time the person taps Record | Recording voice notes and meetings, the voice keyboard, live captions, the Call Assistant |
| Notifications (Android 13 and later) | Yes | The recording notification with Stop; upload and transcript notices |
| Camera | The first time | Scanning a sign-in QR code; a profile picture; a photo for Get ready, sent only when the person taps Send |
| Display over other apps | The person turns it on in Android settings | The recording pill, the caption bubble, the Call Assistant's card and translate subtitles |
| Foreground service: microphone, media projection | No | §3.13 |
| Detect screen recording (Android 15 and later) | No | Shrinks the app's floating window to a dot while the screen is recorded or shared |
| Start at boot | No | Turns auto-record back on after a restart or an app update |
| Biometrics | No | App lock with fingerprint or face |
| Internet, network state, wake lock | No | Uploading, syncing, background jobs |

## 6. Release

1. **Internal testing** first: an email list "EchoLedger team". Play doesn't fully review it; it proves the Play build
   installs and runs, and the two videos are recorded with it.
2. **Closed testing**, reviewed like a real release. Everything in §3 and §4 must be filled in before it.
3. **Production:** Promote release on the same build, staged at 20%, then 100% after two days with no new crash or
   sign-in problem. **Owner** presses Send for review and, later, Promote.

Each upload: an app bundle from `bundlePlayRelease` with the default server set, signed with the upload key. The
version code is above every build installed anywhere (mobile/RELEASE.md). Testing › Pre-launch report › Settings gets
the same review account, so its test phones get past sign-in.

Release notes for the launch version (500 characters at most each):

```
<en-US>
First release on Google Play. Record meetings and voice notes, and read accurate transcripts in Urdu, English and
mixed speech. Keep a client's recordings and files together in projects, ask questions about them, and get ready for
important calls with the Call Assistant.
</en-US>
<ur>
گوگل پلے پر پہلی ریلیز۔ میٹنگز اور وائس نوٹس ریکارڈ کریں، اور اردو، انگریزی اور ملی جلی گفتگو کے درست ٹرانسکرپٹ پڑھیں۔
کسی کلائنٹ کی ریکارڈنگز اور فائلیں پروجیکٹس میں ایک جگہ رکھیں، ان کے بارے میں سوال پوچھیں، اور کال اسسٹنٹ کے ساتھ اہم
کالز کی تیاری کریں۔
</ur>
```
