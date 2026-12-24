// A transcript's speaker avatars on the one initials rule (lib/personInitials.ts, the phone's and the web's): one letter,
// leading punctuation skipped, any script, and the person icon for a speaker with no name, never a "?". In the new look
// each named speaker's colour comes from their whole name, so two who share an initial differ; classic keeps its colours
// for the two sides of the call. The fixture's kick-off call with &speakers=odd: its second and third lines have no
// speaker's name, the client is "[Ops] Farah" and the seventh line is "Olivia (Acme)", the same initial (&speakers=odd-ur:
// "«سارہ» (ایکمی)" and "سلمان (ایکمی)", with "فرح احمد" for the other side). The new look in English and in Urdu (right to
// left), and the classic one, which has no Urdu interface: in English, with the English names and with the Urdu ones;
// light and dark, at 1280 × 800 on a Mac, with the transcript's lines in view. Each picture is
// docs/design/screens/desktop/speaker-initials/<look>-<lang>-<theme>.png (classic-ur: the Urdu names). The run fails when
// an avatar shows a "?" or a punctuation mark, the unnamed speaker's avatar has no person icon, a named speaker's isn't the
// expected letter, or the colours don't follow the look's rule.
//   node scripts/speakerInitials.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = join(desktop, "..", "docs", "design", "screens", "desktop", "speaker-initials");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5291, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];
/**
 * The turns' avatars, in order: the other side, nobody, the other side, the client, the other side, the client's colleague
 * (the client's initial), the other side, the client, the other side.
 */
const EXPECTED = {
  en: ["Y", "person", "Y", "O", "Y", "O", "Y", "O", "Y"],
  ur: ["ف", "person", "ف", "س", "ف", "س", "ف", "س", "ف"],
};
/** The colour each name (the new look) or each side of the call (classic) has, and whether two of them share one. */
const colourRule = (turns, keyOf) => {
  const byKey = new Map();
  let mixed = false;
  for (const t of turns) {
    const key = keyOf(t);
    if (byKey.has(key) && byKey.get(key) !== t.colour) mixed = true;
    byKey.set(key, t.colour);
  }
  return { mixed, shared: new Set(byKey.values()).size < byKey.size };
};
try {
  for (const look of ["v2", "classic"]) {
    for (const lang of ["en", "ur"]) {
      for (const theme of ["light", "dark"]) {
        const name = `${look}-${lang}-${theme}`;
        const page = await browser.newPage({ viewport: { width: 1280, height: 800 }, colorScheme: theme, reducedMotion: "reduce" });
        page.setDefaultTimeout(120_000);
        const flags = look === "v2" ? `&uiflags=${FLAGS},${LAUNCH_FLAGS}${lang === "ur" ? ",v21_urdu&applang=ur" : ""}` : "";
        await page.goto(`${base}scripts/screens/index.html?screen=library&speakers=odd${lang === "ur" ? "-ur" : ""}&platform=macos&lights=1&theme=${theme}${flags}`);
        const lines = look === "v2" ? ".el-transcript > li.el-segment" : ".segments > .segment";
        await page.locator(lines).first().waitFor();
        if (look === "v2" && lang === "ur") await page.waitForFunction(() => document.documentElement.dir === "rtl", null, { timeout: 30_000 }).catch(() => undefined);
        await page.evaluate(() => document.fonts.ready);
        // The new look: the transcript's bars (Show as, its tools) at the top of the page, its lines below. Classic's pane
        // is short: its lines from the unnamed speaker's, so the client's turn shows too.
        await page.evaluate(({ selector, margin }) => {
          const top = document.querySelector(selector);
          top?.scrollIntoView({ block: "start" });
          let box = top?.parentElement;
          while (box && !(box.scrollHeight > box.clientHeight && /auto|scroll/.test(getComputedStyle(box).overflowY))) box = box.parentElement;
          if (box) box.scrollTop = Math.max(0, box.scrollTop - margin);
        }, look === "v2" ? { selector: ".el-recording__viewbar", margin: 16 } : { selector: '.segments > .segment[data-seg="1"]', margin: 8 });
        await page.mouse.move(0, 0);
        await page.waitForTimeout(800);
        const turns = await page.evaluate(({ selector, v2 }) => [...document.querySelectorAll(selector)]
          .filter((line) => (v2 ? line.classList.contains("el-segment--start") : !line.classList.contains("cont")))
          .map((line) => {
            const avatar = line.querySelector(v2 ? ".el-avatar" : ".seg-avatar");
            const text = avatar?.textContent?.trim() ?? "";
            return {
              letter: !avatar ? "none" : !text && avatar.querySelector("svg") ? "person" : text || "empty",
              who: line.querySelector(v2 ? ".el-segment__speaker" : ".seg-spk")?.textContent ?? "",
              side: line.classList.contains("ch-2") ? 2 : 1,
              colour: avatar ? (v2 ? avatar.getAttribute("data-colour") : getComputedStyle(avatar).backgroundColor) : null,
            };
          }), { selector: lines, v2: look === "v2" });
        const seen = turns.map((t) => t.letter);
        const dir = await page.evaluate(() => document.documentElement.dir || "ltr");
        await page.screenshot({ path: join(out, `${name}.png`) });
        // The new look: one colour per name, and these names' colours all differ (the two who share an initial too).
        // Classic: one colour per side of the call, and the two sides differ.
        const rule = look === "v2" ? colourRule(turns, (t) => t.who) : colourRule(turns, (t) => t.side);
        console.log(`${name}: avatars ${seen.join(" ")}; colours ${turns.map((t) => (look === "v2" ? t.colour : t.side)).join(" ")}; ${dir}`);
        const want = EXPECTED[lang];
        if (seen.join(" ") !== want.join(" ")) problems.push(`${name}: avatars ${seen.join(" ")}, expected ${want.join(" ")}`);
        if (seen.some((a) => /[^\p{L}\p{N}]/u.test(a) && a !== "person")) problems.push(`${name}: an avatar shows punctuation`);
        if (rule.mixed) problems.push(`${name}: one ${look === "v2" ? "name" : "side"} has two colours`);
        if (rule.shared) problems.push(`${name}: two ${look === "v2" ? "names" : "sides"} share a colour`);
        if (dir !== (look === "v2" && lang === "ur" ? "rtl" : "ltr")) problems.push(`${name}: the window reads ${dir}`);
        await page.close();
      }
    }
  }
} finally {
  await browser.close();
  await server.close();
}
if (problems.length) {
  console.error(problems.join("\n"));
  process.exit(1);
}
