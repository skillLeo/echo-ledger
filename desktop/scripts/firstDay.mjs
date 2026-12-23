// The first day (PR-H06) at the top of the Library: the question (calls, meetings or interviews), Get started after
// answering Interviews (a practice first), with the free Pro trial's line, and the sample recording. In the screens
// fixture (every v2 flag on, a computer on its first day with an empty library, Pro on its trial with 5 days left), light and dark, in English and Urdu,
// at 1280 × 800 and 860 × 700. Saved under docs/design/screens/desktop/first-day/<lang>-<width>-<step>[-dark].png (FIRST_DAY_OUT for
// another folder). The run fails when the question has no three answers or a step is missing.
//   node scripts/firstDay.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.env.FIRST_DAY_OUT ?? join(desktop, "..", "docs", "design", "screens", "desktop", "first-day");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
const SIZES = [{ width: 1280, height: 800 }, { width: 860, height: 700 }];
const WORDS = {
  en: { interviews: "Interviews", open: "Open", sample: "Explore a sample recording" },
  ur: { interviews: "انٹرویوز", open: "کھولیں", sample: "نمونے کی ریکارڈنگ دیکھیں" },
};

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5265, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];

try {
  for (const lang of ["en", "ur"]) {
   for (const theme of ["light", "dark"]) {
    for (const size of SIZES) {
      const w = WORDS[lang];
      const label = (name) => `${lang}-${size.width}-${name}${theme === "dark" ? "-dark" : ""}`;
      const page = await browser.newPage({ viewport: { width: size.width, height: size.height }, colorScheme: theme, reducedMotion: "reduce" });
      page.setDefaultTimeout(120_000);
      await page.addInitScript(() => Object.defineProperty(Navigator.prototype, "platform", { get: () => "MacIntel", configurable: true }));
      const urdu = lang === "ur" ? ",v21_urdu&applang=ur&lang=ur" : "";
      await page.goto(`${base}scripts/screens/index.html?screen=library-empty&firstday=1&plan=pro&trial=5&theme=${theme}&uiflags=${FLAGS},${LAUNCH_FLAGS}${urdu}&platform=macos&lights=1&computer=macos`);
      await page.locator(".el-first-day").waitFor();
      await page.mouse.move(0, 0);
      await page.waitForTimeout(800);
      const choices = await page.locator(".el-first-day__choice").count();
      if (choices !== 3) problems.push(`${label("question")}: ${choices} answers`);
      if (!(await page.locator('[data-testid="trial-line"]').count())) problems.push(`${label("question")}: no trial line`);
      await page.screenshot({ path: join(out, `${label("question")}.png`) });
      await page.locator(".el-first-day__choice", { hasText: w.interviews }).click();
      await page.waitForTimeout(400);
      const steps = await page.locator(".el-library-setup .el-step").allInnerTexts();
      if (!steps.some((s) => s.includes(w.sample))) problems.push(`${label("checklist")}: no sample step`);
      await page.screenshot({ path: join(out, `${label("checklist")}.png`) });
      await page.locator(".el-library-setup .el-step", { hasText: w.sample }).getByRole("button", { name: w.open }).click();
      await page.locator('[data-testid="sample-recording"]').waitFor();
      await page.waitForTimeout(400);
      await page.screenshot({ path: join(out, `${label("sample")}.png`) });
      console.log(`${lang} ${theme} ${size.width}: done`);
      await page.close();
    }
   }
  }
} finally {
  await browser.close();
  await server.close();
}
if (problems.length) {
  console.error(`\n${problems.join("\n")}`);
  process.exit(1);
}
console.log(`saved in ${out}`);
