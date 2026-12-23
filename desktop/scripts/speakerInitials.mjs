// A transcript's speaker avatars on the one initials rule (lib/personInitials.ts, the phone's and the web's): one letter,
// leading punctuation skipped, any script, and the person icon for a speaker with no name, never a "?". The fixture's
// kick-off call with &speakers=odd: its second and third lines have no speaker's name, and the client is "[Ops] Farah"
// (&speakers=odd-ur: "«سارہ» (ایکمی)", with "فرح خان" for the other side). The new look in English and in Urdu (right to
// left), and the classic one, which has no Urdu interface: in English, with the English names and with the Urdu ones;
// light and dark, at 1280 × 800 on a Mac, with the transcript's lines in view. Each picture is
// docs/design/screens/desktop/speaker-initials/<look>-<lang>-<theme>.png (classic-ur: the Urdu names). The run fails when
// an avatar shows a "?" or a punctuation mark, the unnamed speaker's avatar has no person icon, or a named speaker's isn't
// the expected letter.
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
/** The turns' avatars, in order, the first four: the other side, nobody, the other side again, then the client. */
const EXPECTED = {
  en: ["Y", "person", "Y", "O"],
  ur: ["ف", "person", "ف", "س"],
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
        const seen = await page.evaluate(({ selector, v2 }) => [...document.querySelectorAll(selector)]
          .filter((line) => (v2 ? line.classList.contains("el-segment--start") : !line.classList.contains("cont")))
          .slice(0, 4)
          .map((line) => {
            const avatar = line.querySelector(v2 ? ".el-avatar" : ".seg-avatar");
            if (!avatar) return "none";
            const text = avatar.textContent?.trim() ?? "";
            if (!text && avatar.querySelector("svg")) return "person";
            return text || "empty";
          }), { selector: lines, v2: look === "v2" });
        const dir = await page.evaluate(() => document.documentElement.dir || "ltr");
        await page.screenshot({ path: join(out, `${name}.png`) });
        console.log(`${name}: avatars ${seen.join(" ")}, ${dir}`);
        const want = EXPECTED[lang];
        if (seen.join(" ") !== want.join(" ")) problems.push(`${name}: avatars ${seen.join(" ")}, expected ${want.join(" ")}`);
        if (seen.some((a) => /[^\p{L}\p{N}]/u.test(a) && a !== "person")) problems.push(`${name}: an avatar shows punctuation`);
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
