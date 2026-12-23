# The recording pill: how it looks (PILL-07)

The pill is small, dark and steady, like the system's own recording controls. It looks the same in the app's light and
dark themes, because it floats over other apps, not over EchoLedger.

Tokens: `component.pill.*` (sizes, type, shadow, timing) and `role.hud.*` (colours), in tokens/. The phone pill (PILL-08)
uses the same values through `EchoTokens`.

## Shape and size

```
collapsed   (  ●  1:40  Muneeb · WhatsApp  )                       32 px tall, radius 16
open        (  ●  1:40  Muneeb · WhatsApp  ┊  ⏸  ■  CC  🖥  📷  ⋯  )   the same height, only wider
```

| | value |
|---|---|
| Height | 32 px, collapsed and open. Urdu: 40 px. |
| Radius | always half the height (16, or 20 in Urdu). Fully round, never a rounded rectangle. |
| Start inset | 12 px to the dot. |
| Dot | 8 px. It pulses gently (1.5 s); still under Reduce motion. |
| Dot → time → label | 8 px apart. |
| Text | 13/18, weight 500. The time uses tabular figures in the app font, never monospace. Urdu: Nastaliq 14/28. |
| Separator | a 1 px hairline, 16 px tall, between the label and the buttons. |
| Buttons | 28 px circles, 2 px apart, 20 px icons. The last one sits 2 px from the pill's end, so its curve follows the pill's. |
| Collapsed end | 12 px after the label. |
| Window | 352 × 84: the pill 4 px from the top (from the bottom when it opens upwards), its shadow and a row under it. A warning row or the start banner's one line makes it 352 × 132 (the Urdu pill, a two-line warning and the shadow); the menu 352 × 300, and 80 more with a warning (so does the start banner beside a warning). Clicks outside the shapes pass through. |

## Material

**Mac: the HUD material.**
- An `NSVisualEffectView` with material `hudWindow` and blending `behindWindow`, behind the page, with the pill's exact
  frame. Its mask is a rounded rectangle whose radius is half the height (`maskImage` with cap insets, not a layer
  corner radius).
- Its state is always **active**. The pill is a non-activating panel that never becomes key, so "follows window" would
  show the grey inactive look.
- The window itself stays transparent; it has no `set_effects` on the whole window. The window is bigger than the pill
  while a menu or a notice shows, and only the shapes the page names get the material.
- The page reports its material shapes as `{x, y, width, height, radius}` in CSS pixels, with the window's size: the
  pill, its open menu, the notice row. The core keeps one effect view per shape, kept at its distance from the edge the
  pill sits against (the window's top, or its bottom when the pill opens upwards) while the window grows and shrinks,
  and drops them when the window closes. Reports come:
  - when a shape or the window changes size (a ResizeObserver and the window's resize, once a frame at most);
  - at the start of a shape's opening animation, with the box it ends in (its scale and slide taken out);
  - one at a time, so the core applies them in order.
- Each shape waits for the core to say the material is under it where it is now (`data-material-on`), and only then
  draws its background as `role.hud.veil`. A new shape, or one that moved or changed size, draws `role.hud.surface`
  until then; so does every shape if the call fails. Only the pill's window gets the material.
- **Reduce transparency** (System Settings › Accessibility › Display) switches to the solid surface at once, and back:
  the core tells the page when it changes.

**Windows 11: the system's blur.**
- Under each shape the core puts a composition sprite with the host backdrop brush (what is behind the window, blurred
  by the system), behind the page and clipped to the shape's rounded rectangle. The window first asks DWM for the host
  backdrop (`DWMWA_USE_HOSTBACKDROPBRUSH`); without it the brush draws nothing. The window itself stays transparent, as
  on a Mac; the shapes are the same ones the page reports there, with the same wait for `data-material-on`.
- Not the window-wide acrylic or Mica: those cover the whole window, which is bigger than the pill while a menu or a
  notice shows, and acrylic lags behind the window while it's dragged.
- The brush has no tint of its own, so a shape draws `role.hud.surface` at 85 % over it: white words keep 4.5:1 over a
  white window behind, and what is behind shows as a shade.
- Each sprite keeps its distance from the edge the pill sits against while the window grows and shrinks (counted from
  the bottom when the pill opens upwards).
- **Transparency effects** off (Settings › Personalisation › Colours) is Windows' Reduce transparency: the solid
  surface at once, and back; the core tells the page when it changes.

**Windows 10: solid dark.**
- `role.hud.surface` with a 1 px `role.hud.border` inside the edge.

**Both:**
- The shadow is `component.pill.shadow` (2 px down, 8 px blur); the window's sizes leave room for it under the last
  shape.
- On a Mac the window's own shadow is off: the CSS shadow is the only one, so the two never double up.

## Colours (`role.hud`, the same in both themes)

| role | use |
|---|---|
| surface | the solid background (Windows 10, Reduce transparency or Transparency effects off, fallback); at 85 % over the Windows 11 blur |
| veil | over the Mac material, so white words keep 4.5:1 over a bright window behind |
| text | the time, the label, menu items |
| text-secondary | the "·" before Retry, shortcuts in menus, a sub-menu's first row |
| border / separator | the inner edge; the hairline before the buttons and between menu groups |
| hover / pressed | a button or menu row under the pointer / held down |
| selected + accent | a switched-on button (captions on): the accent at 24% with an accent icon; the menu's ✓ and ◉; Retry; a notice's ✓ |
| record | the recording dot |
| warning | paused: the amber dot and the word "Paused"; a problem line's words |
| danger | Stop and delete |

Contrast, checked by tokens/test:
- words reach 4.5:1 on the surface and on a hovered row, and 3:1 while a row is held down;
- the dots and marks reach 3:1.

### The after-call card beside it

The small after-call card and the grouped card next to the pill take the same roles, in both themes, so the two read
as one thing: the solid surface (their window has no material), text and text-secondary, the border, hover and pressed
on the buttons, danger for an error, the separator under the 8 s line with the accent running along it (text-secondary
while it waits). Transcribe, the one filled button, is the accent with the surface's colour for its words (5.6:1).
Pictures: `docs/design/screens/desktop/ux-12/after-*`.

## States
- **Recording:** a red dot, the time, the label.
- **Paused:** an amber dot (it doesn't pulse), then "Paused" in amber before the stopped time.
- **Saving:** "Saving…" in place of the label, after the dot and the time. The controls and the menu close; nothing to
  press.
- **A notice:** "✓ Voice note saved", then "Recording stopped · saved 0:04". The notice replaces the dot, time and label
  for its time. It's never shown beside a running time.
- **A problem:** one calm line in place of the label, for example "Couldn't pause · Retry". The pill stays dark and the
  dot stays red; only the line's words turn `warning`, and Retry is in `accent`.
- **Focus:** a 2 px accent ring 2 px outside the pill or button. It shows for keyboard focus only.

## Screens (SCR-01)
- **The default.** Screens are off for a voice note, dictation and a meeting started by hand with no call on. They turn
  on by themselves while a call is recorded: one detected (auto record, the Record? chip, the backup start), one
  started for a meeting app (Record now with Zoom on, Live Assist beside Meet), or a meeting app that comes on during
  the recording. The next recording starts from its own default again.
- **The button.** Between Captions and Capture screen now, for calls and meetings (a voice note has none). On: the
  monitor in `text` with a 6 px `accent` dot at its top end corner. Off: the monitor slashed (Lucide monitor-off) in
  `text-secondary`. Its name says what a press does: "Turn screens off" / "Turn screens on". Its tooltip adds how many
  were kept ("Turn screens off · 3 screens kept"), or, while screens wait, why: an excluded app, the permission, the
  meeting window hidden or not found, the recording paused ("Turn screens off · Paused: an excluded app is showing").
  It stays on one line; a tooltip longer than the room on its side moves back inside the 352 px window.
- **A choice stands.** A press decides for the rest of that recording, whatever comes on. Keep screen moments off in
  Settings means no screens and no button. Settings › Recording › Screen moments says the rule in one line
  ("Screens: off, on during calls"), and Screens on during › Calls and meetings you start keeps them on for meetings
  started by hand too.
- **Urdu.** The name and the tooltip come from the catalogue; the tooltip reads right to left in the Urdu face. The
  monitor and its slash are not mirrored.

## Opening and closing
- Opening the controls doesn't grow the window (352 fits): they fade in and grow from 96 %, taking
  `component.pill.open` (200 ms). Closing, they go at once; only the menu fades out.
- The window grows before the menu (or a row under the pill) shows, and shrinks once it's gone.
- The material shape changes once, to its final size, at the start of opening. On a Mac the menu and the start banner
  appear at once, as the system's own menus do (a fade would show the material before them), Reduce transparency or
  not; so do they on Windows 11 while its blur is on. With Transparency effects off, and on Windows 10, the menu fades
  in and grows from 96 % over `motion.fast`, and the banner fades in sliding 12 px down over `motion.base`. A closing
  menu has no material: it fades out on the solid surface.
- Under Reduce motion there's no fade or slide.

## Menus (⋯)
- The same material as the pill:
  - radius 8;
  - rows 28 px tall;
  - at least 200 px wide;
  - 4 px padding.
- A check (✓) for switches that are on. The call's choice, Transcribe this call / Save audio only, shows ◉ for the
  chosen one and ○ for the other (a radio group to a screen reader). One of the two is always chosen.
- Shortcuts sit at the row's end in `text-secondary`. On a Mac they're written with the Mac's symbols (⌃⌥⌘M).
- Stop and delete comes last, in `danger`, with its icon.
- A sub-menu replaces the list. Its first row, "‹ Hide from screen shares", is in `text-secondary` and goes back.
- The menu opens towards the middle of the screen, 4 px from the pill.

## Right to left (Urdu)
- The row runs from the right: the dot is at the start (the right edge), and the buttons follow towards the left.
- Icons aren't mirrored (pause, stop, captions, the monitor, camera and ⋯ are media and object symbols). The ‹ › arrows in menus are
  mirrored.
- The time stays left-to-right, isolated.
- The Urdu pill is 40 px tall, so Nastaliq fits on one line without clipping. Its radius is 20, and its material shape
  follows.

## Pictures for the visual check
Our pill window only, never the full screen:
- collapsed, open and the menu, on a Mac over a light window and over a dark window;
- the same on Windows 11, over a light and a dark window, and dragged;
- paused, the notice and a problem line;
- Urdu, open with the menu;
- Mac with Reduce transparency on; Windows 11 with Transparency effects off; Windows 10.
