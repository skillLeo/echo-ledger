# Store assets

What each store asks for (docs/LAUNCH.md 5.3 and 5.4) and the file that answers it. Every file comes from
`node desktop/scripts/storeKit.mjs` (the phone screenshots from the phone's host-rendered StoreShotsTest first), which
checks each rule below and fails on a miss: re-run it after a design change, a new name or a new mark.

- Product name: `EchoLedger`, from desktop/scripts/storeKit/brand.mjs (one constant).
- Mark: web/public/mark.svg, as it is today (its indigo plate). If the mark changes colour, re-run.
- Content: the light theme, and only the screens fixture's invented sample data (made-up names and companies, no phone
  numbers: checked). No real person or customer appears.

| Store | Asset | Specification | File | Made |
|---|---|---|---|---|
| Google Play | App icon | 512 × 512 px, 32-bit PNG with alpha, at most 1,024 KB | [play/icon-512.png](assets/play/icon-512.png) | 512 × 512, with alpha, 7 KB |
| Google Play | Feature graphic | 1,024 × 500 px, 24-bit PNG without alpha | [play/feature-graphic-1024x500.png](assets/play/feature-graphic-1024x500.png) | 1024 × 500, no alpha, 24 KB |
| Google Play | Phone screenshots (4 or more) | 1,080 × 1,920 px (9:16), 24-bit PNG without alpha; at least 4 for the recommendation spots | [play/phone-1-library.png](assets/play/phone-1-library.png) | 1080 × 1920, no alpha, 119 KB |
| Google Play | Phone screenshots (4 or more) | 1,080 × 1,920 px (9:16), 24-bit PNG without alpha; at least 4 for the recommendation spots | [play/phone-2-recording.png](assets/play/phone-2-recording.png) | 1080 × 1920, no alpha, 109 KB |
| Google Play | Phone screenshots (4 or more) | 1,080 × 1,920 px (9:16), 24-bit PNG without alpha; at least 4 for the recommendation spots | [play/phone-3-projects.png](assets/play/phone-3-projects.png) | 1080 × 1920, no alpha, 91 KB |
| Google Play | Phone screenshots (4 or more) | 1,080 × 1,920 px (9:16), 24-bit PNG without alpha; at least 4 for the recommendation spots | [play/phone-4-settings.png](assets/play/phone-4-settings.png) | 1080 × 1920, no alpha, 113 KB |
| Apple | App icon | 1,024 × 1,024 px PNG without transparency (the App Store rounds the corners) | [apple/icon-1024.png](assets/apple/icon-1024.png) | 1024 × 1024, no alpha, 15 KB |
| Microsoft | 1:1 app tile icon | 300 × 300 px PNG | [microsoft/tile-300.png](assets/microsoft/tile-300.png) | 300 × 300, with alpha, 8 KB |
| Microsoft | 16:9 Super hero art | 1,920 × 1,080 px PNG, no text in the image | [microsoft/hero-1920x1080.png](assets/microsoft/hero-1920x1080.png) | 1920 × 1080, no alpha, 780 KB |
| Microsoft | Desktop screenshots (4 or more) | PNG, 1,366 × 768 px or larger, up to 3,840 × 2,160; captions up to 200 characters | [microsoft/desktop-1-library.png](assets/microsoft/desktop-1-library.png) | 2732 × 1536, no alpha, 238 KB · Caption: Every call, meeting and voice note in one library, the same on your computer, your phone and the web. |
| Microsoft | Desktop screenshots (4 or more) | PNG, 1,366 × 768 px or larger, up to 3,840 × 2,160; captions up to 200 characters | [microsoft/desktop-2-transcript.png](assets/microsoft/desktop-2-transcript.png) | 2732 × 1536, no alpha, 230 KB · Caption: EchoLedger turns each recording into a transcript you can read, search, correct and play back from any line. |
| Microsoft | Desktop screenshots (4 or more) | PNG, 1,366 × 768 px or larger, up to 3,840 × 2,160; captions up to 200 characters | [microsoft/desktop-3-assistant.png](assets/microsoft/desktop-3-assistant.png) | 2732 × 1536, no alpha, 195 KB · Caption: Call Assistant helps you get ready for an interview or a client call, and suggests answers while you talk. |
| Microsoft | Desktop screenshots (4 or more) | PNG, 1,366 × 768 px or larger, up to 3,840 × 2,160; captions up to 200 characters | [microsoft/desktop-4-project.png](assets/microsoft/desktop-4-project.png) | 2732 × 1536, no alpha, 176 KB · Caption: Keep a client's or a project's recordings, files and notes together, and share them with your team. |
| Microsoft | Desktop screenshots (4 or more) | PNG, 1,366 × 768 px or larger, up to 3,840 × 2,160; captions up to 200 characters | [microsoft/desktop-5-calls.png](assets/microsoft/desktop-5-calls.png) | 2732 × 1536, no alpha, 215 KB · Caption: Choose which call apps EchoLedger records by itself, and change it for each app at any time. |
