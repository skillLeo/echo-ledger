// UX-19: the desktop's two first-run tips beside what they point at in the rail, in the screens fixture, saved under
// docs/design/screens/desktop/first-run-tips/:
//   record-<platform>-<lang>-<theme>[-1024].png   the app's second open: "More ways to record: voice note, import" beside Record
//   avatar-<platform>-<lang>-<theme>[-1024].png   the next open, Record's closed: "Your account, theme, zoom and settings are here"
// On a Mac and on Windows: English light 1280 and 1024 wide, English dark and Urdu light 1280 wide.
// The run fails when a tip is missing, says other words, covers what it points at, or runs off the window.
//   node scripts/firstRunTips.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS as V2_FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.env.FIRST_RUN_TIPS_OUT ?? join(desktop, "..", "docs", "design", "screens", "desktop", "first-run-tips");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5245, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];
const WORDS = {
  record: { en: "More ways to record: voice note, import", ur: "ریکارڈ کرنے کے مزید طریقے: وائس نوٹ، امپورٹ" },
  avatar: { en: "Your account, theme, zoom and settings are here", ur: "آپ کا اکاؤنٹ، تھیم، زوم اور ترتیبات یہاں ہیں" },
};
const ANCHOR = { record: ".el-rail__record", avatar: ".el-rail__me" };

const SHOTS = [["en", "light", 1280], ["en", "light", 1024], ["en", "dark", 1280], ["ur", "light", 1280]];
for (const tip of ["record", "avatar"]) {
  for (const platform of ["macos", "windows"]) for (const [lang, theme, width] of SHOTS) {
    const name = `${tip}-${platform}-${lang}-${theme}${width === 1024 ? "-1024" : ""}`;
    const page = await browser.newPage({ viewport: { width, height: 740 }, colorScheme: theme, reducedMotion: "reduce" });
    page.setDefaultTimeout(120_000);
    // The app opened once before (and Record's tip closed, for the avatar's).
    const kept = JSON.stringify({ opens: 1, done: tip === "avatar" ? ["record"] : [] });
    await page.addInitScript((value) => {
      if (!window.sessionStorage.getItem("echoledger-first-run-tip")) window.localStorage.setItem("echoledger-first-run-tips", value);
    }, kept);
    const urdu = lang === "ur" ? ",v21_urdu&applang=ur&lang=ur" : "";
    await page.goto(`${base}scripts/screens/index.html?screen=library&theme=${theme}&uiflags=${V2_FLAGS},${LAUNCH_FLAGS}${urdu}${platform === "macos" ? "&platform=macos&lights=1&computer=macos" : "&platform=windows"}`);
    const shown = page.locator(".el-first-tip");
    await shown.waitFor();
    await page.mouse.move(900, 600);
    await page.evaluate(() => document.fonts.ready);
    await page.waitForTimeout(400);
    const seen = await page.evaluate((anchor) => {
      const box = (el) => el.getBoundingClientRect();
      const tipBox = box(document.querySelector(".el-first-tip"));
      const at = box(document.querySelector(anchor));
      const overlap = Math.max(0, Math.min(tipBox.right, at.right) - Math.max(tipBox.left, at.left)) * Math.max(0, Math.min(tipBox.bottom, at.bottom) - Math.max(tipBox.top, at.top));
      const rail = box(document.querySelector(".el-rail"));
      return { text: document.querySelector(".el-first-tip__text").textContent, kind: document.querySelector(".el-first-tip").dataset.tip, overlap,
        tip: { left: tipBox.left, top: tipBox.top, right: tipBox.right, bottom: tipBox.bottom }, at: { top: at.top, bottom: at.bottom }, rail: { left: rail.left, right: rail.right } };
    }, ANCHOR[tip]);
    if (seen.kind !== tip) problems.push(`${name}: the ${seen.kind} tip`);
    if (seen.text !== WORDS[tip][lang]) problems.push(`${name}: "${seen.text}"`);
    if (seen.overlap > 0) problems.push(`${name}: it covers what it points at`);
    if (seen.tip.left < 0 || seen.tip.right > width || seen.tip.top < 0 || seen.tip.bottom > 740) problems.push(`${name}: it runs off the window`);
    console.log(`${name}: "${seen.text}"`);
    const top = Math.max(0, Math.min(seen.tip.top, seen.at.top) - 16);
    const bottom = Math.min(740, Math.max(seen.tip.bottom, seen.at.bottom) + 16);
    // The rail and the tip beside it (on the rail's left in right to left).
    const left = Math.max(0, Math.min(seen.tip.left, seen.rail.left) - 24);
    const right = Math.min(width, Math.max(seen.tip.right, seen.rail.right) + 24);
    await page.screenshot({ path: join(out, `${name}.png`), clip: { x: left, y: top, width: right - left, height: bottom - top } });
    await page.close();
  }
}

await browser.close();
await server.close();
if (problems.length) {
  console.error(problems.join("\n"));
  process.exit(1);
}
console.log(`saved in ${out}`);
