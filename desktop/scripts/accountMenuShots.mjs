// UX-18: the avatar's menu open at the rail's foot, with a photo, without one (Add photo, the initials) and with one
// that cannot be read (the initials, Edit profile), in English and Urdu, light and dark; and the avatar's tooltip on
// the rail. The screens fixture (v2, Free), saved under docs/design/screens/desktop/ux-18/:
//   menu-<photo|nophoto|broken>-<en|ur>-<theme>.png (a 1280 px window)
//   menu-nophoto-<en|ur>-<theme>-1024.png (the smallest window the plan names)
//   rail-tip-<en|ur>-<theme>.png
// The run fails when the menu is not whole (outside the window, or an item's words cut or covered), when its first
// item is not the one its photo calls for, or when Sign out is not last.
//   node scripts/accountMenuShots.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = join(desktop, "..", "docs", "design", "screens", "desktop", "ux-18");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5248, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];

const FIRST = { en: { photo: "Edit profile", nophoto: "Add photo", broken: "Edit profile" }, ur: { photo: "پروفائل میں ترمیم کریں", nophoto: "تصویر لگائیں", broken: "پروفائل میں ترمیم کریں" } };
const LAST = { en: "Sign out", ur: "سائن آؤٹ" };

/** The open menu: whole, its first and last items, and whether its header shows a picture. */
function measure() {
  const menu = [...document.querySelectorAll("[role=menu]")].pop();
  if (!menu) return { problems: ["no menu open"] };
  const m = menu.getBoundingClientRect();
  const out = [];
  if (m.left < 0 || m.top < 0 || m.right > innerWidth || m.bottom > innerHeight) out.push(`outside the window: ${[m.left, m.top, m.right, m.bottom].map(Math.round)}`);
  for (const label of menu.querySelectorAll(".el-menu__label")) {
    const r = label.getBoundingClientRect();
    if (label.scrollWidth > label.clientWidth + 1 || r.left < m.left - 0.5 || r.right > m.right + 0.5) out.push(`cut: "${label.textContent}"`);
    const hit = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2);
    if (hit && !menu.contains(hit)) out.push(`covered: "${label.textContent}"`);
  }
  const items = [...menu.querySelectorAll("[role=menuitem], [role=menuitemradio]")].map((i) => i.querySelector(".el-menu__label")?.textContent ?? i.textContent);
  const head = menu.closest("[role=dialog], .el-menu, body").querySelector(".el-account-head") ?? document.querySelector(".el-account-head");
  return { problems: out, first: items[0], last: items[items.length - 1], picture: !!head?.querySelector("img") };
}

const runs = [];
for (const lang of ["en", "ur"]) {
  for (const theme of ["light", "dark"]) {
    for (const photo of ["photo", "nophoto", "broken"]) runs.push({ lang, theme, photo, width: 1280 });
  }
}
for (const lang of ["en", "ur"]) {
  for (const theme of ["light", "dark"]) runs.push({ lang, theme, photo: "nophoto", width: 1024 });
}

try {
  for (const { lang, theme, photo, width } of runs) {
    const page = await browser.newPage({ viewport: { width, height: 800 }, colorScheme: theme, reducedMotion: "reduce" });
    page.on("pageerror", (e) => problems.push(`${photo}-${lang}-${theme}: ${e.message}`));
    const urdu = lang === "ur" ? ",v21_urdu&applang=ur" : "";
    const photoParam = photo === "photo" ? "&photo=1" : photo === "broken" ? "&photo=broken" : "";
    await page.goto(`${base}scripts/screens/index.html?screen=library&plan=free&theme=${theme}&uiflags=${FLAGS},${LAUNCH_FLAGS}${urdu}${photoParam}`);
    const avatar = page.locator(".el-rail__avatar");
    await avatar.waitFor({ timeout: 60_000 });
    if (lang === "ur") await page.waitForFunction(() => document.documentElement.dir === "rtl");
    // The photo read (or not), so the rail and the header show what they will.
    await page.waitForTimeout(600);
    if (photo === "nophoto" && width === 1280) {
      // The rail's own tooltip, once per language and theme.
      await avatar.hover();
      await page.waitForSelector("[role=tooltip]", { timeout: 5_000 }).catch(() => problems.push(`rail-tip-${lang}-${theme}: no tooltip`));
      await page.waitForTimeout(300);
      const box = await avatar.boundingBox();
      const x = lang === "ur" ? Math.max(0, box.x - 300) : 0;
      await page.screenshot({ path: join(out, `rail-tip-${lang}-${theme}.png`), clip: { x, y: Math.max(0, box.y - 140), width: 360, height: 220 } });
      await page.mouse.move(640, 400);
      await page.waitForTimeout(200);
    }
    await avatar.click();
    await page.getByRole("menu").last().waitFor();
    await page.evaluate(() => document.fonts.ready);
    await page.waitForTimeout(400);
    const m = await page.evaluate(measure);
    const name = `menu-${photo}-${lang}-${theme}${width === 1280 ? "" : `-${width}`}`;
    await page.screenshot({ path: join(out, `${name}.png`) });
    console.log(`${name}: first "${m.first}", last "${m.last}", picture ${m.picture}${m.problems.length ? `, ${m.problems.join("; ")}` : ""}`);
    problems.push(...m.problems.map((p) => `${name}: ${p}`));
    if (m.first !== FIRST[lang][photo]) problems.push(`${name}: first item "${m.first}", not "${FIRST[lang][photo]}"`);
    if (m.last !== LAST[lang]) problems.push(`${name}: last item "${m.last}", not "${LAST[lang]}"`);
    if (m.picture !== (photo === "photo")) problems.push(`${name}: the header ${m.picture ? "shows" : "does not show"} a picture`);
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
