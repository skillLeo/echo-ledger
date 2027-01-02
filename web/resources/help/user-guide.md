# EchoLedger user guide

EchoLedger records your calls, meetings and voice notes, shows live captions while you talk, and gives you a
clear written transcript afterwards. Your recordings stay private to you until you share them.

You use it in three places:

- **The Windows or Mac app** on your computer records calls and shows captions.
- **The phone app** on Android records WhatsApp calls and voice notes.
- **The web console** in your browser is where you read, search, share and manage everything.

All three show the same library.

---

## 1. Install the Windows app

1. Download the Windows app from the **Downloads** page on our website and run the installer (it ends in `-setup.exe`).
2. If Windows says **"Windows protected your PC"**, click **More info**, then **Run anyway**. Do this only for the
   file from our Downloads page.
3. EchoLedger starts in the system tray (the small icons next to the clock). Click its icon to open it.
4. The first time, a short setup guide walks you through the microphone, signing in and a 10-second test.

**Updates (computer, since v1.5; checked more often since v1.6).** The app looks for a new version soon after
it starts and every 6 hours, downloads it and checks its signature, then shows **Update ready — Restart**.
**Restart** installs it now; otherwise it installs the next time EchoLedger starts (never during a recording). A computer
that still runs **1.1.0** has no updater: install the new version once by hand from our website's **Downloads** page
(run it over the old one; your settings and sign-in stay). After that it updates itself.

**On a Windows PC with an Arm chip:** close EchoLedger first, then remove or update it. If it says **"Failed to kill
EchoLedger"**, EchoLedger is closed by then: do the same once more. Your recordings stay.

**When EchoLedger needs an update, has news or is in maintenance (computer, since v1.6).** A banner at the top of the
window says so:
- **Please update EchoLedger…** with **Update**: the app looks for the new version itself first (then **Update ready —
  Restart**); if it has none, our Downloads page opens. When this version is no longer accepted, the banner says
  so: your recordings stay on this computer and upload after the update.
- **An announcement** from us: close it with **×** and it stays closed (a new one shows again).
- **Maintenance:** a quiet line, with the time it should end when we know it. Recordings and uploads wait on this
  computer and go by themselves when it is back; nothing is marked as failed.

## 1b. Install the Mac app

The Mac app is built for Apple Silicon Macs (M1 and newer) and Intel Macs, and needs **macOS 14.4 or newer**, which also
records both sides of a call (Apple menu → **About This Mac** shows your version).

1. Open the `.dmg` file and drag **EchoLedger** into **Applications**.
2. The app is not signed by Apple yet, so macOS stops it the first time. Open it once and close the message. Then open
   **System Settings → Privacy & Security**, scroll down to Security and click **Open Anyway** next to EchoLedger, and
   confirm with your password or Touch ID. After that it opens normally. (On macOS 15 and later, right-click → Open no
   longer gets past this message.)
3. EchoLedger is in the Dock and in the menu bar (top right). Click its Dock icon to open its window; click the menu
   bar icon for its menu (**Open EchoLedger** opens the window). ⌘W closes the window and EchoLedger keeps running in
   the Dock and the menu bar; ⌘, opens Settings. To quit, press ⌘Q, choose **Quit EchoLedger** from the menu bar icon,
   or right-click the Dock icon and choose **Quit**; a recording that is running is stopped and kept first. The menu bar
   icon follows light and dark menu bars and shows a red badge while recording (amber while paused). Opening EchoLedger
   again from Applications, Launchpad, Spotlight or the Dock while it runs opens its window.
4. A short setup goes through what macOS must allow, one step each, with a button to the right page of System Settings:
   - **Microphone:** your side of a call, voice notes and dictation.
   - **System audio:** the other side of a call (the sound this Mac plays).
   - **Screen recording:** only for screen moments, what a meeting showed on screen. Recordings work without it. From
     macOS 15, macOS asks again about once a month whether EchoLedger may still see your screen. That is normal: choose
     **Allow**. If you miss it, screen moments pause and the recording goes on.

**If a permission is off,** nothing crashes and nothing records silently: Home, the recording controls and the captions
say what is missing and what the recording holds without it (only your voice, or only the other side). A recording that
would hold nothing does not start and says why, even with the window closed: a shortcut or **Record now** in the menu
bar icon's menu opens the window with the reason, and a meeting that cannot be recorded gets a notification.

**Updates and permissions (since v1.8.1).** From 1.8.1 the Mac app is signed with its own self-signed certificate, the
same one every time. The first self-signed build (the update to 1.8.1, or a new install) asks once for the
**Microphone**, **System audio** and **Screen Recording**, and your saved sign-in may ask once to use the keychain
(choose **Always Allow**). After that they stay allowed across updates: later updates do not ask again. EchoLedger still
looks at them every time it starts; if one that was allowed has gone, it says so once, in one sentence, with the same
steps to set it up again.

**Starting at login** is off until you turn it on in **Account → This computer**.

**The Mac check.** **Account → This computer → Help & diagnostics → Run Mac check** looks at macOS, the permissions, the
microphone, the other side of a call (with one soft tone), your meeting apps, the captions and the recording controls,
and screen moments, one at a time, and says how to fix what it finds. It does not run during a recording. **Copy
report** gives you plain text with no names, and **Send to my admin** sends it to your workspace's admins, only when you
press it.

Later, an Apple Developer ID ($99 a year) removes the **Open Anyway** step when EchoLedger is first installed; the
permissions already stay allowed across updates without it. The workflow that signs and notarizes the app with it
already exists and starts working as soon as the certificate is in place.

## 2. Install the phone app

1. On the phone, open the **Downloads** page on our website and tap **Download** under Android phone. (Or copy the `.apk` file to the phone and open it.)
2. Android asks whether this source may install apps. Allow it once. If Play Protect warns about an unknown
   developer, choose **More details → Install anyway**.
3. Open EchoLedger. A short setup guide asks for the microphone, notifications and signing in.

**Updates (since v1.5).** The app looks for a new version every 12 hours. When there is one, a banner on the Record
tab says so: tap **Update**, allow EchoLedger to install apps the first time Android asks, and confirm Android's
install screen. Your recordings and settings stay. You can also look in **You → General → About → Check for
updates**.

**Google Play version.** EchoLedger may also come from Google Play. That version updates through Play and does not
record calls, because Google Play does not allow the capture helper that hears the other side. To record calls, use
the version from our website's Downloads page.

**WhatsApp calls** need a one-time setup, and Android 14 or newer to hear both sides (see "What works where" below). In **Settings → Devices → This phone**, open the **Setup guide** and follow the steps (Shizuku or a computer with ADB). You do this once. After a phone restart, the guide
shows how to turn it on again.

**Voice notes** need no setup. In WhatsApp, press and hold a voice note, tap **Share**, then choose EchoLedger.

## What works where

| | Voice notes and import | Calls and meetings |
|---|---|---|
| **Mac**, Apple Silicon or Intel, macOS 14.4 or newer (the app does not open on older versions) | Yes | Both sides. |
| **Windows 11** | Yes | Both sides. EchoLedger hears only the call's app. |
| **Windows 10** | Yes | Both sides, but it records all sound playing on the computer, not just the call. |
| **Android 14 or newer**, with the capture helper | Yes | App calls: both sides. SIM calls: where the phone maker allows it. |
| **Android 12 and 13**, with the capture helper | Yes | App calls: **only your voice**. SIM calls: where the phone maker allows it. |
| **Android 12 or newer, no helper** | Yes | Not recorded: during a call Android gives other apps no sound. |
| **Android 10 and 11** | Yes | Not recorded. |
| **Google Play version** | Yes | Not recorded: use the version from our website's Downloads page. |

To see what your phone can do, open **You → General → Help & diagnostics → Device check**. It gives the reason for each
line and a fix where there is one, plus the steps your phone's maker needs so EchoLedger keeps running in the background.

**Tested so far:** Samsung Galaxy S25 Ultra on Android 17. Other phones should work the same way, and this list grows as
they are tested. If something differs, copy the report from Device check and send it to us (**Help → Contact
support** in the console).

## 3. Sign in on your devices

**One way in, everywhere (since v1.6).** Type your email and press **Continue**.

- **New here?** We email you a 6-digit code (it works for 10 minutes). Type it, then your name, accept the Terms and
  the Privacy Policy, tick **I am 18 or older**, and your free account is ready, with its own private workspace. The console then shows **Get
  the apps**: the phone and computer apps, signed in with the same email.
- **You have an account?** Type your password, or press **Email me a code** to sign in without it. When your account
  has two-step sign-in, the code from your authenticator app comes next.
- **Continue with Google** works too. A new code can be asked for after a minute; after 5 wrong tries ask for a new
  one.

**Sign in or make an account (phone, since v1.6).** The first screen, **Sign in or create an account**, asks only for
your email: type it and tap **Continue**. A new email gets the 6-digit code, then your name, the Terms and
**I am 18 or older**, and the account starts on **Free**; an account you have asks for the password (or **Forgot it? Email me a code instead**), then
the authenticator code if two-step sign-in is on. The phone already knows where to sign in: **Advanced → Use a different
server** is only for another EchoLedger server. **Other ways to sign in** holds **Scan QR code**, the **One-time sign-in code** from
the console, and **Sign in in the browser** (Google or a passkey: the browser opens, and the phone is signed in when you
come back). Your account's page on the phone
(**You → Account**) exports your data, signs out every device, or deletes the account (you have 7 days to change your
mind by signing in again).

**Family, friends and teammates (since v1.5).** Everyone has their own account, and nobody sees anyone else's
recordings unless they are shared with them.

- **Family and friends** make their own free account (**Create account** in the apps, or the sign-up page of the
  console). Their account has its own private workspace: they do not see your recordings and
  you do not see theirs.
- **Teammates** are invited: the workspace's owner or an admin invites them by email on the console's **Workspace**
  page (or adds them there). Being in the same workspace still keeps each person's recordings their own.
- **Sharing** is how anyone sees a recording of yours: **Send to a teammate**, or a share link you make and can take
  back.

**Sign in or make an account (computer, since v1.6).** The first screen asks only for your email. Type it and press
**Continue**:

- **A new email:** EchoLedger emails you a 6-digit code (it works for 10 minutes; **Send a new code** is offered after a
  minute). Type it, then your name, tick **I accept the Terms and Privacy** (both open in your browser) and
  **I am 18 or older**, and press **Create account**. Your account starts on the **Free** plan, and the **Record** page opens with the **Ready check**.
- **An account you already have:** type your password, or press **Email me a code instead**. If your account has
  two-step sign-in, the code from your authenticator app is asked for next.
- Under **or**, **Continue with Google** (with Google's own "G") and **Passkey** sit side by side (since v1.6.2). Both
  open your browser, where Google and passkeys work; the app continues by itself.
- **Sign in with QR / code** (the small link) uses a one-time code from the web console, as below.
- The app already knows where to sign in. **Advanced → Use a different server** is only for another EchoLedger server,
  and holds the optional name for this computer. Your sign-in is kept encrypted on this computer.

**Signing in with a code** also works. It signs a device in to your account with a one-time code from the web
console.

1. In the console, open **Account → Devices** and click **Sign in a device**. A code and a QR code appear. The code works for
   10 minutes and only once.
2. **Phone:** tap **Other ways to sign in → Scan QR code** and point the camera at the screen, or type the code under
   **One-time sign-in code**.
3. **Computer:** choose **Sign in with QR / code** under the email and type the code.
4. The library appears. Repeat for each device.

**Your devices (since v1.6).** **Profile → Devices** (and **Devices** in the menu) lists each phone and computer
once, by a name you can read ("Galaxy S25 Ultra", "Windows 11 PC", "MacBook Pro"), with its status: **Active** (and
when it was last seen), **Signed out by you**, **Revoked by admin**, or **Expired** (not used for 90 days). Signing in
again on the same phone or computer uses the same row. **Rename** gives it your own name; **Sign out** stops it at
once (its recordings stay) and keeps it in the list until you **Remove from list**; the **Show** filter shows the
signed-out ones. While the **Sign in a device** code is open, it says **Waiting for the app…**, then "✓ Galaxy S25
Ultra signed in" and closes by itself. Your plan says how many devices can be signed in at once.
**Sign in again** on a device that is signed out, revoked or expired shows a code and a QR code for that device only
(10 minutes, once): scan it in the app on that phone or computer and it comes back on the same row, with its name and
recordings. Where your plan leaves something out (a project's AI notes and Ask, **Ask an AI assistant** under
**Connected apps**), the plan's badge shows with **See plans**.

**Your devices (phone, since v1.6).** **You → Devices** lists the same devices with their readable names. **Rename**
works on any of them, this phone too; **Sign out** signs another one out at once.

**Your devices (computer, since v1.6).** **Account → Devices** lists every phone and computer signed in to
your account, with when each was last active. **Rename** gives any of them a name of your own; **Revoke** signs another
one out. A computer is named like "Windows 11 PC" or "MacBook Pro" when you sign in, and signing in again on the same
computer keeps its one place in the list instead of adding another.

**Changing your email:** on your profile, type the new address. It takes effect when you open the link sent to it, signed
in; the old address is told, and your devices stay signed in. **Forgot password?** on the sign-in page signs your account
out everywhere when you set the new password: every browser, device and connected app. Sign your devices in again.

## 3b. Plans and your own transcription key (since v1.6)

Your plan decides what you can use; locked things show a small badge (**PRO ✦** or **BUSINESS ✦**) with the plan
that has them. **Free** records, organises, searches, shares and exports, and checks your phone or computer is
ready. It has 2 devices, 1 GB and keeps recordings 30 days.

**Transcripts on Free.** Free includes 120 transcription minutes a month, made for you with no key of your own;
**Account → Plan & usage** shows how many are left. When they run out, your own free Groq key takes over if you saved
one. Without a key, new recordings are still kept and uploaded, and **Retry** makes their transcripts once the minutes
reset on the 1st of the month or after an upgrade. **Pro** and **Business** include more minutes.

**Your own Groq key.** On Free it is used once the month's 120 minutes are used up; a plan without included
transcription always uses it. In the web console, add it under **Settings → Transcription key**:

1. Open **console.groq.com** and sign in (with Google is fine).
2. Open **API Keys**, press **Create API Key**, and copy the key.
3. In EchoLedger open **Account → Transcription key**, paste it and press **Save**.

We check the key with Groq once, keep it locked, never show it again (only its last four characters), and use it for
your own recordings only. On a plan without included transcription, a new recording without a key says "Add your free
Groq key in Account → Transcription key".

**Upgrading.** Tap a badge (or **Account → Plan & usage → Compare plans**; on the phone **You → Plan & usage → See
plans**): you see what the feature does and the plans
side by side. **Request upgrade** (a message is optional) shows how to pay; we switch the plan on once the payment is
confirmed, and you get an email and a notification.

**Free Pro trial (since 2.2).** A new account gets Pro free for 7 days, with no payment details: transcription
without a key, Call Assistant and everything else in Pro. **Account → Plan & billing** says how many days are left. When
it ends you are on Free again, with every recording kept; there is nothing to cancel. To stay on Pro, press
**Upgrade to Pro** there. The trial is once per person. It starts when you sign up on the website or with Google; on
some servers an account made in the apps with an email code starts on Free.

**Student price (since 2.2).** Students of 18 and over get 30% off Pro. In **Account → Plan & billing → Student offer** press
**Add**, type your university email (ending in .edu, .edu.pk, .ac.uk and similar) and press **Send link**. Open the
link in that inbox, signed in to the same EchoLedger account (it works for no other), and press **Confirm my
university email**. For the next 12 months every Pro price you see is the
student price (Rs 2,099 instead of Rs 2,999 a month), and **Request Pro** asks for that amount. One university email
works for one account. **Remove** there stops it.

**Promo codes (since v1.6.2).** Got a code? Type it under **Promo code** in the upgrade sheet and press **Apply**: you
see the price after the discount (for example "50 % off: Rs 1,500 a month instead of Rs 2,999 a month"). A code for
another plan chooses that plan for you and says so. A 100 % code switches the plan on as soon as you press **Request
upgrade**, with nothing to pay, for as many months as the code gives. A code works once per person unless it says
otherwise; if your request is declined you can use it again.

**All features (web console, since v1.6.2).** **Account → Plan & usage → All features** (or type "All features" in
**Find a page**) lists every feature with one line about it: **✓ In your plan**, or the badge of the plan that has it
(**Pro**, **Business**). Click a badge to see that feature and the plans side by side; the line at the top says how
many of the 15 your plan has. A feature your plan leaves out is never hidden in the console: its button or tab stays
where it is with the badge, and a click opens the plans instead (on a project: Ask, Screens, the AI notes switch, Make
again and Add; on a recording: Roman Urdu, English and Urdu, and Write notes; in a project's Settings: Keep screen
moments; **Invite** in the search box and on the Workspace page).

### Support access (since v1.6)

EchoLedger's support never sees your recordings. If you want help with one, open **Account → Privacy & data → Support
access → Let support look** and choose for how long (1 hour, 1 day or 7 days). Until then support can open your recordings and their
transcripts, and every look shows in your activity log. **Stop now** ends it at once.

## 3c. Find your way in the computer app (since v1.6)

- **The sidebar** lists **Home** (record, what needs you, your latest recordings), **Library**, **Projects**,
  **Activity**, **Shared** and **Upload**; **Help & shortcuts**, **Account** and **Collapse sidebar** are at the bottom.
  Type in **Find a page** at the top to jump to any page, folder, project or Account tab. The arrows next to Library,
  Projects and Shared show what is inside (the smart folders, your pinned projects, With me · My links · Request links).
  Drag the sidebar's right edge to make it wider or narrower (double-click it for the usual width); press **[** to fold
  it to icons and back. **Account → Preferences → Sidebar style** makes it **Light**, **Dark** or **Soft grey**.
- **The top bar:** your workspace (and the others you belong to); the search box (**Ctrl+K**, **⌘K** on a Mac);
  **Calls: Ready** (or **Not ready — Fix**, or the recording that is running, with its time); **+** to record, upload,
  start a project or make a request link; the bell, whose number counts only what needs you (problems, calls waiting for
  Keep or Discard, an answer to an upgrade request; **9+** above nine); help; and the menu under your initials:
  **Account**, **Plan & usage**, the **Admin panel** (for our staff only, in the browser), the theme and
  **Sign out**.
- **Every command in one menu.** On a Mac it is the menu bar at the top of the screen. On Windows, press **☰** at the
  top left of the window, or press and let go of **Alt** (or press **F10**): **File**, **Edit**, **View**, **Go**,
  **Recording**, **Call**, **Window** and **Help**, with the same commands and their keys. A command you can't use at
  the moment is greyed. **Settings**, **Account & plan** and **Quit** are at the end of **File**; **Check for updates**
  and **About** at the end of **Help**. **Esc** closes it.
- **The Library** has a column on the left when the window is wide enough: **All**, **Waiting**, **Pinned**, **Failed
  uploads**, the smart folders with their counts, then your projects. Drag recordings onto the Inbox or a project to move
  them. Above the list: search, **Filters**, project and label, **View** (Group by, Sort by, Density), **List** or
  **Table** (with **Columns** to choose what the table shows) and **Select**. In the table a recording opens in a panel on
  the right; **Esc** closes it.
- **Keys** (never while you type): **J** and **K** move through the list, **Enter** opens, **X** selects, **Esc**
  closes, **/** searches, **Ctrl+Shift+N** (**⇧⌘N** on a Mac) starts or stops a voice note, **Space** plays or pauses, **←** and **→** jump 5 seconds
  (**Shift** with them 10), **?** lists them all.
- **Shortcuts that work in any app**, such as **Record now** and **Hide EchoLedger windows**, are under **Global
  shortcuts** (in **Keyboard shortcuts**, or **Account → Preferences**); change or clear them there. Two more come
  with the Call Assistant's screen help, which is not on yet (section 6c):
  - **Help me now**: **Ctrl+Alt+H**, or **⌃⌥H** on a Mac. Works during calls only.
  - **Look at screen**: **Ctrl+Alt+Shift+L**, or **⌃⌥⌘L** on a Mac. Works during calls only.
- **Account** has tabs: **Profile**, **Password & sign-in methods**, **Devices**, **Notifications**, **Preferences**
  (theme, sidebar style, density, 12- or 24-hour times, the transcription language, shortcuts), **Plan & usage**,
  **Transcription key** (Free plan), **Privacy & data** (export your data, delete your account), then this computer's:
  **Calls & meetings**, **Voice notes & dictation** and **This computer**. **Saved · just now** at the top right says a
  change was kept.
- **Messages and banners (since v1.6.1).** A message at the bottom of the window ("Moved to Acme", "Link copied") goes
  where it is about when you click it, closes with **×** or a swipe left or right (a finger, the trackpad or a mouse
  drag) and hides after 6 seconds (10 for a problem); the thin bar along its bottom shows the time left and stops while
  you point at it. **Esc** closes it. A banner about something still true (calls not recorded, an update, maintenance,
  a limit, no connection) stays until you close it, and comes back only if it changes or when the app starts again.

**Updates and notices (phone, since v1.6).** When a newer EchoLedger is needed, the phone's Library says so with
**Update**. If your version can no longer send recordings, they wait on the phone and are sent after you update;
nothing is lost (the computer does the same, see "When EchoLedger needs an update" above). During maintenance the Library says so and recordings wait the same way. A notice
from us shows at the top of the Library until you close it.

## 3d. Find your way in the web console (since v1.6)

The console in the browser has the computer app's frame.

- **The sidebar** lists **Home**, **Library** (the arrow shows its smart folders with their counts), **Projects** (your
  pinned ones), **Activity** (its number counts only what needs you), **Shared** and **Upload**; **Help & shortcuts**,
  **Account** and **Collapse sidebar** are at the bottom. **Shared** is one place with two tabs: **With me** (what
  others sent you) and **By me**, with **My links**, **Request links** and **Sent to people** under it. Type in **Find
  a page** to jump to any page, smart folder, project or Account tab. Drag its right edge to make it wider or narrower
  (200 to 320 pixels; double-click it for the usual width), press **[** to fold it to icons and back. **Account →
  Preferences → Sidebar style** makes it **Light**, **Dark** or **Soft grey**. The console remembers all of this for
  you, in every browser you sign in on.
- **The top bar:** your workspace and your role there (the other workspaces you belong to are one click away); the
  search box, "Search recordings, transcripts, pages… or type a command" (**Ctrl+K**, **⌘K** on a Mac): type a word to
  find it in your transcripts, a page's name, or a command: **Record now** (the console does not record calls: it
  opens the apps' page, or on a phone a voice note), **Upload**, **New project**, **Invite**, **New request link**; with
  the new design also **System**, **Light** or **Dark**, **Hide or show the sidebar**, **Keyboard shortcuts**, **Sign
  out**, and **Ask about "…"**, which opens Ask with what you typed as the question (it is asked when you press
  **Ask**); **+**
  for **Upload files**, **New project** and **Request link**; the bell; help; and the menu under your initials:
  **Account**, **Plan & usage**, **Workspace** (owners and admins), the **Admin panel** (staff only), the theme and
  **Sign out**.
- **Shared › By me › Sent to people** lists every recording and project you sent to someone in this workspace, newest
  first: to whom, your note, when, and whether they saved a copy. A title opens the recording or project while it is
  still there and yours to open (not one in **Trash**). **Stop sharing** is in the row's **⋮** menu, in red.
  For members and viewers, **By me** is **Sent to people** alone. In **Shared › With me**, **Save to my library** is on
  the row and **Remove** in its **⋮** menu.
- **Pages** show where they are above the title (for example **Shared › With me**) and one line about what they hold.
  In the Library a recording opens in a panel on the right (**Esc** closes it) with **Open**, **Send to WhatsApp** and
  **Copy text** (the whole transcript, in the view it opens in) and the start of the transcript. A project's tabs show
  how many recordings, files and rules it has.
- **Keys** (never while you type): **J** and **K** move through the Library, **Enter** opens, **X** selects, **Esc**
  closes the panel or clears the selection, **/** searches the list, **[** folds the sidebar, **?** lists them all.
- **Account** has tabs: **Profile**, **Password & sign-in methods** (change or set your password, two-step sign-in,
  Google, passkeys and browsers under Security), **Devices** (with Connected apps), **Notifications**, **Preferences**
  (sidebar style, density, 12- or 24-hour times, List or Table, the language your uploads start in, the keys; each
  choice says **Saved · just now**), **Plan & usage**, **Transcription key** (Free plan) and **Privacy & data**
  (export your data, delete your account, Support access).
- **Settings → Calls & meetings** holds your account's call choices, the same on your computers and the website:
  **After each call** (**Ask me**, **Transcribe every call**, **Save audio only** or **Don't record**), **When to
  ask**, **Don't keep short calls**, and **Call rules** for an app or a contact. A contact's **Don't record** asks
  first: from then on the recording stops and is deleted as soon as that person is known. **Show these offers again**
  brings back every "Always …?" you turned down. Auto-record and each computer's own apps stay in the apps. The phone
  keeps its own **After each call** and short-call settings.
- **Signing in (since v1.6.2):** type your email and press **Continue**, or use **Continue with Google** or
  **Passkey** under "or". A passkey saved in your browser is offered in the email box itself (Safari, Chrome, Edge),
  with no button to press. Creating an account may show Cloudflare's quick check under the
  email.
- **Notices (since v1.6.1)** all behave the same: click one to go where it is about (the recording, the setting, the
  page that fixes it), **×** closes it, and a swipe left or right closes it too (a finger, a trackpad, or a mouse
  drag). A message hides by itself after 6 seconds (an error after 10), with a thin bar showing the time left; it waits
  while the pointer or a finger is on it. **Esc** closes the newest. A line about something still true (failed
  uploads, calls waiting, a used-up plan) has no timer and stays closed until it changes or your next visit. In the
  bell, a click opens a notification and marks it read; **×** or a swipe removes it.
- **Get started** shows above the Library on your first day, as it does in the apps (only for someone with no
  recording and no signed-in device yet). It asks once **What will you use EchoLedger for?**: **Calls**, **Meetings**
  or **Interviews** (or **Not now**). Then it lists the steps: **Practice an interview** (if you chose Interviews; it
  opens **Get the apps**, as practice runs in the computer and phone apps), **Sign in your first device**, **Make a
  test recording** (**Upload** a file) and **Explore a sample recording**, a short made-up call that shows the summary,
  action items and transcript you get after each call (it isn't in your library). Each step ticks itself when it is
  done, and the card goes once every step is. **×** hides it for good.
- **On a phone** the console has five tabs at the bottom: **Home**, **Library**, **Record**, **Activity** and **More**
  (the whole sidebar). **Record → Record a voice note** opens the phone's own recorder; the note is uploaded when you
  stop.

## 4. Record automatically

EchoLedger can start recording when a call starts.

- **Windows:** open **Account → Calls & meetings → Recording**. Turn on **Record calls automatically**. Under **Auto-record
  apps**, switch each app on or off (WhatsApp, WhatsApp Business, WhatsApp Web, Zoom, Microsoft Teams, Google Meet).
- In a browser, only known call sites are recorded. See **Call sites** to add a site or to block one. ChatGPT,
  Claude and Gemini on their own never start a recording.
- **When Claude, ChatGPT or Gemini is open in another window of the same browser, EchoLedger asks before it records.**
  It can't tell which page uses the microphone, so nothing starts by itself there, not even a Google Meet or Zoom call.
  EchoLedger looks at the page in front of each window. Once it has seen one of these three there, this holds until the
  browser stops using the microphone, even with another tab in front. The same goes for a site you never record. A call
  app you switched off is left alone. A recording that already runs goes on. Calls in another browser, or in an app on
  your computer, start as always.
- **Ask me when an unknown app uses the microphone** shows a small question instead of recording. It closes
  after 8 seconds.
- A page in your browser that EchoLedger doesn't know, with the microphone and sound both on, is asked about also with
  that switch off. Not when **Don't record calls** is chosen, for viewers, or for a site you never record on its own.
  On a Mac, EchoLedger knows the site only once you let it read the address of the tab. Until then it may ask about
  ChatGPT, Claude or Gemini too, and it records nothing unless you say so.
- Missed the question? While the call goes on, choose **Record this call?** in the EchoLedger icon's menu or in the
  window. It records both sides from then on.
- **Phone:** open the **Record** tab and turn on **Auto-record WhatsApp calls**.
- **On Android 16 and 17** (for example a Galaxy S25 with the latest update), the phone records **only the other
  person** in WhatsApp calls. During a call, these Android versions give the microphone only to the calling app and
  to the phone's own system apps. EchoLedger never takes it away from WhatsApp, so the other person always hears
  you. To record both sides of a WhatsApp call, take the call on the computer: the Windows app records both sides.
- **Phone calls (SIM):** open **Settings → Auto-record apps → Record phone calls** and choose **Off** (the default),
  **Ask each time** (a notification asks "Record this phone call?" when a call starts; tap **Record**) or **Always**.
  It works while auto-record is on and the call capture helper is running. Allow **Call log** and **Contacts** so each
  recording gets the number and the contact's name ("Call with Omar Khan"), and is filed under that client.
  **Tell the other person before you record a phone call. In many places the law needs their consent.** Some phones
  give both voices on one track; the transcript then cannot tell who spoke.

  **SIM calls through the Phone app's own recordings.** Some phone makers (Samsung among them) keep the phone line for
  their own Phone app, so EchoLedger can't hear it. Let the Phone app record every call, and EchoLedger brings each
  recording in right after the call:
  - On a Galaxy: **Phone app → ⋮ → Settings → Record calls → Auto record calls → All calls**. On Xiaomi, Redmi and
    POCO: **Phone app → Settings → Call recording → Record calls automatically → All numbers**.
    **Settings → Auto-record apps** has **Open the Phone app's settings**, and on a Galaxy says whether Auto record
    calls is on.
  - Allow **Music and audio** and **Call log** when asked, and leave **Import the Phone app's recordings** on.
  - The recording comes in as the call's, named after the contact or the number ("Call with Omar Khan"), with the
    after-call card, and is kept and transcribed like any other recording. A call that ended a while ago, or one that
    comes in while you are on another call, comes in without the card: one notification says how many came in.
  - Only calls you asked EchoLedger to record come in (**Record phone calls** on **Always**, or **Record** chosen when
    asked), and only files the phone's own Phone app made during the call. When EchoLedger heard both sides itself,
    its own recording is kept and the Phone app's copy stays where it is.
  - When the phone doesn't say which app made a file, the call waits for you in **Settings → Auto-record apps**:
    **Import this recording** shows the file's name and length, with **Play**, before anything is brought in;
    **Not this call** leaves it.
  - Nothing in the Phone app's folder is deleted or moved unless you turn on
    **Delete the Phone app's copy after import** (Android 11 and later). Then, once the recording is safely in
    EchoLedger, Android asks you before each delete. If you delete the recording before it reached EchoLedger, the
    Phone app's copy is kept.
  - After a call EchoLedger couldn't hear, it says so once, quietly, with what to do. While the Phone app's recording
    is on its way, it says nothing.
  - On phones whose Phone app keeps its recordings to itself (a Pixel with Google's Phone app), SIM calls cannot be
    recorded; Settings says so in one line.

The **Record** screen always explains the last decision, for example "Ignored: dictation".

**Ready to record calls (computer, since v1.5).** The **Ready check** at the top of the **Record** page says whether the
next call will be recorded, both sides, by itself: signed in, a microphone connected, the microphone allowed, the other
side's sound allowed (on a Mac: macOS 14.2 or later and Screen & System Audio Recording), and meeting detection running
with **Record calls automatically** on. It ends in **✓ Ready to record calls**, or lists each problem with a button that
fixes it (**Turn on**, **Open System Settings**, **Open sound settings**…). It runs by itself when the app starts, every few
seconds and after every change in Settings; **Check again** runs it at once (on the computer it is on **Home**). The top
bar and the tray menu say it in two
words: **Calls: Ready** or **Not ready — Fix** (click it to open the check). The moment it breaks by itself (a permission
taken away, the microphone unplugged, detection stopped), a notification says so, even in quiet hours.

**Record now.** One button records the right thing: a meeting or call on screen is recorded with both sides; with none
on, the computer records everyone in the room with its microphone (it shows under **Recordings** in the Library, not as
a voice note; **New voice note** is still there for one). It is **REC** on Home, **Record now** in the tray menu, and
**Ctrl+Alt+R** on Windows or **⌘⌥R** on a Mac; press it again to stop. On a Mac, Safari uses the same keys to reload a
page from the server, so while EchoLedger runs they record instead; change or clear the shortcut in **Account →
Preferences → Global shortcuts**. **Ctrl+Alt+Shift+R** (start or stop a call recording) stays as before. On the phone,
tap **REC**, or use **Record now** from the notification, the **Record** Quick Settings tile, the app icon's long-press
menu (**Record**, **Voice note**, **Assist**, **Search**), or the home-screen widget. During a call it records both
sides (with the capture helper set up), otherwise a voice note.

**The phone's widget (since v1.6).** Add **EchoLedger** from the home screen's widget list. A dot next to the name says
whether calls are recorded: green is ready, red is **Not ready: tap to fix** (a tap opens the Ready check), grey is off.
Make it as small as 2 x 1 for the Record button alone, 4 x 2 for your last two recordings with their progress, or 4 x 4
for the last six; tap one to open it. It follows the phone's light or dark look and, when the app uses them, the
wallpaper's colours. **Settings → App lock → Hide recording titles on the widget** names recordings by their app only
("WhatsApp call"); with App lock on the widget shows no recordings at all.

**Backup start.** If a meeting is on and its recording has not started 5 seconds later, EchoLedger starts it and says
**Recording started (backup)**. A recording you stopped yourself is never started again.

**Only your voice was recorded.** After each call EchoLedger checks that both sides were heard. If the other side was
silent the whole call, it says **Only your voice was recorded**, why (for example the call played through a device that is
not the default output, or the permission for this computer's sound is off) and how to fix it.

## 5. Live captions

Captions show what you and the other person say, while you talk.

- **Windows:** press **Ctrl+Shift+Space** to show or hide them. They never take the keyboard focus, and clicks
  go through them.
- **Phone:** captions appear in a small floating window.
- On the computer, **Account → Calls & meetings → Captions** changes the size, the number of lines, the position, the colours and how fast they
  fade.
- Captions follow the same screen-share setting as the rest of EchoLedger (see **Private notes** below).
- Press **Ctrl+Alt+Shift+C** to copy the last 2 minutes of captions.

### Private notes (since v1.8.1)

**Private in calls (coming soon; not on yet).** Once it reaches your account: during a call, a recording or Call
Assistant, EchoLedger's windows are private: the Call Assistant card, the captions, the recording controls and the main window are left out of screen
shares, screenshots and recordings. You still see them as usual.

- Each of those windows has its own **Private** switch: in the card's and the captions' header, a small lock on the
  recording controls, and at the top right of the main window, next to your picture. Turn it off to show that window
  (it says **Visible**); turn it on again to make it private. Settings › Screen-share privacy has the same switches.
- A private window has the line "Private · only you can see this" at its foot; on the computer its border is dashed,
  and on the phone it keeps its usual thin border. A visible one says "Visible · others can see this in screen shares
  and recordings", with a solid border on the computer and a border in the warning colour on the phone. On Android 15
  and later the phone's line says **Private · Change**; Change opens Privacy & data.
- Your choice lasts until that window closes; a window you made **Visible** is private again when the call ends. Outside calls the
  main window is visible, as any other app.
- The after-call card and the dictation box always show.
- On a Mac, if the Share Check has not run yet the line says "Not checked on this Mac" with **Run Share Check**; if it
  saw EchoLedger in a capture, the line says "Whole-screen shares may show this · share one window or a tab". When you
  share your whole screen in a meeting app EchoLedger hasn't confirmed, the private windows step off your screen until
  the share ends, and EchoLedger's notifications wait until it is over; the Call Assistant card says so when it comes back.
  During a call that includes the main window: to keep it on your screen while you share your whole screen, make it
  **Visible** first (or share one window or a tab).
- On Windows 10 before version 2004 the line says "Others see a black box here".

EchoLedger hides its windows from screen sharing and checks on this computer whether it works. It tells you what the
last check saw.

- **Settings → Screen-share privacy → Hide from screen sharing:** *All EchoLedger windows* (the default), *Only floating
  windows* (captions, the recording controls, dictation, the after-call card, Live Translate; the main window shows), or
  *Off*. If you had turned on *Show during screen share* before, EchoLedger keeps showing in screen share until you
  change it.
- **Check screen-share privacy** (also from the small badge on every floating window): EchoLedger opens a test window and
  a green square for a moment, captures your screen the way meeting apps do, and shows *What you see* next to *What others
  see* with one plain line. The picture stays on that page and is gone when you close it. The check runs again by itself
  after an app or system update and once a week.
- The badge says **Private**, **Not checked** or **Visible in screen share** (amber), from the last real check.
- When the last check says **Private**, people see what is behind EchoLedger on Windows 10 version 2004 and later and
  Windows 11; on older Windows they see a black box where it is. Choose *Show normally* if you prefer, or update Windows.
  In Remote Desktop, EchoLedger is visible to the remote side.
- **Mac:** each meeting app captures the screen its own way, so test each one once with your phone (*Test with your
  phone*: join the meeting on the phone, share your whole screen, say whether you see the test card). In **Zoom**, open
  Settings › Share Screen › Advanced and set *Screen capture mode* to *Advanced capture with window filtering*. In Meet,
  share a tab. When you share your whole screen in an app that is not confirmed, EchoLedger's windows step off the screen
  until the screen share ends; turn on *I share one window or a tab* if you always share less.
- **Show in screen share for 10 minutes** (the tray or menu bar, or Settings) is for demos; it goes back by itself.
- **Hide EchoLedger windows:** Ctrl+Alt+Shift+P on Windows, ⌘⌥⇧P on a Mac (change it in Keyboard shortcuts).
- **Send diagnostics** (off by default) sends each check's system, app version, method and result, never a picture or a
  window title.
- Share one window or a tab for the strongest privacy. EchoLedger is **not** hidden from cameras, projectors, Remote
  Desktop, or monitoring software on your computer, and it never tries to be: it hides its windows from screen sharing
  only.

## 5b. Screen-share privacy on the phone

During a call, EchoLedger's floating windows on the phone are private: people watching your screen share or a screen
recording don't see the recording pill, the captions, the Call Assistant card or Live Translate. You still see them as
usual. Find it in **Settings → Privacy & data → Screen shares and recordings** (**Learn more** there opens this page).

- **Keep EchoLedger private in screen shares during calls** (on by default) is set for your account, so each of your
  devices follows it; a change applies from your next call. Under it, the Call Assistant card, the captions and the
  recording pill each have a row that says **Private**, **Visible** or **Not open**.
- **Each window has its own switch** while it is open: in the header of the card and of the captions, and on the
  recording pill. Turn it off to show that window (it says **Visible**); a window you made Visible is private again when
  the call ends.
- A private window says "Private · only you can see this" at its foot. A visible one says "Visible · others can see this
  in screen shares and recordings", and its border turns the warning colour.
- **Android 15 and later:** the phone leaves a private window out only while the screen is shared or recorded, so your
  own screenshots keep working. Until EchoLedger has confirmed this on your phone, the line says **Private · Change**;
  Change opens Privacy & data.
- **Android 14 and older:** the phone can't tell when you share your screen, so screenshots are blocked while a private
  window is open.
- The after-call card and the start banner always show.
- **Block screenshots of EchoLedger** (off by default) keeps EchoLedger's own screens out of screenshots and Recents.
  Screens that show keys or recovery codes are always protected.
- EchoLedger hides its windows from screen sharing only. People in the room, a camera, or another app on your phone can
  still see your screen.

To take the floating windows off your own screen too, tap **Hide EchoLedger windows**: it's a button on the open
recording controls and a Quick Settings tile. They shrink to a grey dot; tap the dot, or the tile again, to show them
(**Show EchoLedger windows**). They stay hidden until you show them again or EchoLedger restarts.

## 6. After a call

Since v1.5 EchoLedger records a call from the moment it is **answered**, not while it rings, and it does not interrupt
you afterwards. Choose how in **Settings → Calls & meetings → After a call** (phone and computer):

- **Keep automatically** (the default): the call is kept and a small **"Saved · Call with Omar · 4:12 · Undo"**
  shows for 6 seconds. **Undo** deletes it; nothing has been uploaded yet.
- **Ask me**: a small after-call card with the title, **✓** (keep) and **Discard** (a bin on the computer, **✕** on
  the phone). Tap the title to rename it or pick a client. On the computer, **Discard** can be undone for a few
  seconds: **"Discarded · Call with Omar · 4:12 · Undo"** shows, and nothing is deleted until it goes. On the computer,
  if you do nothing, the card waits 12 seconds and then saves the audio without transcribing it (**Save audio**; the
  card says **"Saved as audio"**). The call then waits in the Library's **Audio only**, where **Transcribe**
  starts its transcript.

Calls are **skipped** quietly, with no question: a call that was never answered (on the phone), a call shorter than
**Skip calls shorter than** (10 seconds by default), and a call where nobody spoke. Activity shows one line,
**"Skipped 3 short calls"**; **Show** lists them and **Restore** keeps one. Skipped calls are deleted after 24 hours.

Calls left waiting from before v1.5, or "Ask me" calls not decided yet, show as one slim line, **"4 calls waiting ·
Review"**, in the Library, in **Calls & meetings** and in Activity. **Review** opens the list: each call has **Keep**,
**Discard**, a name (the pencil), a client and a language, and **Keep all** / **Discard all** act on every call at once.
**Undecided calls** are kept automatically after **24 hours** (the default), after **3 days**, or **never**.

**Missed recording** (since v1.8): when your phone or computer saw a call but did not record it, Activity lists it
under **Needs action** and the bell counts it until you open it, with the call's app, its length and why, for example
**"WhatsApp call · 5:12 · The helper was not connected"**. Open EchoLedger on that phone or computer: it shows how to
fix it. Only the app, the time, the length and the reason are sent, never names, numbers or audio, and we delete
them, with their Activity item, 90 days after the call.

The recording controls (the small bar at the top of the screen) and the notification on the phone have **Pause** and
**Stop** buttons. Paused time is not recorded. While an outgoing call rings, the recording controls say **Waiting for an
answer**.

A Bluetooth headset's microphone gives lower accuracy; EchoLedger says **"Accuracy is lower with Bluetooth mics"** when
one is in use. Use the phone's or the laptop's own microphone for important calls.

## 6b. Call Assistant: get ready on the web, and leave with a follow-up

The web console can prepare a call too, under **Call Assistant → Preps** (Live Assist until the new name reaches your
account). It is the same prep the computer and phone apps use.

- **New prep**: pick the kind of call, give it a title, and save. The page that opens has two boxes:
  - a job interview: **The job (optional)** and **About you**;
  - a client or boss call: **What did they ask for?** and **What have you done, and what's left?**

  Type or paste into a box and press **Add**, or press **Attach** (or drop a file on the box): PDF, Word, text, Markdown
  or a photo. Any language is fine. Each item shows as a message; the pencil edits a typed one, the bin deletes it.
  A saved CV shows as **Use my saved CV** under About you. With no CV saved yet, the first CV you attach there asks
  **Save this CV for next time?**: **Save** keeps it for your next preps (it is not read again), **Not now** leaves it
  in this prep only. The microphone adds a voice note, in any language: your browser asks once to let the page use
  it, **Stop** sends the note (it stops by itself at the plan's longest) and **Cancel** drops it. The server turns it
  into words; the audio isn't kept. Each prep and each month take a number of voice notes (the page says how many).
- Your plan sets how many files a prep takes; the page shows **2 of 10 files**, and says so when the limit is reached.
- Check **Your name** (how you introduce yourself) and, on a plan with a choice, pick the **Quality**: **Light**
  (fastest, good for most calls), **Standard** (smarter on "why" and "how" questions) or **Best** (strongest for hard
  technical rounds). Then press **Get ready**. It takes about 20 seconds; you can leave the page.
- **Here's what I understood** shows the summary, up to three quick questions (type or speak an answer, read it, then
  press **Get ready again**), and for an interview your 60-second intro, the likely questions with what you can say,
  what the job asks that you haven't shown yet, your stories and questions to ask them. A client or boss call gets
  **Your opening** (shown on the card when the call starts), what is done and not done, the likely questions and what
  to ask. **Edit** puts an answer in your own words (marked **Your words**, kept when you get ready again).
  **Something wrong? Tell me** fixes the preparation, five times per Get ready; the opening's **Edit** and **Shorter**
  each use one of those five too.
- Start the call from the computer or phone app; the assistant uses this preparation.

The report is made from the whole call. Of a very long one, or when little of your month's allowance is left, the middle
can be left out: then the report says which minutes were not read.

**After the call**, the report (Call Assistant → Sessions, then the call) adds:

- a client or boss call: a short **Follow-up message** written from what was said in the call (what you showed, what
  you agreed, the next date and what you need from them), with **Copy**, **Open WhatsApp** and **Open email**. Read it
  before you send it; a line with a number, an amount, a name or a date that was not said in the call is left out;
- an interview or Practice: **Practice the 3 hardest questions again** (the ones you missed first, then the weak ones);
- both: **From your prep: 6 of 10 questions came up**, and **Use again for the next round**, which copies the prep's
  words into a new prep for the next interview or call.

When the AI's part of a report is missing (the summary, the better answers, the email), the report says why. While another
call is running, or while the AI is paused, it comes later by itself. Otherwise, when it can still be written, the report
has **Try again**.

## 6c. Call Assistant on the computer: check your setup, and help during the call

This is in the Mac and Windows apps.

**Check my setup.** Before a call, check that EchoLedger hears you and the other side. On the Call Assistant page,
press **Check** next to **Check my setup** (under **Your setup**), or **Check my setup** on the page's first card. It
takes about 20 seconds. Nothing is recorded and no minutes are used.

- **You** is your microphone. Say a few words and it moves.
- **Them** is the other side: the sound your computer plays. The check says **Play any video to test the other side**:
  play any video with sound while it runs, and the meter moves.
- The check ends by itself once both sides are heard. **Stop** ends it sooner, **Check again** starts it again and
  **Done** closes it.
- It ends with **You're ready. You and the other side are heard.** or **Something needs a fix before your call.**,
  then one line per side, with the fix next to it:
  - **You: not heard**: no sound comes from your microphone. Press **Open microphone settings**, allow EchoLedger,
    then press **Check again**.
  - **You: too quiet**: speak close to the microphone, or choose another one in **Settings › Microphone & audio**.
  - **The other side: not heard**: play a video with sound while the check runs. If you did, on a Mac press **Open
    System Audio Recording** and turn on EchoLedger there; on Windows press **Open sound output** and choose the
    speakers or headphones you use for calls.
  - **Tip: wear headphones**: your microphone hears your speakers, so the other person may hear themselves.
- The check needs the microphone and the computer's sound to itself. While a call, a recording, a dictation or a voice
  note is on, it asks you to finish that first.

**During the call**, the Call Assistant card can show these lines (never in Practice):

- **I can't hear the other person yet.** The call has run 10 seconds and nothing has come from the other side. The
  line goes away once the other person is heard, and doesn't show while the card is paused.
  - On a Mac, **Fix it** opens **System Audio Recording**. Turn on EchoLedger there, then press **Try again** on the
    card. If that doesn't help, quit and reopen EchoLedger.
  - On Windows, the line says to choose the speakers or headset the call plays through, and **Fix it** opens the sound
    output, where you choose them. There is no **Try again** on Windows.
- **Reconnecting. Your notes work offline.** The connection has been gone for 5 seconds. Press **Your notes** to see
  your opening (or your introduction), your stories and your questions to ask, from your prep. They are kept on this
  computer, so they work without the internet. **Hide your notes** closes them; **Connected again.** says the
  connection is back. With no prep, the line says only **Reconnecting…**
- **Your microphone hears the other person through your speakers. Headphones stop that.** This shows once on this
  computer; **OK** closes it.

**Shortcuts during a call (coming soon, with screen help).** Screen help is not on yet. Once it reaches your account,
two keys work from any app while the Call Assistant helps on a call:

- **Help me now**: **Ctrl+Alt+H** on Windows, **⌃⌥H** (Control-Option-H) on a Mac. It does what the card's **Help me
  now** button does.
- **Look at screen**: **Ctrl+Alt+Shift+L** on Windows, **⌃⌥⌘L** (Control-Option-Command-L) on a Mac. It sends the
  window you chose for screen help, like the card's **Look at screen** button.

Outside calls these keys stay free for your other apps. Change or clear them under **Global shortcuts** (in **Keyboard
shortcuts**, or **Account → Preferences**), where they say **Works during calls only**. When another app or another
EchoLedger shortcut already uses Help me now's keys, the card says **Help me now keys are taken. Pick others in
Settings.** For example, while a JetBrains editor such as IntelliJ IDEA or Android Studio is open, Ctrl+Alt+H (⌃⌥H on a
Mac) is left to it.

**Look at screen on the phone (coming soon, with screen help).** Once it reaches your account: Android asks you each
time, then EchoLedger takes one picture of your whole screen. It goes through our server to the company that writes the
answer, which deletes it within 30 days, or within 2 years if its safety system finds a break of its rules. The app
forgets it after 5 minutes. It is saved on your phone, in Screenshots, only if you press **Keep**. The phone can't check
the picture for passwords, keys or test pages, so it asks before it sends the first one of each call, and again when
your OK is more than 10 minutes old.

## 7. Bookmarks

A bookmark marks an important moment so you can find it later.

- **Windows:** press **Ctrl+Shift+B** or click **Mark** on the recording controls.
- **Phone:** tap **Mark** in the notification or on the Record screen.
- Pick a tag such as **Requirement**, **Budget**, **Deadline**, **Decision** or **Follow-up**. You can undo a
  bookmark for a few seconds.
- In a recording, tap a bookmark to jump to that moment. You can also filter the library by tag.

## 8. Dictation

Dictation types what you say into any app. It is never saved as a recording.

- **Windows:** put the cursor where the text should go and press **Ctrl+Shift+D**. Speak. Press it again to
  insert the text. In **Account → Voice notes & dictation** you can choose **Hold to talk** instead.
- **Phone:** in **Settings → Dictation**, tap **Turn on the voice keyboard**. In any app, switch to the
  EchoLedger keyboard and tap the microphone.
- Say "new line" or "new paragraph" to start a new line.
- In **Account → Voice notes & dictation** you can add **replacements** (fix how a name is spelled) and **voice snippets**
  (say "insert signature" to add a saved text).

## 9. Search

- **Windows and phone:** type in the search box of the **Library**. Two letters are enough. Results show the
  matching line. Tap one to play the recording from that moment.
- **Web console:** open **Search**. You can filter by client, app, device, date, tag, bookmarks and status.
- Press **Ctrl+K** (**Cmd+K** on a Mac) in the console or the computer app to jump to a page, a recording or a
  command. On the computer it also makes things (**Record now**, **Upload files**, **New project**, **Request link**,
  **Invite people**) and opens any page by name (**Devices**, **Plan & usage**, a project). Press **/** to search the
  Library's list.

**Group by and Sort by (computer, since v1.5).** Above the Library's list, **View** (since v1.6, the same menu as the
phone's View sheet) holds **Group by**, **Sort by** and **Density**. **Group by** puts recordings under headers by
**Date** (the default), **App / Type**, **Project**, **Language**, **Status**, **Device** or **None**, and **Sort by**
orders them **Newest**, **Oldest**, **Longest**, **Shortest**, **Name A–Z** or **Recently opened** (on this computer).
Each view remembers its own choice (the whole Library, the Inbox and every smart folder). A header shows the group's name
and how many recordings it holds, stays at the top while you scroll through it, and folds away with a click. Its box
selects the whole group for **Move**, **Label**, **Export** or **Delete**; it shows a dash when only some are selected.

**On the phone (since v1.6)** the same choices are in the Library's **View** sheet (the sort button next to search):
**Group by**, **Sort by** and **Density** (**Compact** fits more recordings on the screen). Each smart view remembers its
own choice on this phone. Tap a header's name or arrow to fold it; while selecting, its box selects the whole group, and a
long press on a header starts selecting with that group.

**In the web console (since v1.6)** the Library has a column on the left on a wide screen: **All**, **Waiting**,
**Pinned**, **Failed uploads** (and **Today**, **This week** and **Bookmarked** while they hold something), the smart
folders with their counts (Inbox, WhatsApp, WhatsApp Business, Meet, Zoom, Teams, SIM, Voice notes, Imported, Shared
with me), then your projects with **+ New project**. On a narrower screen the toolbar's **All recordings** and **All
folders** menus do the same. The toolbar under the search box has **Group by** and **Sort by** with the same choices as
the phone and the computer, and **List** or **Table** (the table's **Columns** chooses what it shows). A header's box only
selects its group (a dash when only some are selected); its name and arrow fold it. Select recordings and one bar shows
what you can do with them: **8 selected · Move · Label · Export · Delete · More · Clear** (**More** pins, unpins, keeps
forever or stops keeping). An empty view says why it is empty and offers **Show all recordings**.

**Failed uploads (console, since v1.6).** While something did not upload or could not be transcribed, a line above the
Library says **Failed uploads (2) · See why**, in amber beside any calls waiting for you. In that view each recording
says what went wrong and what happens next, in plain words: an upload from a phone or computer is sent again by that
device the next time EchoLedger is open there and online; **Retry** carries on an upload from this browser (choose the same file again) or transcribes a recording again
(after a busy engine, the monthly limit, or adding your own Groq key); **Delete** puts it in **Trash**, where it waits 7 days before it is erased.

**Recordings made before you signed in (computer).** Recordings made on a computer while it was not yet signed in to
an account wait there. The Library's **Needs you** shows one row for them, such as "3 recordings made on this computer
before you signed in", with their dates. **Add to** your email adds them to the account signed in now: they upload, and
their minutes count for that account. **Keep waiting** hides the row until you next sign in. **Delete** asks first, then
deletes them from this computer; this cannot be undone.

## 10. Import, rename, export and share

### Import files

Bring in recordings you already have: WhatsApp voice notes (.opus, .ogg), MP3, M4A, AAC, WAV, and the sound of MP4 or
WebM videos.

- **Phone:** **New → Voice notes & files → Import files**. Pick one file or many, choose a client and a language for
  all of them if you like, then **Import all**. Sharing to EchoLedger from WhatsApp still works too.
- Each file becomes its own recording, named after the file. A file that is already in your Library is skipped and
  marked **Already in your Library**.
- Imports show under **Uploading** at the top of the Library until they are uploaded. Hold one that has not started
  to cancel it; tap a failed one to try again.
- **Computer:** imported files stand under **Importing** at the top of the Library until you can read them. A thin ring
  around a file's sign shows how far it is. On the right stands when you can read it, for example **Ready in about 6
  min**: that is all that is left, the upload, the transcription and the improving. It comes once the app knows how fast
  the file goes up, how long its sound is, and how long your last recordings took. Point at a file and **Cancel** comes
  there. More than three files fold into one line; **Show all** opens it. When a file is ready it goes to its day. If it
  has a title of its own by then, its old file name stands under it until you open it.
- **Computer:** without internet, or when the server doesn't answer, a file waits and goes on by itself. If an upload
  stops, its line is red: **Upload interrupted. Your file is safe on this computer.** Every line that failed has **Try
  again** at its end, also a recording that could not be transcribed.
- **Website:** press **Upload**, or drop files on the Library. Choose a project and a language for them, then **Upload
  files**. Each file stands under **Importing** at the top of the Library until you can read it. A thin ring around its
  sign shows how far it is. On the right stands when you can read it, for example **Ready in about 6 min**, once the page
  knows how fast the file goes up, how long its sound is, and how long your last recordings took. Point at a file and
  **Cancel** comes there; on a phone it is always there. More than three files fold into one line; **Show all** opens it.
  When a file is ready it goes to its day, and its old file name stands under a new title until you open it.
- **Website, keep the tab open:** a browser can only upload while its tab is open. The Library says so while files go up,
  and tells you when you can close the tab: the transcript is made without it. Without internet a file waits and goes on
  by itself. If you close the tab too early, what is uploaded stays for at least 7 days: the file's line says how far it
  came, it counts under **Needs you**, and **Choose file** asks for the same file. With the same project and language
  chosen it goes on from there by itself; with another choice, or another file, it waits for **Upload file**. If the
  server doesn't answer, the upload stops and **Try again** goes on where it stopped.

**Where a recording is (computer, since v1.5).** Each recording goes through three steps: **Upload** (the percent sent),
**Transcribing** (which part, for example "Transcribing… part 2 of 3") and **Improving** (the Roman Urdu and other
views). The Library row and the recording page also say when you can read it, for example **Ready in about 6 min**, or
**Taking longer than usual** when it takes much longer than your recordings do. **Activity → In progress** lists it too,
and the line at the bottom of the side panel says what goes up or is transcribed. The transcript shows as soon as it is
ready, with a thin ring and **Converting to Roman Urdu… 60%**
(about a minute); the view swaps in where you are reading when it is made (unless you chose Original). If it could not
be made you see **Couldn't convert to Roman Urdu · Try again**, on the recording and on its Library row. **Notify me when ready** on the recording page
sends a notification when the transcript is ready, even if Transcription notifications are off.

**On the website** the Library row and the recording page say it with the same words: **Uploading… 40%**,
**Transcribing… part 2 of 3**, **Converting to Roman Urdu… 60%**, and when you can read it, or **Taking longer than usual**
when it takes much longer than your recordings do. The recording page shows the three steps in one line (**Upload ·
Transcribe · Improve**) and updates by itself. **Notify me when ready** sends you one email for that recording when its
transcript is ready (or if it could not be made), even if transcript emails are off in your profile; the bell shows it as
always. A recording that could not be transcribed says **Transcription failed**, with **Try again** at the end of its line
where that can help.

### Rename

Give any recording a clear name: select it in the Library and choose **⋮ → Rename**, or tap its title on the
recording page. The new name shows on all your devices. A call waiting for Keep or Discard can be named in the
**Waiting for you** list (the pencil).

**Automatic titles (since v1.5).** A recording nobody named gets a short title from what was said, for example
"Laptop — 16 vs 32 GB"; on the computer it is marked **Automatic title**. Type your own and it is never replaced. Empty
the title field to have the automatic one again. Since v1.6 a title nobody chose counts as none: "Voice note",
"WhatsApp call" or a shared voice note's file name such as "PTT-20261108-WA0012" is replaced by an automatic title too,
and older recordings got theirs from the first words of their transcript. The player always shows the recording's real length, in every view
(Original, Roman Urdu, English and Urdu), also for a voice note whose length is not known yet.

### Who said it

When **Record now** records everyone in the room, EchoLedger tells the voices apart and calls them Speaker 1, Speaker 2. Where
all voices are on one track and were not told apart, as in most imported files, every line says **Speaker**; **⋮ → Re-transcribe…**
can tell them apart when you choose there how many speak. In a call your own side is **Me**, and the other side has the
caller's name when the call says who it is, else **Client**.

Choose **Speakers** at the transcript (on the website **Rename speakers**) and type who they are. The names stand in the
transcript, and in what you copy, send or export.

For a recording in a project you can choose **Remember these names for this project**. Your own name then stands at your side
of its next calls by itself. The other names wait as answers, because the next recording can count the voices in another order
and somebody else can call: on the website its page asks **Who is who?** where the voices were told apart, with something each
voice says and the names, one press each. **Not sure** ends the question for that recording.

### Export and share

**Export** saves a transcript as a file: Word, PDF (use **Print or save as PDF**), plain text, Markdown, SRT or
VTT subtitles, or JSON. Urdu and Hindi text keep the right shape and direction.

**Share** makes a link to a recording or a whole project.

1. Open the recording (or the project) and choose **Share**.
2. Choose who may open it:
   - **Anyone with the link**;
   - **Anyone with the link and a password**;
   - **Only people I choose**: type their emails. They sign in to the console with one of those emails, and their
     email must be confirmed.
3. Choose whether people may **download** the audio and the transcript, and when the link stops working (or
   never).
4. Copy the link. It is shown only once.

A project's link shows its recordings, newest first; each opens like a recording's link. You can revoke a link at
any time; it stops working at once for everyone who has it. On the computer and in the console, **Revoke** asks first.
**Shares** (in the console) and the share sheet in the apps list every link with its views and when it was last
opened.

**What comes into a project by itself stays private.** Recordings go into a project by themselves when one of its contacts
calls, when a filing rule fits, when somebody uses its request link, or when it is the project you chose under **Custom
words**. A project's share link does not show them until you say yes. What you put into the project yourself is shown. In the
console, the project's **Members** says how many are not shown: **Show them…** lets the link show them and every new one,
and **Stop showing them** ends that at once. To show only one of them, open it in the
console and choose the same project again. The yes counts for this project's own share links, not for its folders: to show
what came into a folder by itself, share that folder. Recordings that **Custom words** put there before version 2.4.1 are
still shown.

**Send to WhatsApp (computer, since v1.6).** On a recording, the WhatsApp button next to **Share**, or **⋯ → Send to
WhatsApp…** on its row, offers three ways, as on the phone:
- **Text only:** the transcript in the view you are reading (Roman Urdu, English, Urdu or the original). WhatsApp, or
  WhatsApp Web, opens with it ready; choose the chat and press send. The text is copied too: a very long transcript does
  not fit in the message, so only its start is there, and you paste the rest.
- **Text and voice:** the same, and the recording's audio is saved in your **Downloads** folder. **Attach the saved voice
  file in WhatsApp**: in the chat click **+** (or the paper clip), then **Document**, and choose the file.
- **Link (works for 7 days):** a link anyone can open for a week (with the audio when the recording has it); WhatsApp
  opens with the title and the link, and the link is copied.

**Send to WhatsApp (web console, since v1.6).** On a recording, the **WhatsApp** button next to **Share**, or **More →
Send to WhatsApp…** on its row in the Library, offers the same three ways: **Text only** (the view you are reading on the
recording page; from the Library, the view it opens in), **Text and voice** (the text in the message, and the audio saved
in your browser's downloads: **Attach the saved voice file in WhatsApp** with **+** or the paper clip, then **Document**)
and **Link (works for 7 days)**. WhatsApp, or WhatsApp Web, opens in a new tab with the message ready; the whole text is
copied too, because a long transcript only fits in part. **Copy text** is there as well, and on the recording page
**Copy for AI**.

**Send to a teammate** puts a recording or a project in the **Shared with me** folder of someone with an EchoLedger
account. Type their email and, if you like, a note. People without an EchoLedger account will not receive it, and nothing
tells you so: check with them if it matters. They can play and read it but not change it, and **Save to my library**
gives them their own copy, which stays even if you delete yours. Of a video you imported, or a sound file that cannot be
checked, they get the transcript only, not the audio.

A sent project holds the recordings that were in it when you sent it, while they stay there. A recording you file in it
later is not sent until you send the project again; its brief, notes and files stay current.

**Sent to** (in the same menu) lists whom you sent a recording or project to. **Stop sharing** takes it off their list
and they can no longer open it. A copy they already saved stays theirs. In the web console, **Shared › By me › Sent to
people** lists everything you sent in the workspace in one place.

**Request files** makes a link anyone can use to send you voice notes, recordings or documents, without an account.
Choose a project (or the Inbox), when the link stops working, and how many files and megabytes it takes. Audio and
video become recordings; PDF, Word, text and pictures go to the project's Files. Other file types are refused.

**Links open in the app.** On a phone with EchoLedger, an EchoLedger share, project or request link opens in the
app. A page in the browser offers **Open in EchoLedger**.

## 11. Projects and vocabulary

**Projects** (called Clients before v1.5) are folders for the people and work you record: a project keeps its
contacts, notes and instructions, files and recordings together. A project can hold folders of its own, up to four
levels (for example Acme › Invoices). Give each one a colour and a picture or letters, and pin the important ones.

- **Smart folders** sort the Library for you, without copying anything: **Inbox** (recordings in no project),
  **WhatsApp**, **WhatsApp Business**, **Google Meet**, **Zoom**, **Teams**, **Phone**, **Voice notes**,
  **Imported** and **Shared with me**. The Library itself still shows everything, newest first.
- **Filing rules** put new recordings in a project by themselves. A call with one of the project's contacts goes
  there first; then a rule on the title ("the title contains Acme"); then a rule on the app ("every Zoom call").
  Everything else waits in the Inbox. A rule never moves a recording that is already in a project. Add rules on the
  project's page.
- **Moving:** drag recordings onto the Inbox or a project in the Library's column, onto Pinned, or onto a pinned
  project in the sidebar (console and computer), or choose **Move** (all apps,
  also for several selected recordings).
- **Deleting a project** keeps its recordings: they go to the Inbox, and its folders move up a level.
- **A recording's project:** choose one on the recording's page, or set a default project in **Settings**.
- **Labels** are your own words on a recording, such as "contract". Select several recordings to move them,
  label them, pin them or export them together.
- **Vocabulary** helps EchoLedger spell names and special words. Add words to a project (**Projects → your project
  → Keyterms**) or to everyone (**Settings → General → Vocabulary**). If you fix a name in a transcript, EchoLedger offers
  to add it.
- **Replacements** change one word into another in every new transcript, for example "echo ledger" into
  "EchoLedger".

### Caller names

EchoLedger can tell who a call was with. The recording is then called **Call with Omar Khan**, not "WhatsApp call".

- **On the phone**, EchoLedger reads the name in WhatsApp's call notification. Turn it on in **Settings → Microphone →
  Permissions → Notification access**, then switch on **EchoLedger caller names**. EchoLedger reads only WhatsApp and
  WhatsApp Business call notifications. It ignores your messages and every other app. The name is kept on the phone
  for a few minutes and is sent only with that call's recording.
- **On Windows**, EchoLedger reads the name in the call window's title, for example "Omar Khan | Microsoft Teams" or
  "Meet - Weekly sync", and calls the recording **Omar Khan** or **Weekly sync**. Titles such as "Zoom Meeting" or a
  Meet code give no name. A meeting name is not added to a client's contacts.
- **Contacts.** Add the people you talk to under **Projects → your project → Contacts**: a name, a phone number and,
  if you like, their language. A call with a matching name or number is filed under that client. It is transcribed in
  the contact's language unless you chose a language for that recording.
- When you move a recording with a caller name to a client, EchoLedger adds the caller to that client's contacts. The
  next call with them is filed under the client by itself.

### Project pages: brief, call notes, memory and Ask

Open a project (**Projects → the project**) to see its tabs: **Notes** (the brief, memory and call notes),
**Recordings**, **Files**, **Screens** and **Ask**. Breadcrumbs at the top lead back up through its folders, and its
folders are listed above the tabs.

- **Call notes.** After every call, voice note or import filed under the project, EchoLedger writes short notes: what
  was asked for, changes, new things that are not in the brief, decisions, what to confirm with the client, deadlines
  and prices, and your own action items. Only sections with something in them are shown. Tap a line to hear that
  moment. Lines marked **verify** were unclear in the recording: check them before you rely on them. Nothing is added
  that was not said.
- **Brief.** One page about the project: goal, scope, constraints, deadlines, budget, people and terms. It is made from
  the project's files or, with none, from the calls so far. **Edit** it as you like; after an edit it is never rewritten
  by itself (**Make again** rewrites it on purpose).
- **Memory.** Decisions, open questions and changes from every call, dated, each with the call it came from. Hold a
  line to pin or remove it, or **Add** your own.
- **Files.** Add PDF, Word, Excel (.xlsx), text or Markdown files and photos of papers, or **Paste instructions**. They
  feed the brief and Ask, and stay encrypted on our server. Hidden rows and sheets of an Excel file are left out. Take a
  photo straight from above and in good light: what cannot be read for certain is marked **[?]**, never guessed. A voice
  note is a recording: import it and pick the project. On the computer you can drop it on the project's Files.
- **Ask.** Ask anything about the project ("When did we agree to launch?"). The answer is short and lists its sources:
  a call and the moment, or a file and the page. Answers can be in English or Roman Urdu.
  You can ask in one language about a call in another, once its translations are made. When only a part of your
  recordings was read for an answer, a line under it says so: which minutes were not read, or how many of how many.
- **Rate or report an answer.** Under each answer, tap the thumbs up or thumbs down to say whether it helped (tap it
  again to take it back). If an answer is wrong, harmful or offensive, tap **Report this answer**, pick what is wrong
  and add a note if you like. Our staff review reports; the answer's text goes with a thumbs down or a report, is kept
  for 90 days and is never used to train an AI model.
- **Copy for AI** copies the brief, memory and latest call notes, ready to paste into your own ChatGPT or Claude
  project.
- **Screens** shows what was on the shared screen in the project's meetings (see section 15b, Screen moments).
- **AI notes** can be switched off per project: then no call notes and no memory lines are made there by
  themselves. **Write notes** (in the apps **Write call notes**) still makes them for one call, and other things still use
  the AI, for example titles, translations, some suggested fixes, live help and your questions. The console shows what the AI costs each month; the budget is $5
  unless you change it. Anthropic does not train its models on what EchoLedger sends.

## 12. Languages

Tell EchoLedger which language is spoken and the transcript gets much better. The choices are **Auto**, **English**,
**Urdu**, **Arabic** and **More languages** (French, German, Spanish, Italian, Portuguese, Dutch, Turkish, Russian).

- **Urdu** always allows English words inside, the way people speak in Pakistan ("کل کی meeting reschedule کر دیں").
  Arabic does too. There is no separate "Urdu + English" any more.
- **Auto** only chooses between English, Urdu and Arabic, so a call is never tagged French by mistake. An admin can
  let Auto pick a More language too (**Settings → General → Auto may also pick**).
- Hindi is not offered. Urdu is never written in Hindi letters: such text is transcribed again as Urdu.
- Urdu goes to **Whisper large-v3** (the engine TurboScribe uses), each side of the call on its own. Text it
  invents in silences is removed.
- A long call is transcribed in parts: while it runs, the recording says **Transcribing… part 3 of 8**.
- Words and lines the engine was not sure of have a **dotted underline** in the desktop app, the phone app and the
  console. Tap or click one to hear it. The text stays exactly as the engine heard it.
- **Double-check** (console: **Settings → Engine per language**, off by default): a second engine listens again to
  up to 12 of those lines. Where it heard something different, its words appear in grey under the line (in the
  console: "Second engine heard: …"). You decide; the transcript is not changed. Each checked line costs well under
  one cent.

- **For a client:** give the client a default language. Every recording with that client uses it.
- **For everything else:** the default in **Settings → General → Transcription language** (on the phone:
  **Settings → General → Transcription**).
- **During a call:** tap the language button (for example **UR**) on the desktop recording controls, or on the
  phone next to the captions or on the Record tab. Live captions switch to the new language; the
  recording does not stop. The transcript switches language at that moment too.
- **After the call:** the "Waiting for you" list (Ask me, or calls left from before) has the same language button; the
  transcript uses whatever it shows when the call is kept. Calls kept automatically use the language of the call.
- **Any time later:** open the recording (desktop Library, the phone's recording page or the console) and choose
  **Re-transcribe as…** with the language. The current transcript stays until the new one is ready; then the new
  one is shown and **Current / Previous** switches between the two versions.
- If you change the language for a recording with a client, EchoLedger asks **"Use Urdu for Acme from now on?"**.
  **Yes** makes it that client's default.

The library, the player and exports show the language of the transcript. If an Urdu
transcript comes back in Hindi letters (or the other way round), the recording page says **Wrong script detected**:
one tap transcribes it again with the next engine. Search finds Urdu words however the engine spelled them, and
English words inside Urdu speech are found too. If a transcript is still not good, open the recording in the
console and choose **Re-transcribe as…** with its language: EchoLedger picks the engine. **Compare versions** shows
the current and the second version side by side, and you keep the better one.

### Show as: Roman Urdu, English and Urdu

A transcript can also be read in another form: an Urdu call in **Roman Urdu** (the same words in Latin letters) or
**English**; an English call in **Urdu** or **Roman Urdu**; an Arabic call in **English**. In the console open the
recording and press **Show as…**; after a minute or two the player shows **Original · Roman Urdu · English · Urdu**
(the ones that apply), **Export** offers Word, print and text files in each view, and **Share** can open
the link in a view. In the desktop Library and on the phone's recording page the same switch writes the views on the
first tap and shows them when ready (exports from there follow the view on screen). Urdu shows in Nastaliq letters and
Arabic in Naskh. The views are
written by AI and are labelled as views: the transcript itself never
changes. If you edit the transcript, make the views again. To open transcripts in a view by default (for example always
Roman Urdu), choose it in **Settings → Engine per language → Open transcripts as**; the original stays one tap away.

**Urdu is Roman Urdu by default.** An Urdu or mixed call opens in Roman Urdu: the transcript in Urdu letters comes
first, and converting it takes about a minute, shown as **Converting to Roman Urdu… 60%** on the recording and its
Library row. Once it is in, **Copy text**, **Copy with timestamps**, **Copy for AI** (its header then
says "Language: Roman Urdu"), WhatsApp text, **Share** and **Export** use Roman Urdu too; before that they use the words
as transcribed. Its automatic title is in Roman Urdu as well; a title you gave it is never changed.

### Find the best engine for your calls (Accuracy Lab)

The console's **Accuracy Lab** (owner only, under System) measures which engine writes your calls best. Use 10
typical recordings: **3 English, 3 Urdu, 3 mixed Urdu + English and 1 Arabic** (both speakers, a few noisy ones,
names you use). For each one:

1. Open the recording, choose **⋯ → Use as Accuracy Lab reference**, correct the text exactly as it was said (one
   line per turn, no speaker names) and save. A transcript of the same audio from TurboScribe, corrected, works too.
2. Choose **⋯ → Compare engines** and pick up to three engines for that language. You can pick two models of one engine:
   they run one after the other, and you see both results side by side. An engine without a model runs the model set on
   Settings, so it counts as that model. While a model is still running on a recording, it is not started again.
3. When all 10 are done, open **Accuracy Lab**. Each engine shows its word error rate (WER) and
   character error rate (CER): the share of words or letters it got wrong, left out or added. Lower is better. You
   also see how long it took and what an hour of audio cost.
4. Press **Apply winners**: the best engine becomes the first one for each language in **Settings → Engine per
   language** (the others stay as the fallback).

Since v1.5 a reference can also be in **Roman Urdu** (or uploaded as .txt, .srt, .vtt or .docx), and the Lab scores
the Original transcript and the Roman Urdu view separately, per category (Urdu, English, mixed Urdu and English, Arabic,
mixed Arabic and English). Some engines have more than one model,
and each model gets its own score, on the words exactly as it wrote them, before your vocabulary's replacements. Finished
runs are in **Export my data** too. **Apply winners** changes a list only when new recordings run the model that won; under
the table the Lab says why it leaves a list as it is.

### Urdu waits for its best engine (since v1.5)

Urdu and mixed (Auto) recordings are never handed to a weaker engine because the best one is busy. When it is rate
limited or down, the recording waits and is tried again (after 2, 4, 8, 16, then every 30 minutes), up to **6 hours**
(**Settings → Engine per language → Urdu waits for its best engine up to**). The recording page says **"Waiting to
transcribe — retrying at 2:05 pm"** meanwhile. Only after the wait does the next engine write it, and the recording then
says **"Backup engine — Re-transcribe?"**; **Re-transcribe** tries the best engine again. English and the other
languages still move to the next engine at once. EchoLedger paces its requests to stay under each engine's
limits.

### Privacy at the speech providers

EchoLedger deletes its copy at each provider as soon as the transcript is stored. Which provider receives what, for
which task and on what terms is in the Privacy Policy.

## 13. App lock

- **Windows and Mac:** **Account → This computer → App lock**. Set a PIN. Windows Hello, Touch ID or your Mac's password
  can unlock it too. The window locks after the time you choose. Recording carries on while it is locked. Turning the
  lock off or changing the PIN asks for your PIN first. Signing out turns the lock off: set a PIN again after you sign in.
- **Phone:** **Settings → Privacy & security → App lock**. It uses your fingerprint, face or phone PIN, so your
  phone needs a screen lock first. To keep EchoLedger's own screens out of screenshots and Recents too, turn on
  **Settings → Privacy & security → Privacy & data → Block screenshots of EchoLedger**.
- **Web console:** open **Security** to add a passkey, turn on two-step sign-in and see who signed in. Adding a
  passkey, linking or unlinking Google, turning on two-step sign-in or choosing a first password first asks
  **Confirm it's you**: your password, or a code from your authenticator app when
  two-step sign-in is on, or a code we email you when you have neither. You get an email about each change, and
  about a password set or changed. Google or your last passkey cannot be removed while it is your only way in.
- **Forgot password?** signs you out everywhere, removes your passkeys and unlinks Google, so nobody who added one
  keeps a way in. The email after the reset names them; add the ones you use again under **Security**.

## 13b. Notifications (since v1.5)

**Computer: Account → Notifications.** Every notification belongs to one kind, the same list as the phone's:
**Recording**, **Transcription**, **Enhancement** (Roman Urdu and other views, briefs, call notes), **Uploads**,
**Call capture & readiness**, **Sharing**, **Account & security**, **Usage & limits**, **Plan & payments** (your plan
request, payment checks and your plan ending), **Live Translate**, **App updates** and **Other**. Turn each kind on or
off, choose **Sound** or **Silent**, and press **Test** to see one. **Show notifications** turns them all off. **Quiet
hours** (from and to) hold notifications back, except **Call capture & readiness**, which is Critical: a call that
will not be recorded is always said.

**On the phone (since v1.6)**, **Settings → Notifications → Kinds of notification** lists each kind with its own switch,
**Test** (one sample notification) and **Sound & vibration** (Android's own page for that kind). If you switched a kind off
in Android's settings, it says so here with **Turn on in Android**. **Recording** cannot be switched off: Android shows it
while a recording runs.

**In the web console**, **Settings → Notifications** can show the same notifications as your browser's own while the
console is open in a tab. Turn on **Show notifications** and allow them when the browser asks. **Play sounds**, **Quiet
hours** (from and to, on your computer's clock) and **Notify me about** work as in the apps, with one switch for each
kind: **Transcription**, **Enhancement**, **Uploads**, **Sharing**, **Account & security**, **Usage & limits**, **Plan &
payments** and **Other**. **Send a test notification** shows one. Your choices are kept with your account, but each
browser asks for its own permission. Nothing shows while no console tab is open: for that, use the apps, or the emails
under **Email me about**. Like any notification on your computer, they can show the titles of your recordings, device
names and who shared with you, also on a locked screen or while you share your screen: turn them off, or use **Quiet
hours**, before you present.

**The bell in the console (since v1.6)** counts only what needs you: a transcription or upload that failed, the monthly
limit reached, an answer to your upgrade request, and calls waiting for **Keep** or **Discard**. Finished transcripts,
new devices and shares are listed but not counted. Above nine it says **9+**.

## 14. Storage (since 2.2.0)

Every plan comes with storage. **Settings → Storage** shows it on the phone, the computer and the web console, the same
everywhere:

- **Your storage:** a bar with how much is used, and what uses it: **Audio**, **Screen moments**, **Files** and
  **Trash**.
- **Plan**, with **Change plan** (see "Change plan: higher or lower" below).
- **Extra storage:** the storage add-ons you have, with their dates, and **Get more storage**.
- **Free up space**, **Keep recordings for**, **What to delete** and **Trash** (below).

When storage is nearly full, a banner says so on every screen, with **Free up space** and **Get more storage**
(**Hide for a day** hides it; in the web console × hides it for a day, or only until your next visit once storage is
95% used or full). You also get a notification and an email. While it is full, the apps and the web console also ask
once a day in a **Storage full** window, and the Storage page says what happens to new recordings on your plan, for
example "When storage is full, new recordings stay on your phone or computer for up to 7 days and upload once there's
space." Playing, reading, search and export keep working.

### Free up space

1. Open **Settings → Storage → Free up space**.
2. Choose what to remove:
   - **Delete old audio of transcribed recordings**, **Older than** 30, 60, 90, 180 or 365 days;
   - **Delete audio of large imported files you've already transcribed**;
   - **Empty Trash**.
3. The apps count first and the button says how much you get back, for example **Free 1.2 GB**. In the web console
   press **Check what can be freed** first.

Audio goes to the Trash. Transcripts, notes and screens stay. **Empty Trash** can't be undone, so it asks first.

### Get more storage

**Settings → Storage → Get more storage** adds storage to your plan; your plan stays as it is. On the phone and the
computer it opens the website. It says **Upgrade** when your plan takes no add-ons.

1. Choose a size under **Storage add-ons**, then **Pay for** 1 month (or 1 year, when offered).
2. Press **Request 5 GB storage** (the size you chose). Pay by bank transfer (or JazzCash, when the Pay screen shows
   it) with the request's reference code, then add the receipt, as for a plan (section 15a).
3. Once approved, the storage is yours at once, until the end of the month or year.

3 days before an add-on ends, and on its last day, you get an email and a notification with **Renew**. Renewing is a new
request: approved before the end date, the new period starts when the old one ends, with no gap. If you don't renew,
the add-on just ends. Nothing you stored is deleted.

### Keep recordings for

**Settings → Storage → Keep recordings for** sets how long recordings stay. It is the same on all your devices.

- Choose **7**, **14**, **30**, **60** or **90 days**, **Custom…** (a number of days), **Never delete** or your plan's
  default. Your plan sets the longest choice; longer ones say **Available on** with the plan that has them.
- **What to delete:** **Audio only** keeps transcripts, summaries and screen moments (recommended), or **Everything**.
- A shorter time first says how many recordings move now. Press **Move to Trash** to confirm, or **Cancel**.
- Never removed by this: recordings marked **Keep forever**, projects kept forever, and recordings still uploading or
  transcribing.

**3 days before**, the Activity list gets one item a day, for example "12 recordings will lose their audio in 3 days".
You also get a notification and an email with **Open recordings** and **Choose how long to keep recordings**. Mark
the ones you need as **Keep forever**, or keep a whole project in its settings.

On the day, they move to the **Trash**. Trash keeps them for 7 days, so you can still
bring them back. After that they are erased for good.

### Change plan: higher or lower

Only the workspace's owner or an admin can change its plan. Anyone else sees "Only the owner or an admin can change
this workspace's plan."

1. Open **Change plan**: under **Settings → Storage**, under **Plan & usage** in the apps, or under **Settings → Plan &
   billing** in the web console. It lists **Higher plans**, then **Lower plans**.
2. Choose a plan. **What changes** shows what is different before anything is sent: **Starts**, **Storage**,
   **Transcription minutes**, **Devices**, **Team members**, **Keep recordings for**, and what the new plan does not
   have. Below the plans, **Call Assistant on your plan** shows how many **Get ready** and **Go deeper** you used this
   month ("3 of 30 used"), with the chosen plan's number under each, and **Call Assistant on Pro** (the chosen plan)
   says whether it includes **Screen help**, the **Best model** and the **Project folder**.
3. If the new plan keeps recordings for fewer days, tick **I understand that older recordings will move to Trash.**
   The button stays off until you do.
4. A higher plan: **Request Pro** (the plan's name), then pay as in section 15a. It starts once approved.
5. A lower plan: while a paid plan runs, the lower one starts only when the paid one ends ("Until then you keep Pro.").
   A plan that costs nothing needs no payment: press **Move to Free**. A lower plan with a price is paid like a higher
   one.

Nothing is deleted when you move to a smaller plan. If your recordings are over its storage, new ones wait on your
devices until you free up space or get more storage.

**While a change waits**, your plan says "Your plan moves to Free on 1 January 2027." and shows **Cancel this change**
instead of **Change plan**. Press it, then **Cancel this change** again to stay on your plan (or **Keep the change**).
If you paid for it, write to us and we refund it.

## 15. Usage and budget

- The console **Usage** page shows the minutes and the cost for each month: the totals (streaming and final minutes,
  the recordings, what an hour of recording cost, Double-check), and per person, device, project and language.
  **Download CSV** gives the same numbers, one line per use.
- Your plan's monthly limits are under **Plan & usage**. At 80% you get a message. At 100% new captions and new
  transcripts stop, but your recording carries on and is kept on your device.

## 15a. Plans, paid features and your own transcription key (computer, since v1.6)

- **Account → Plan & usage** (also in the menu under your initials, top right) shows your plan, what you used of each limit (devices, storage, uploads,
  minutes) and your latest upgrade request.
- **Change plan, higher or lower** (since 2.2.0): **Settings → Storage → Change plan**, or **Account & plan…** (the
  EchoLedger menu on a Mac, **Ctrl+K** on Windows), lists **Higher plans** and **Lower plans**. A lower plan shows
  **What changes** before you choose it. Nothing is deleted: recordings over the new plan's storage wait on your
  computer until you free up space or get more storage. **Free** needs no payment: press **Move to Free**. While a
  change waits to start, **Cancel this change** on **Plan & usage** cancels it. Only the workspace's owner or an admin
  can change the plan. Every step is in section 14, "Change plan: higher or lower".
- **In Urdu** the app says the same: **ترتیبات → اسٹوریج → پلان تبدیل کریں**، یا **اکاؤنٹ اور پلان…** میں **بڑے پلان**
  اور **چھوٹے پلان** نظر آتے ہیں۔ چھوٹا پلان چننے سے پہلے **کیا بدلے گا** دکھاتا ہے۔ کچھ حذف نہیں ہوتا: نئے پلان کی
  اسٹوریج سے زیادہ ریکارڈنگز آپ کے کمپیوٹر پر انتظار کرتی ہیں جب تک آپ جگہ خالی نہ کریں یا مزید اسٹوریج نہ لیں۔
  **Free** پلان کے لیے کوئی ادائیگی نہیں: **Free پر جائیں** دبائیں۔ جو تبدیلی شروع ہونے کے انتظار میں ہو، اسے **پلان اور
  استعمال** میں **یہ تبدیلی منسوخ کریں** سے منسوخ کریں۔ پلان صرف ورک اسپیس کا مالک یا ایڈمن تبدیل کر سکتا ہے۔
- A feature your plan does not include shows one badge, like **PRO ✦** or **BUSINESS ✦**, with a small lock: on
  Record (Live Translate), on a transcript (Roman Urdu, English and Urdu views), in Settings (Screen moments), on a
  project's Notes, and in Plan & usage. Click it to see what the feature does and the plans side by side. **Request
  upgrade** (with a message if you like) sends the request to the owner; the app then shows how to pay and says
  "We'll activate it once confirmed". A pending request shows as pending until the owner decides.
- **Promo codes** (since v1.6.2): in the upgrade sheet choose **Have a promo code?**, type the code and press **Apply**.
  The plan's price shows the discount ("Rs 2,999 → Rs 1,500 / month with SAVE50") and **Request upgrade** sends the code
  with your request. A code for another plan says so ("This code is for Pro") and offers **Switch to Pro**. A 100 %
  code switches the plan on at once ("Your Pro plan is on until …"), with nothing to pay. While no promo code is on
  offer, the field is not shown.
- **All features** (since v1.6.2; under Plan & usage, or **Ctrl+K → All features**, **⌘K** on a Mac) lists every
  feature, in the same order in every app, with a line on what it does: a tick when your plan has it, otherwise its
  badge. The line at the top says how many your plan has ("Your plan has 6 of 15 features"). Locked features stay in
  view where they would be: the **AI notes** and **Screens** tabs of a project and **Ask** on its Notes, the **Keep
  screen moments** switch, **Double-check**, **Screens** and **Ask an AI assistant** on a
  recording, **Invite people** in the workspace menu and the command palette, and **Live Translate**. Clicking one opens
  the plans for that feature, never the feature itself.
- **Your own Groq key.** Free includes 120 transcription minutes a month, so it needs no key; once they are used up, a
  key you saved goes on with your recordings. A plan without included transcription always uses your own free Groq key.
  In the web console open **Settings → Transcription key** and follow the three steps: open console.groq.com and sign in,
  choose **API Keys → Create API key** and copy it, paste it and press **Save**. We check it once and keep it
  encrypted, only for your recordings. A recording made before you added a key says so, with **Add my Groq key**;
  after adding it, use **Re-transcribe** on that recording.
- The computer app has no transcription engine of its own: its transcripts come from your plan's minutes, or from your
  Groq key on a plan without included transcription. Live captions during a call use EchoLedger's speech service and
  follow your plan: Free has no live captions or dictation (the apps offer the upgrade), except captions during your
  Call Assistant session, within its minutes.

## 15b. Screen moments: what was on the screen (since v1.5)

During a meeting, the computer app keeps what was on the shared screen at each moment, so you (and an AI reading
the transcript) know what "this page" or "click here" meant.

- **Where:** in the computer app, **Settings → Recording → Screen moments**. **Keep screen moments** is on, and
  **Screens on during** is **Calls** (since 2.2.0): screens are off for voice notes, dictation and recordings you start
  yourself, and on during calls. Choose **Calls and meetings you start** to keep screens for those too. The recording
  controls still turn screens on or off for each recording. On a Mac, allow EchoLedger under **System
  Settings → Privacy & Security → Screen & System Audio Recording**. From macOS 15, macOS asks again about once a month
  whether EchoLedger may still see your screen: choose **Allow**. If you miss it, screen moments pause and the recording
  goes on. On Windows 10 a thin yellow border shows around what is captured; Windows 11 shows none.
- **On a Mac after an update:** if screen moments stop, open System Settings › Privacy & Security › Screen & System
  Audio Recording and turn EchoLedger off and on again, or remove it with − and add it back. Settings › Screen moments
  says when this happened.
- **What is kept:** only during a call (or a meeting you start, if you chose that), and by default only the
  meeting's window (Zoom, Teams, Google Meet in a browser, WhatsApp). A screen is kept when the picture changes and
  settles, or at once when someone says "this page", "click here", "yeh dekhein" and the like: at most one every
  5 seconds and 200 a meeting, sharp at the window's own size where it fits. **Capture screen now** on the recording
  pill keeps the screen whenever you press it, past that too. To keep only the screens you ask for, untick **More (⋯) ›
  Capture slides automatically** on the pill; it is remembered for that meeting app. A recording keeps at most 400
  screens.
- **Privacy:** the monitor button on the recording controls shows whether screens are on and pauses them with one
  tap. Screens pause by themselves while the meeting window is minimised or hidden, and whenever an app on your excluded
  list is on the screen (password managers are on it from the start). EchoLedger's own window is never in a screen. On
  Windows, choosing **Capture → The whole screen** leaves EchoLedger out by hiding its windows (the pill, captions and
  Call Assistant too) from your own screen shares as well, for the whole recording. A project can turn screens off for its
  meetings. Screens are encrypted on your computer until they are sent, and on our
  server after that; they are deleted with their recording.
- **In the transcript:** each screen sits under the line it was shown at ("Screen 7 · 14:32"). Click it to see it
  large, read the text on it, and play from that moment. A project's **Screens** tab collects all of them.
- **Text and descriptions:** your computer reads the text on each screen as it is sent (on a Mac and on Windows), so
  search finds words that were only on a screen, also with Describe screens off. With it on, EchoLedger also reads
  each screen (with Claude Haiku, which reads Urdu too) and writes one line about it. Switch it off in the console:
  **Settings → Screen moments → Describe screens**.
- **For your AI:** **Copy for AI** adds a line like "[Screen 7 at 14:32: the invoice page]" at each screen.
  **Export → Meeting pack** makes a PDF (the transcript with each screen at its moment; Claude and ChatGPT read both)
  or a ZIP with the transcript, the pictures and, if you like, the audio.
- **For AI, with screens** (since 2.2.0 in the apps): the transcript with every screen at the moment it was taken,
  labelled like "[Screen 7 at 14:32]". The **ZIP** is for AI tools that read files (README.md, transcript.md,
  transcript.txt and a screens folder); the **PDF** is for AI chat apps.
  - On the computer: on a recording, **⋯ → Export → For AI, with screens → ZIP** or **PDF**, then choose where to save.
  - On the phone: the recording's menu, **Export → For AI, with screens**. The share sheet opens when it is ready.
  - In the web console: **Download → For AI, with screens**.

## 15c. Ask an AI assistant about your recordings (since v1.5)

Add EchoLedger as a connector in Claude or ChatGPT, and you can ask them things like "What did Omar ask for on Tuesday's
call?". They read what you can open in the apps, and nothing else: they cannot record, change, share or delete
anything. Before you press **Allow**, EchoLedger asks **Confirm it's you** (your password, or a code), and you get an
email once the app is connected. You disconnect them under **Profile → Connected apps**.

The connector shows how to add it, what the AI can and cannot see, and example questions when you set it up.

## 15d. Smaller call audio on the computer (since 2.2.0)

The computer app now saves call audio in a smaller format, as the phone already did: a third to a quarter of the size
it was. Recordings take far less of your storage and upload faster. There is nothing to set. Older recordings stay as
they were. On a Mac older than macOS 15.4, the app makes a copy it can play by itself the first time you play one.

## 16. Live Translate: games and videos

Live Translate shows what is said in another app, translated, while you use it. It is for you, not for clients:
nothing is recorded or kept unless you switch saving on.

- **Game translate** (phone): teammates in PUBG Mobile, Call of Duty: Mobile or another game speak Arabic (or any
  language); English text appears in a small box over the game. Open the centre button → **Game translate**, choose
  your games and press **Start**, or switch on **Start with the game** so it starts when voice chat plays. The box
  never takes a touch: every tap goes to the game. Tap the small dot beside it to move or resize it (it locks again
  after 5 seconds); hold the dot for Pause, Hide, text size, opacity, the original line, the language and Stop.
- **Watch translate** (phone): films and videos get subtitles in Urdu (or English, Arabic…). Apps that protect their
  videos, such as Netflix, do not allow it and say so. If the capture helper can't tell which app is playing, Watch
  translate asks Android to share the sound instead (the same question as without the helper): tap **Start now**.
  **You → General → Help & diagnostics → Audio probe** shows what the helper sees.
- **Test translate** on each page plays a short sentence with the phone's own voice and shows the result, so you can
  set the box up without opening a game.
- **On the computer** (Windows): the **Record** page → **Live Translate**: choose an app that is playing sound, Game or
  Watch, the language, then **Start**. Live Translate never takes the mouse; **Ctrl+Shift+T** lets you move it,
  **Ctrl+Shift+H** hides it. It works over borderless or windowed games, not exclusive full screen. A browser is heard
  with all its tabs.
- **Quick Settings tiles** "Game translate" and "Watch translate" switch it on and off (also from Samsung Routines).
- **Cost and privacy:** about $0.18 an hour, only while someone speaks (the connection closes when it is quiet). The
  sound goes from your phone or computer straight to Soniox, which does not store it or train on it. Live Translate
  has its own monthly budget (default $10, Game translate → Privacy and budget): a warning at 80%, a pause at 100%,
  and for a workspace's owners and admins **Continue this month anyway**, up to twice the budget (a member asks an
  owner). It never stops your call transcripts.
- **Saving:** off by default. **Save session text** (Game) and **Save subtitles (.srt)** (Watch) write the translated
  text to Downloads/EchoLedger on the phone.
- It needs the capture helper (Shizuku) to hear game voice chat. Without it the phone asks to share the sound each
  time, and voice chat may be missing.

---

## Something is wrong?

**I hear nothing from the other side ("Not hearing the other side")**
- Make sure the call's sound plays through the speakers or headset that Windows uses by default.
- On Windows, open **Settings → Recording → Microphone** and run the 10-second test while the other side talks.
- On the phone, call capture must be connected. Open **Settings → Devices → This phone → Setup guide**. After a
  restart of the phone you must turn it on again.
- A muted call or a sound that is turned all the way down also gives silence.

**The Call Assistant says "I can't hear the other person yet"**
- On a Mac, press **Fix it** on the card and turn on EchoLedger in System Audio Recording, then press **Try again** on
  the card. If that doesn't help, quit and reopen EchoLedger.
- On Windows, press **Fix it** and choose the speakers or headset the call plays through.
- Before your next call, run **Check my setup** on the Call Assistant page (section 6c).

**My call was not recorded**
- Check that **Auto-record calls** and the app's switch are on (computer: **Account → Calls & meetings → Recording**).
- Open the **Record** screen. It says why the call was ignored, for example "Ignored: unknown site".
- In a browser, only Google Meet, WhatsApp Web and Zoom in the browser are known. Add other sites under **Call
  sites**, or record by hand.
- A short sound, such as a voice message, is not a call.

**A phone call says "No audio"**
- Open **Setup → Call capture → Test call capture** and speak for a few seconds. It checks each step and says
  what to do in plain words. Run it during a WhatsApp call to check the other side too.
- After a restart of the phone, start Shizuku again (or run the setup command). While auto-record is on and the
  helper is not running, the phone says **"Call capture isn't ready — tap to fix"**.
- Only one app can record a call: turn off other call recorders, for example CallVault.
- **Copy diagnostics** (same screen) copies a short report you can send to support. It never contains audio,
  names, numbers or what was said.
- A recording with no sound is marked **No audio** in grey. It has nothing to play; delete it in one tap.

**An upload is stuck**
- Open the Library and look at the upload list. Press **Retry**.
- Check your internet connection.
- Your recording stays on your device until it is uploaded and checked, so nothing is lost.
- If it says **Storage limit reached**, make room (delete recordings you no longer need, then empty **Recently
  deleted**), or choose a plan with more storage under **Plan & usage**.

**"Monthly transcription limit reached"**
- Your plan's transcription minutes for this month are used up. Recordings are still made and kept.
- Choose a bigger plan under **Plan & usage**, or wait for next month's minutes. Then open the recording in the console
  and choose **Transcribe again**. In a team workspace, its owner chooses the plan.

**"This computer was signed out on the server"** (or "This phone was signed out on the server")
- The device was signed out: revoked in the console or under **Account → Devices**, or by **Sign out everywhere**.
  Sign in again (section 3). Recordings waiting to upload stay on the device.

**I forgot my app lock PIN**
- On a computer, use **Windows Hello**, or **Touch ID** or your Mac's password. Otherwise press **Forgot your PIN?** on
  the lock screen: EchoLedger signs you out. Sign in again, then set a new PIN. Recordings that wait for their upload
  stay on the computer and go up after you sign in. On the phone, use your phone's own screen lock.

Still stuck? Open **Help → Contact support** in the console, or write to us from the **Contact** page on our website.
