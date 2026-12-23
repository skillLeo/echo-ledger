// BA-05: Settings' panel search for "micro" at the main window's default size (945 × 719): each match says where it is
// under its name, so the two "Microphone" rows are told apart. English and Urdu (right to left), light and dark, on a
// Mac, in the screens fixture, window only, into docs/design/screens/desktop/rd0-fixes-2/search-micro-<lang>-<theme>.png.
// The run fails when the matches don't show, a match has no line under its name, a line is cut, or the two
// Microphones say the same.
//   node scripts/settingsSearchWhere.mjs            (LANGS=ur takes one language)
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = join(desktop, "..", "docs", "design", "screens", "desktop", "rd0-fixes-2");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
const LANGS = process.env.LANGS ? process.env.LANGS.split(",") : ["en", "ur"];
const MIC = { en: "Microphone", ur: null };

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5292, strictPort: false, fs: { allow: [join(desktop, "..")] } } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];

try {
  for (const lang of LANGS) {
    for (const theme of ["light", "dark"]) {
      const name = `search-micro-${lang}-${theme}`;
      const page = await browser.newPage({ viewport: { width: 945, height: 719 }, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
      page.setDefaultTimeout(60_000);
      await page.addInitScript(() => Object.defineProperty(Navigator.prototype, "platform", { get: () => "MacIntel", configurable: true }));
      const urdu = lang === "ur" ? ",v21_urdu&applang=ur&lang=ur" : "";
      await page.goto(`${base}scripts/screens/index.html?screen=settings&theme=${theme}&uiflags=${FLAGS},${LAUNCH_FLAGS}${urdu}&platform=macos&lights=1&computer=macos`);
      if (lang === "ur") await page.waitForFunction(() => document.documentElement.dir === "rtl", null, { timeout: 30_000 }).catch(() => undefined);
      await page.locator("[data-v2=settings]").first().waitFor();
      await page.waitForTimeout(1000);
      // At this size the panel starts folded: open it as the home's Show groups does, then its search box.
      await page.evaluate(() => window.dispatchEvent(new CustomEvent("echoledger:show-panel")));
      const box = page.locator(".el-panel__search input").first();
      await box.fill("micro");
      await page.waitForTimeout(600);
      const rows = await page.evaluate(() => {
        const list = [...document.querySelectorAll(".el-nav-list")].find((ul) => ul.querySelector(".el-nav-item__line"));
        if (!list) return null;
        return [...list.querySelectorAll("button")].map((b) => {
          const line = b.querySelector(".el-nav-item__line");
          const label = b.querySelector(".el-nav-item__label");
          return {
            name: label?.textContent ?? "",
            line: line?.getAttribute("data-line") ?? "",
            cut: !!line && (line.scrollWidth > line.clientWidth + 1 || line.scrollHeight > line.clientHeight + 1),
          };
        });
      });
      if (!rows || rows.length === 0) problems.push(`${name}: no matches with a line`);
      else {
        for (const r of rows) {
          if (!r.line) problems.push(`${name}: "${r.name}" has no line under its name`);
          if (r.cut) problems.push(`${name}: "${r.name}"'s line is cut: ${r.line}`);
        }
        const mic = MIC[lang] ?? rows.find((r) => rows.filter((o) => o.name === r.name).length > 1)?.name;
        const mics = rows.filter((r) => r.name === mic);
        if (mics.length !== 2) problems.push(`${name}: ${mics.length} rows named ${mic}`);
        else if (mics[0].line === mics[1].line) problems.push(`${name}: the two ${mic} rows say the same: ${mics[0].line}`);
      }
      await page.mouse.move(0, 0);
      await page.evaluate(() => document.fonts.ready);
      await page.waitForTimeout(600);
      await page.screenshot({ path: join(out, `${name}.png`) });
      console.log(`${name}: done`);
      await page.close();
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
