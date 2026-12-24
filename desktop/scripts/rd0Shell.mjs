// RD-0 B3 (v2.css shell): the screens the change touches, before and after, at 1024 wide in light, dark and Urdu, into
// docs/design/screens/desktop/rd0-shell/<stage>/<shot>-<theme>-<lang>.png: home with the rail, the library with a row
// hovered, settings with its buttons, a dialog with a secondary and a danger button, and the sidebar layout under
// 780 px. The run fails when a screen doesn't open.
//   STAGE=before node scripts/rd0Shell.mjs      (STAGE=after by default; SHOTS=home,library one or more)
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS, palette, place, settings } from "../src/v2/gallery/cases.mjs";
import ur from "../src/i18n/ur.json" with { type: "json" };

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const stage = process.env.STAGE ?? "after";
const out = join(desktop, "..", "docs", "design", "screens", "desktop", "rd0-shell", stage);
const VARIANTS = [["light", "en"], ["dark", "en"], ["light", "ur"]];
/** The words in the window's language: the settings helper finds a group by its name. */
const say = (words, lang) => (lang === "ur" ? ur[words] ?? words : words);

const SHOTS = {
  home: { screen: "library", size: [1024, 720], open: palette("Home"), wait: ".el-rail" },
  library: {
    screen: "library", size: [1024, 720], open: place("library"), wait: ".el-rec:visible",
    after: async (page) => {
      // The pointer over the second row, as a person's (a hover() waits on what draws over it).
      const box = await page.locator(".el-rec:visible").nth(1).boundingBox();
      if (box) await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2);
      await page.waitForTimeout(300);
    },
  },
  settings: { screen: "settings", size: [1024, 720], open: (page, lang) => settings(say("Account & plan", lang))(page), wait: ".el-button" },
  dialog: {
    screen: "settings", size: [1024, 720], wait: "[role=dialog], [role=alertdialog]",
    open: (page, lang) => settings(say("Privacy & data", lang), { open: say("Delete my account", lang) })(page),
  },
  narrow: { screen: "library", size: [760, 640], open: place("library"), wait: ".el-sidebar, .el-rail" },
};
const chosen = process.env.SHOTS ? process.env.SHOTS.split(",") : Object.keys(SHOTS);

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5311, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];
try {
  for (const name of chosen) {
    const shot = SHOTS[name];
    for (const [theme, lang] of VARIANTS) {
      const file = `${name}-${theme}-${lang}`;
      const page = await browser.newPage({ viewport: { width: shot.size[0], height: shot.size[1] }, colorScheme: theme, reducedMotion: "reduce" });
      page.setDefaultTimeout(20_000);
      const urdu = lang === "ur" ? ",v21_urdu&applang=ur&lang=ur" : "";
      try {
        await page.goto(`${base}scripts/screens/index.html?screen=${shot.screen}&theme=${theme}&platform=macos&uiflags=${FLAGS},${LAUNCH_FLAGS}${urdu}`);
        await page.locator(".el-root").first().waitFor();
        await page.waitForTimeout(1200);
        await shot.open(page, lang);
        await page.locator(shot.wait).first().waitFor();
        if (shot.after) await shot.after(page);
        await page.evaluate(() => document.fonts.ready);
        await page.screenshot({ path: join(out, `${file}.png`) });
        console.log(`${stage}/${file}`);
      } catch (e) {
        problems.push(`${file}: ${String(e.message ?? e).split("\n")[0]}`);
      }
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
