# The recording pill: how it looks (PILL-07)

The pill is small, dark and steady, like the system's own recording controls. It looks the same in the app's light and
dark themes, because it floats over other apps, not over EchoLedger.

Tokens: `component.pill.*` (sizes, type, shadow, timing) and `role.hud.*` (colours), in tokens/. The phone pill (PILL-08)
uses the same values through `EchoTokens`.

## Shape and size

```
collapsed   (  ●  1:40  ·  Muneeb · WhatsApp  )                       32 px tall, radius 16
open        (  ●  1:40  ·  Muneeb · WhatsApp  ┊  ⏸  ■  CC  📷  ⋯  )   the same height, only wider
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
| Window | the pill plus an 8 px transparent margin for the shadow. Clicks in the margin pass through. |

## Material

**Mac: the HUD material.**
- An `NSVisualEffectView` with material `hudWindow` and blending `behindWindow`, behind the page, with the pill's exact
  frame. Its mask is a rounded rectangle whose radius is half the height (`maskImage` with cap insets, not a layer
  corner radius).
- Its state is always **active**. The pill is a non-activating panel that never becomes key, so "follows window" would
  show the grey inactive look.
- The window itself stays transparent; it has no `set_effects` on the whole window. The window is bigger than the pill
  while a menu or a notice shows, and only the shapes the page names get the material.
- The page reports its material shapes as `{x, y, width, height, radius}` in CSS pixels: the pill, its open menu, the
  notice row. The core keeps one effect view per shape. Reports come:
  - when a shape's size settles (a ResizeObserver, once a frame at most);
  - never during an animation.
- The page waits for the core to say the material applied (as the main window's material does), and only then draws the
  pill's background as `role.hud.veil`. Until then, or if it fails, the page uses `role.hud.surface`.
- **Reduce transparency** (System Settings › Accessibility › Display) switches to the solid surface at once, and back.

**Windows (10 and 11): solid dark.**
- `role.hud.surface` with a 1 px `role.hud.border` inside the edge.
- No acrylic or Mica on the pill: acrylic lags behind the window while it's dragged.

**Both:**
- The shadow is `component.pill.shadow`, inside the 8 px margin.
- On a Mac the window's own shadow is off: the CSS shadow is the only one, so the two never double up.

## Colours (`role.hud`, the same in both themes)

| role | use |
|---|---|
| surface | the solid background (Windows, Reduce transparency, fallback) |
| veil | over the Mac material, so white words keep 4.5:1 over a bright window behind |
| text | the time, the label, menu items |
| text-secondary | the "·", shortcuts in menus, a sub-menu's back row |
| border / separator | the inner edge; the hairline before the buttons and between menu groups |
| hover / pressed | a button or menu row under the pointer / held down |
| selected + accent | a switched-on button (captions on): the accent at 24% with an accent icon; the menu's ✓ and ◉ |
| record | the recording dot |
| warning | paused: the amber dot and the word "Paused" |
| danger | Stop and delete, and a problem line |

Contrast, checked by tokens/test:
- words reach 4.5:1 on the surface and on a hovered row, and 3:1 while a row is held down;
- the dots and marks reach 3:1.

## States
- **Recording:** a red dot, the time, the label.
- **Paused:** an amber dot (it doesn't pulse), then "Paused" in amber in place of the time.
- **Saving:** "Saving…" with no dot.
- **A notice:** "✓ Voice note saved", then "Recording stopped · saved 0:04". The notice replaces the dot, time and label
  for its time. It's never shown beside a running time.
- **A problem:** one calm line in place of the label, for example "Microphone disconnected · Retry". The pill stays
  dark; only the dot turns `danger`.
- **Focus:** a 2 px accent ring 2 px outside the pill or button. It shows for keyboard focus only.

## Opening and closing
- The window grows first. Then the controls fade in and slide 4 px from the separator, taking `component.pill.open`
  (200 ms).
- Closing runs the other way: the controls fade, then the window shrinks.
- The material shape changes once, to its final size, at the start of opening and at the end of closing.
- Under Reduce motion there's no fade or slide.

## Menus (⋯)
- The same material as the pill:
  - radius 8;
  - rows 28 px tall;
  - at least 200 px wide;
  - 4 px padding.
- A check (✓) for switches. A radio dot (◉) for the call's choice: Transcribe this call / Save audio only. One of the
  two is always chosen.
- Shortcuts sit at the row's end in `text-secondary`. On a Mac they're written with the Mac's symbols (⌃⌥⌘M).
- Stop and delete comes last, in `danger`, with its icon.
- A sub-menu replaces the list. Its first row is "‹ Hide from screen shares" in `text-secondary`.
- The menu opens towards the middle of the screen, 4 px from the pill.

## Right to left (Urdu)
- The row runs from the right: the dot is at the start (the right edge), and the buttons follow towards the left.
- Icons aren't mirrored (pause, stop, captions, camera and ⋯ are media and object symbols). The ‹ › arrows in menus are
  mirrored.
- The time stays left-to-right, isolated.
- The Urdu pill is 40 px tall, so Nastaliq fits on one line without clipping. Its radius is 20, and its material shape
  follows.

## Pictures for the visual check
Our pill window only, never the full screen:
- collapsed, open and the menu, on a Mac over a light window and over a dark window;
- the same on Windows;
- paused, the notice and a problem line;
- Urdu, open with the menu;
- Mac with Reduce transparency on.
