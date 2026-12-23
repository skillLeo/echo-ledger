// "Now using Headset (Jabra Evolve2) for their voice" under the recording pill on Windows 10 (their voice moved to the
// device the call app plays on), closed, in both designs, English and Urdu, light and dark, in its closed window
// (overlay::PILL_SIZE, 352 x 84: a line that lasts 3 s never grows it), into
// docs/design/screens/desktop/follow-line/pill-<design>-<lang>-<theme>.png; and with a name too long for the row
// (pill-<design>-<lang>-long.png, dark), where the name is cut and the words round it stay whole.
// The run fails when the line is missing, says its device's name without the isolates in Urdu, cuts the sentence,
// cuts a usual name, leaves a space or a bracket before a cut name's "…", reads Urdu left to right (its row too, the
// icon at its start), leaves the classic tray less room at its end than at its start, takes clicks in the new look, or
// doesn't fit the closed window.
//   node scripts/followLine.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = join(desktop, "..", "docs", "design", "screens", "desktop", "follow-line");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
const DEVICES = { usual: "Headset (Jabra Evolve2)", long: "Echo Cancelling Speakerphone (Jabra Speak 750)" };
const CLOSED = { width: 352, height: 84 };
const shots = [];
for (const design of ["classic", "v2"]) {
  for (const lang of ["en", "ur"]) {
    for (const theme of ["light", "dark"]) shots.push({ design, lang, theme, device: "usual", name: `pill-${design}-${lang}-${theme}` });
    shots.push({ design, lang, theme: "dark", device: "long", name: `pill-${design}-${lang}-long` });
  }
}

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5262, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];
try {
  for (const { design, lang, theme, device, name } of shots) {
    const page = await browser.newPage({ viewport: { width: 1200, height: 1100 }, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
    const urdu = lang === "ur" ? ",v21_urdu" : "";
    const flags = design === "v2" ? `&uiflags=${FLAGS},${LAUNCH_FLAGS}${urdu}` : urdu ? `&uiflags=${urdu.slice(1)}` : "";
    await page.goto(`${base}scripts/screens/index.html?screen=controls-follow&theme=${theme}&platform=windows&device=${device}${lang === "ur" ? "&applang=ur" : ""}${flags}`);
    const line = page.locator(design === "v2" ? "[data-testid=pill-news]" : "[data-testid=device-notice]").first();
    await line.waitFor({ timeout: 60_000 });
    await page.evaluate(({ width, height }) => {
      const window = document.querySelectorAll(".screens-window")[0];
      window.style.width = `${width}px`;
      window.style.height = `${height}px`;
    }, CLOSED);
    await page.mouse.move(0, 0);
    await page.evaluate(() => document.fonts.ready);
    await page.waitForTimeout(400);
    const text = (await line.textContent()) ?? "";
    const named = DEVICES[device];
    if (!text.includes(named)) problems.push(`${name}: the device's name is missing (${text})`);
    if (design === "v2" && (await line.getAttribute("data-hit")) !== null) problems.push(`${name}: the line takes clicks`);
    // The name in its own isolating element, the words round it whole and inside the row; the long name cut.
    const parts = await line.evaluate((row) => {
      const box = (el) => { const r = el.getBoundingClientRect(); return { left: r.left, right: r.right, top: r.top, bottom: r.bottom }; };
      const name = row.querySelector("bdi");
      const words = [...row.querySelectorAll(".el-pill-news__words, .mark-words")];
      const text = row.querySelector(".el-pill-news__text, .mark-text");
      const hidden = row.querySelector(".el-visually-hidden, .sr-only");
      const style = getComputedStyle(row);
      return {
        name: name ? { text: name.textContent, overflows: name.scrollWidth > name.clientWidth + 1, hidden: name.getAttribute("aria-hidden") === "true" } : null,
        said: hidden?.textContent ?? null,
        words: words.map((w) => ({ text: w.textContent, ...box(w) })),
        room: box(text ?? row),
        row: box(row),
        icon: box(row.querySelector("svg")),
        direction: style.direction,
        paddingEnd: parseFloat(style.paddingInlineEnd),
      };
    });
    // Whole, or cut by the line itself to a word's end and "…", the whole name said to screen readers instead.
    const cut = parts.name?.text !== named;
    if (cut && !(parts.name?.text?.endsWith("…") && named.startsWith(parts.name.text.slice(0, -1)) && parts.name.hidden && parts.said === named)) {
      problems.push(`${name}: the name is neither whole nor cut as it should be (${JSON.stringify(parts.name)}, said ${parts.said})`);
    }
    if (cut && /[\s([{\-–—,/:;]…$/u.test(parts.name.text)) problems.push(`${name}: "${parts.name.text}" has a loose end before its "…"`);
    if (parts.name?.overflows) problems.push(`${name}: the name runs past its room (${parts.name.text})`);
    // A usual name fits the row whole, in English and in Urdu; a long one is cut.
    if (device === "long" ? !cut : cut) problems.push(`${name}: the name is ${cut ? "" : "not "}cut (${parts.name?.text})`);
    // Urdu right to left, its row too: the icon at the row's start (its right).
    if (parts.direction !== (lang === "ur" ? "rtl" : "ltr")) problems.push(`${name}: the row reads ${parts.direction}`);
    const iconAtStart = lang === "ur" ? parts.row.right - parts.icon.right < parts.icon.left - parts.row.left : parts.icon.left - parts.row.left < parts.row.right - parts.icon.right;
    if (!iconAtStart) problems.push(`${name}: the icon is not at the row's start`);
    // The classic tray has no button: the same room at its end as at its start.
    if (design === "classic" && parts.paddingEnd < 12) problems.push(`${name}: the tray's end has ${parts.paddingEnd} px of room`);
    if (parts.words.length !== 2) problems.push(`${name}: ${parts.words.length} pieces of words round the name`);
    for (const words of parts.words) {
      if (words.left < parts.room.left - 0.5 || words.right > parts.room.right + 0.5) problems.push(`${name}: "${words.text}" is cut`);
    }
    const room = await page.locator(".screens-window").first().boundingBox();
    const box = parts.row;
    if (!room || box.top < room.y || box.bottom > room.y + room.height + 0.5 || box.left < room.x - 0.5 || box.right > room.x + room.width + 0.5) {
      problems.push(`${name}: the line is outside the closed window (${JSON.stringify(box)} in ${JSON.stringify(room)})`);
    }
    await page.locator(".screens-window").first().screenshot({ path: join(out, `${name}.png`) });
    console.log(`${name}: ${cut ? `${parts.name.text} (cut)` : text}`);
    await page.close();
  }
} finally {
  await browser.close();
  await server.close();
}
if (problems.length) {
  console.error(problems.join("\n"));
  process.exit(1);
}
