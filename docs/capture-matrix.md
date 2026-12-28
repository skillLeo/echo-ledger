# Capture matrix: which EchoLedger windows show in screenshots and screen shares

Since desktop 2.0.14 (PLAN_V2_1_POLISH FIX-01, I-01 and I-02); since 2.1 with CA-A4 and CA-A5 (PLAN_CALL_ASSISTANT)
behind the `ca_privacy_v2` flag. One policy decides every window; this page is that policy, how it is enforced, the
line each window says, and the manual checks for the device slot, with their results.

## With `ca_privacy_v2` (CA-A4): everything private in calls

| Window | In a call | Outside a call | Toggle |
|---|---|---|---|
| Live Assist card | Private | Private | on the card (its header) |
| Captions | Private | Private | on the captions (their header) |
| Call window and its small bar (`md_window`) | Private | Private | on the call window (one toggle for both, not the captions') |
| Page after a call in a window of its own (`md_page`) | Private | Private | none |
| Recording controls (the pill) | **Private (new)** | **Private (new)** | **on the pill (a small lock, new)** |
| Main window | **Private (new)** | Visible | **the title row, next to the avatar (new)** |
| After-call card | Visible | Visible | none |
| Dictation box | Visible (decision 8) | Visible | none |
| Live Translate | by `hideFromSharing` | by `hideFromSharing` | Settings |

- "In a call" is any call or meeting recording (any recording), a meeting app's call EchoLedger detects, or a Live
  Assist session (`privacy::in_call_now`). The core looks every second (`spawn_call_watch`) and at a recording's start,
  so a recording's windows are private as they come.
- A choice made on a switch lasts until that window closes (`Privacy::forget_own`). A Visible choice also goes when a
  call starts or ends and that has held for 3 s (`CALL_SETTLE`, so a meeting detection that blinks never resets it):
  the next call starts private again (`forget_visible_own`). Only choices made before that change go; one made since
  (showing a window in the new call) stays. A choice to hide never goes by itself. A choice that is the
  default now is not kept (`share::choice_to_keep`). Nothing is saved in the settings file. The recording's start and
  the 1 s watch share one note of the call (`Privacy::note_in_call`), so one change is one reset.
- The toggle is one component, `PrivacyToggle` (`ShareToggle`), on every window and in Settings: a real switch
  (`role="switch"`, `aria-checked` while private, the label "Hide this window from screen shares"), a lock and "Private"
  or an eye and "Visible". The window's border is dashed while private and solid while visible. The pill is too small
  for a line: it has the lock (its border dashed while private) and a tooltip, and its line shows under it for 2 s after
  a press. The main window says its line at its foot, and has its frame, during a call or while private.
- Without the flag everything is as before (the table below): the card's and the captions' badge and its menu,
  Settings' rows, the captions' size; the main window may only hide the card or the captions from Settings. The flag
  turning on or off sets every flag at once (`privacy::flag_changed`); turning on, the captions grow by their line
  (18 px) and a captions place saved before grows by it once (`caption_place_share_line`), and captions on the screen
  take their new size at once.

**Decision record:** 2026-12-19, owner: everything private in calls by default; the pill and the main window get their
own toggle; replaces I-02.

### The account's switch and a window you showed (V23-11)

- **During calls, keep EchoLedger windows private** (Settings › Screen-share privacy, shown as "Private during calls";
  the account's `hide_live_words`, on by default) decides the four windows' default **during calls only**: on, all
  four are private; off, all four are shown. Outside calls it hides none of the four (the main window shows either way;
  the pill, the captions and the card only exist in calls). **Live Translate** has no row of its own with the flag and
  follows the same switch at all times, outside calls too (on: hidden, off: shown); during a call, as the call started.
  Every honest line (Settings' lead and footnote, the captions' line, Help) says what the switch does now: while it is
  off they say "Private during calls is off" and never claim the windows are private.
- A call keeps the switch **as it was when the call started** (`Privacy::call_private`): a sync in the middle of a call
  never changes a window. A change applies from the next call.
- A window the person showed or hid on itself (its switch, Settings' row or the tray's **Show in Screen Shares ›**,
  one state) keeps that choice until it closes or, for a shown one, until the call ends. A sync never touches it.
- **The reason is visible.** A window the account's default made private says "Set for your account · Change" on its
  own line (Change opens Settings at the switch) and on its Settings row; on Windows, while screen moments keep every
  EchoLedger window out of a whole-screen picture, the line says "Hidden while a screen picture is taken".
- The tray, the Mac menu bar's Call menu and the pill's More (with `ca_privacy_v2`): **Show in Screen Shares ›** lists
  the four windows, ticked while shown, a closed one greyed, then a line that claims no more than is known: "Unticked
  windows are private" (flags held, a Share Check that passed), "… · not checked yet", "Unticked windows may still
  show" (a check saw EchoLedger, a remote session, no flag), or "An unticked window couldn't be hidden" (its flag did not
  hold). The main window's timed hide moved to Settings ("Hide main window for a while"). Hide EchoLedger Windows Now
  stays.
- **Existing people** who had the live words shown (`hide_live_words` false): when `ca_privacy_v2` turns on, the switch
  is turned on once (`private_calls_migrated`, never again) and the main window says once "Private during calls is now
  on for all EchoLedger windows. Turn it off in Settings." (coordinator's decision, 2026-12-20).
- In a call, Settings says "Applies from your next call." under the switch.
- **On the phone (V23-12)** "in a call" is a call or meeting recording under way (`RecordingService` →
  `ShareGuard.setCall`), not a window being open: a voice note doesn't count, and neither does an Assistant session
  without a recording (unlike the desktop, where a Live Assist session alone counts). A sync of the switch outside a
  call applies at once to the windows that are neither open nor chosen; an open one takes it when it closes.

**Decision record:** 2026-12-20: a per-window choice made on this computer wins until that call ends; the account's
default applies only when a new call starts, and only during calls; outside calls nothing is hidden by it. The window
words stay CA-A5's ("Private · only you can see this", "Visible · others can see this in screen shares and recordings"):
the owner's plan wins over V23-11's draft wording.

**Owner's captions report (R2): fixed.** Cause: a sync of the account's switch turned this computer's choice back to
hidden on every sync, so captions the person showed were hidden again. Now a window you show stays shown, and a window
hidden by the account's default says so.

### The line (CA-A4): never more than EchoLedger knows

Each window with a toggle says one line at its foot (Settings beside its row), from `privacy::share::share_line`:

| What EchoLedger knows | Line | Colour |
|---|---|---|
| The window is private: its flag read back as set (`NSWindow.sharingType` none, `WDA_EXCLUDEFROMCAPTURE`), or it is off the screen for a whole-screen share (the step-away) | "Private · only you can see this" | green |
| The window is visible (the person's toggle, or the default outside a call) | "Visible · others can see this in screen shares and recordings" | warning |
| A Mac whose Share Check never ran on this macOS and app version | "Not checked on this Mac" with [Run Share Check] | warning |
| The last Share Check here saw the test window in the capture | "Whole-screen shares may show this · share one window or a tab" | warning |
| Windows before 10 version 2004 (`WDA_MONITOR`) | "Others see a black box here" | warning |
| A Remote Desktop session | "Visible in Remote Desktop" | warning |
| It should be private and its flag did not hold | "Couldn't keep this window private. It may show in screen shares." | red |

On the phone the same two lines say it, and the frame differs from the computer's dashes: a Private window keeps the
quiet hairline border of any card, and a Visible one's hairline takes the warning colour. From Android 15, until a
whole-screen share and the phone's own recorder are measured there (docs/MANUAL_QA.md, M1 and M2), the line says only
"Private · Change" in a muted colour, and Change opens Privacy & data, which says what isn't checked yet.

There is no blanket caution by system version: macOS 15 and later is "Private" like any other system until the Share
Check on that Mac measures otherwise (Reach `NotChecked` / `MeasuredVisible`, from `check::last_check_passed`). The
tests: `share::the_line_never_claims_more_than_the_system_keeps`.

### Mac: when hiding can't work (CA-A5)

- The safety net (`privacy/watch.rs`) steps every private window off the screen during a whole-screen share in a
  meeting app not confirmed to leave it out (it needs Screen Recording allowed and a sharing bar it knows: Zoom, Meet,
  Teams, Slack, WhatsApp; it is off while "I share one window or a tab" is on, and Settings' Mac line says so only while
  it can work): the card, the captions, Live Translate, and with the flag the pill and the
  main window too (the main window comes back if the person opens it, with its notice). A window the person made
  visible stays. Window and tab shares never trigger it (`watch::should_hide`; its tests).
- While it holds EchoLedger off the screen, nothing of EchoLedger appears, not even a notification: the notifications
  and the after-call card's notification wait and show once the share is over (`privacy::after_share`, at most 3 h).
- During a call the main window is private, so a whole-screen share steps it away too, unless the person made it
  Visible first (the guide says so).
- Before a share, on a Mac whose Share Check failed or never ran, the card says once per session: "On this Mac, share one
  window or a tab, not the whole screen. Then only you can see the Assistant." [How] opens Check screen-share privacy
  (the 3-picture guide is to come) and [Got it]. After a share the card comes back with "Your Assistant was hidden while
  you shared the whole screen." and [Share one window next time] ([Show on my phone] comes with CA-C5).

### Windows: owned windows and older builds

- `SetWindowDisplayAffinity` is set on each top-level window and read back. Its child windows (WebView2's content
  among them) are drawn into it and follow it. The windows it owns (a menu, a tooltip, a dialog of this process) are
  top-level windows of their own: they get the same affinity when it is set and at the 5 s check, the top-level windows
  listed once per pass (one `apply_all`, one window built: `privacy::Pass`) and EchoLedger's own registered windows left
  to their own flag (`win::owned_windows`,
  `win::apply_owned`); a mismatch is logged once. A window another process made (WebView2's own pop-ups, such as a list's
  drop-down) can't be set from EchoLedger and may show in a share while it is open.
- Before build 19041 the call gives `WDA_MONITOR`: a black box ("Others see a black box here"); the card and the captions
  are a black box at least whatever "On this Windows version" says, and their owned windows get the same.

### Downgrades

The choices are never saved. The one thing written is `captionPlaceShareLine` (a captions place grown by the line
once); an older build drops the key, so after a downgrade and an upgrade again a place saved meanwhile grows once more
(18 px more room, nothing hidden).

## Before `ca_privacy_v2` (2.0.14)

### The policy without the flag

Only the windows with **live words** are hidden, with one stated exception: the dictation box (decision 8). Everything
else shows, in screen shares and in the person's own screenshots and screen recordings.

| Window | Default | What changes it | macOS | Windows |
|---|---|---|---|---|
| Main window | shown | "Hide for…" (Settings › Screen-share privacy, the tray, the share notice), until the time chosen | `sharingType` read-only; none while hidden | `WDA_NONE`; `WDA_EXCLUDEFROMCAPTURE` while hidden |
| Recording controls (the pill) | **shown** | nothing | read-only | `WDA_NONE` |
| After-call card | **shown** | nothing | read-only | `WDA_NONE` |
| Dictation box (the person's own words as they type) | **shown: the stated exception** (decision 8) | nothing | read-only | `WDA_NONE` |
| Tray and menu-bar menus, tooltips, the input indicator (windows the system makes for EchoLedger) | **shown** | nothing | read-only | not affected |
| Captions | **hidden** | only its own window: "Show in screen shares" on the captions, until they close (never kept, never by a setting) | none | `WDA_EXCLUDEFROMCAPTURE` (a black box at least on Windows before 2004) |
| Live Assist card | **hidden** | only its own window: "Show in screen shares" on the card, until it closes (never kept, never by a setting) | none | `WDA_EXCLUDEFROMCAPTURE` (a black box at least on Windows before 2004) |
| Call window and its small bar (`md_window`) | **hidden** | only its own window: its switch in the call window, for both, until they close (never kept, never by a setting; the captions' switch never shows them) | none | `WDA_EXCLUDEFROMCAPTURE`; before Windows 2004 a black box, and a closed call window is taken away so that it leaves none |
| Page after a call in a window of its own (`md_page`) | **hidden** | nothing, by no switch | none | `WDA_EXCLUDEFROMCAPTURE`; before Windows 2004 a black box |
| Live Translate | **hidden** | Settings › Screen-share privacy › Live Translate (`hideFromSharing`), and "Show Live Translate for 10 min" | none | `WDA_EXCLUDEFROMCAPTURE` |
| Share Check test window and test card | hidden | nothing (they measure the flag) | none | `WDA_EXCLUDEFROMCAPTURE` |
| Share Check green control | shown | nothing | read-only | `WDA_NONE` |

"Hide EchoLedger windows" (the shortcut, the tray, Settings) takes every window off the screen, whatever the table says.
On a Mac, a whole-screen share in a meeting app not confirmed hidden takes the hidden windows (captions, Live Assist,
Live Translate) off the screen until it ends; the shown windows stay.

### Decisions behind it

- **The pill and the after-call card show** (the owner): they carry no one else's words, and they were missing from the
  owner's own screenshots and recordings (I-02).
- **The dictation box shows: the stated exception among the live words** (PLAN_V2_1_POLISH decision 8). It shows the
  person's own words as they type them, into an app that is already in the share. It has no privacy badge, and Settings
  says so on its own row ("Dictation box: Always shown · It shows your own words as you type them").
- **The tray is a native menu**, not a window of EchoLedger's. It was still missing from screenshots: the privacy
  service gave every window the system makes for EchoLedger (the tray's and the menu bar's menus, tooltips) the floating
  windows' flag. Those windows are shown now (`privacy::others_protected`).
- **Captions and the Live Assist card keep their stricter rule** (decided 2026-11-24): hidden unless shown from their
  own window, whatever the Screen-share privacy setting says. Nothing was migrated, and nothing can start showing live
  words for anyone who had set the setting to Off.
- **Live Translate follows the same switch as before** (`hideFromSharing`), now its only window.

### What Settings says

- Settings › Screen-share privacy: one lead line, "What others see when you share your screen.", then each window's
  state on its own row:
  - Main window: Shown in screen shares, with Hide from screen shares (for a while);
  - Recording controls (and the after-call card): Always shown;
  - Dictation box: Always shown · It shows your own words as you type them;
  - Live Assist card: Hidden · Show it from the card's own menu;
  - Captions: Hidden · Show them from the captions' own menu;
  - Live Translate: Hidden from screen shares / Shown in screen shares · Also hidden from your own screenshots.
- One footnote under those rows: "The main window shows in screen shares unless you hide it for a while." and the
  system's honest line:
  - macOS: "Hidden from screenshots and most screen shares. If you share your entire screen in some apps, it may still
    show. Share a single window to be safe." (On macOS 15 and later ScreenCaptureKit can ignore the flag; Apple has no
    public way to block capture.)
  - Windows: "Hidden from screen shares and recordings (Windows 10 version 2004 or later)."
- What the last check saw is the Check row's value ("Hidden, today").
- Onboarding's privacy step: "Live words (Live Assist, captions, translation) are hidden from screen shares. To show
  one, use its own window's menu.", the system's line and what the last check saw.
- The tray: "Hide the EchoLedger window from screen shares for… ›" (the main window only), and "Hide EchoLedger windows".
- The desktop has no Urdu interface yet; the page is checked right to left.

## How it is enforced

- **One place.** Every window is built through `privacy::window()` (`desktop/src-tauri/src/privacy/mod.rs`), which sets
  the flag on the builder before the first show and again whenever a choice changes (`apply_all`). `KNOWN` gives each
  window its kind and `protected()` is the rule; `privacy::policy()` is the table above, window by window.
- **The CI checks** (they run in `cargo test` and `npx vitest run` on both desktop workflows):
  - `every_window_is_built_through_the_privacy_service`: no window built outside `privacy::window`, and no
    `set_content_protected`, `setSharingType` (or the `setSharingType:` message form) or `SetWindowDisplayAffinity`
    outside `src-tauri/src/privacy`;
  - `capturePolicyWords.test.tsx`: no page code sets a window's capture flag;
  - `the_capture_policy_table`: the table above.
- **The smoke test** (`EchoLedger --smoke-test`, run on the built app on both CI runners) opens every window and reads
  its flag back from the system:
  - macOS: each window's `NSWindow.sharingType` and the window server's `kCGWindowSharingState`
    (`CGWindowListCopyWindowInfo`), the main window included, against the table; it fails with exit 7;
  - Windows: each window's `GetWindowDisplayAffinity` against the table, on the screen, put away and back, each time
    after clicks went to it and through it; it fails with exit 10. A window that Windows does not have on the screen
    then, or still has there once put away, fails with exit 13. A window the table hides
    is left out of the check only where Windows cannot keep the flag (before build 19041, session 0 with no interactive
    desktop, or a desktop DWM does not compose: `DwmIsCompositionEnabled`), and the run says so; anywhere else a flag
    that did not hold fails.
  - both: a made-up tone is recorded while the pages' processes are ended as in a crash (on Windows the browser's process
    too); the recording keeps every second, every page comes back and a main window that was behind stays there, else it
    fails with exit 14. The flags above are read
    after that, so a window that was built again is checked as well.
- **Outside the privacy service** only `privacy::apply_policy(app, label)` sets a flag (screen moments' shield of the
  main window); it derives the affinity from the table itself.

## Manual checks (device slot)

Set up: EchoLedger 2.0.14, signed in, defaults. Start a recording with captions on, open Live Assist if available, and
open Live Translate on Windows. The pill and the captions are on screen; open the tray menu for the tray rows.

Expected: the **shown** windows are in the picture; the **hidden** ones are not (on macOS whole-screen shares, may be).

### macOS 27.3 (the owner's Mac)

| # | How | Main window | Pill | After-call card | Dictation box | Tray menu | Captions | Live Assist | Result |
|---|---|---|---|---|---|---|---|---|---|
| M1 | ⇧⌘4 then Space, click the pill (window screenshot) | – | shows | – | – | – | – | – | |
| M2 | ⇧⌘3 (whole screen) | shows | shows | shows | shows | shows (open it first) | hidden | hidden | |
| M3 | `screencapture -x ~/Desktop/m3.png` in Terminal | shows | shows | shows | shows | shows | hidden | hidden | |
| M4 | ⇧⌘5 › Record Entire Screen, 5 s | shows | shows | shows | shows | shows | hidden | hidden | |
| M5 | Zoom › Share Screen › Desktop (whole screen) | shows | shows | shows | shows | – | may show | may show | |
| M6 | Zoom › Share Screen › one window (EchoLedger's main window) | shows | – | – | – | – | – | – | |
| M7 | Meet in Chrome › Present › Entire screen | shows | shows | shows | shows | – | may show | may show | |
| M8 | Meet in Chrome › Present › A tab (another tab) | – | – | – | – | – | – | – | |
| M9 | Teams › Share › Screen | shows | shows | shows | shows | – | may show | may show | |

"May show": macOS 15 and later lets ScreenCaptureKit capture windows that ask to be hidden; that is why the settings say
"most screen shares". Write what each app did, with its version.

### Windows 11

| # | How | Main window | Pill | After-call card | Dictation box | Captions | Live Assist | Live Translate | Result |
|---|---|---|---|---|---|---|---|---|---|
| W1 | Win+Shift+S › Full screen | shows | shows | shows | shows | hidden | hidden | hidden | |
| W2 | Snipping Tool › Record, 5 s | shows | shows | shows | shows | hidden | hidden | hidden | |
| W3 | Zoom › Share Screen › Screen | shows | shows | shows | shows | hidden | hidden | hidden | |
| W4 | Teams › Share › Screen | shows | shows | shows | shows | hidden | hidden | hidden | |
| W5 | Meet in Chrome or Edge › Present › Entire screen | shows | shows | shows | shows | hidden | hidden | hidden | |

## Results

Filled in after each device slot: the date, the system and app versions, and each row's result.

| Date | System | EchoLedger | Rows | Notes |
|---|---|---|---|---|
| | | | | |
