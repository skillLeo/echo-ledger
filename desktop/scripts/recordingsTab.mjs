// REC-02: Record now with no meeting on records the people in the room: a Recording, not a voice note. In the screens
// fixture (`&inperson=1`: one such recording in the list and one recording now), saved under
// docs/design/screens/desktop/rec-02-recordings/:
//   <platform>-<theme>-<lang>.png   the Library's Recordings tab open, with the recording in the room (and the fixture's
//                                   imported file, also of the kind other), and the status line "Recording · in person · 1:40"
// The run fails when the tab, the row or the status line says other words.
//   node scripts/recordingsTab.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS as V2_FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.env.RECORDINGS_TAB_OUT ?? join(desktop, "..", "docs", "design", "screens", "desktop", "rec-02-recordings");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5244, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];
const strip = (s) => (s ?? "").replace(/[⁦-⁩‎‏]/g, "").replace(/\s+/g, " ").trim();

const WORDS = {
  en: { library: "Library", tab: "Recordings", status: "Recording · in person" },
  ur: { library: "لائبریری", tab: "ریکارڈنگز", status: "ریکارڈنگ · آمنے سامنے" },
};

for (const [platform, theme, lang] of [["windows", "light", "en"], ["windows", "dark", "en"], ["windows", "light", "ur"], ["macos", "light", "en"]]) {
  const name = `${platform}-${theme}-${lang}`;
  const page = await browser.newPage({ viewport: { width: 1280, height: 800 }, colorScheme: theme, reducedMotion: "reduce" });
  page.setDefaultTimeout(120_000);
  const urdu = lang === "ur" ? ",v21_urdu&applang=ur&lang=ur" : "";
  const mac = platform === "macos" ? "&computer=macos" : "";
  await page.goto(`${base}scripts/screens/index.html?screen=library&theme=${theme}&uiflags=${V2_FLAGS},${LAUNCH_FLAGS}${urdu}&platform=${platform}${mac}&inperson=1`);
  const words = WORDS[lang];
  // The fixture opens a recording: back to the list.
  await page.getByRole("button", { name: words.library, exact: true }).last().click();
  await page.locator("button[data-row-id]").first().waitFor();
  // The recording in the room starts once the window has its design (a recording at the start holds it back).
  await page.evaluate(() => window.startInPerson());
  await page.locator(".el-shell__status").filter({ hasText: "1:40" }).waitFor();
  // Its name has its count: "Recordings, 1".
  const tab = page.getByRole("tab", { name: new RegExp(`^${words.tab}(,| |$)`) });
  await tab.waitFor();
  await tab.click();
  await page.getByText("Standup in the office").first().waitFor();
  await page.mouse.move(900, 700);
  await page.evaluate(() => document.fonts.ready);
  await page.waitForTimeout(400);
  const seen = await page.evaluate(() => ({
    status: document.querySelector(".el-shell__status")?.textContent ?? "",
    rows: [...document.querySelectorAll("[data-row-id]")].map((r) => r.getAttribute("data-row-id")),
  }));
  const status = strip(seen.status);
  if (!status.startsWith(words.status)) problems.push(`${name}: the status line says "${status}", not "${words.status} · 1:40"`);
  if (!status.includes("1:40")) problems.push(`${name}: the status line has no 1:40 ("${status}")`);
  const rows = [...new Set(seen.rows)];
  // The kind `other`: the recording in the room, and the fixture's imported file (r3).
  if (rows.join() !== "r12,r3") problems.push(`${name}: the Recordings tab lists ${rows.join(", ") || "nothing"}, not the recording in the room and the imported file`);
  console.log(`${name}: "${status}", rows ${rows.join(", ")}`);
  await page.screenshot({ path: join(out, `${name}.png`) });
  await page.close();
}

await browser.close();
await server.close();
if (problems.length) {
  console.error(problems.join("\n"));
  process.exit(1);
}
