// The whole-UI sweep of the desktop's v2 screens (FIX-09): every app screen of cases.mjs in windows 1024 and 1280 px
// wide, light and dark, English and Urdu, at 100 % and at the largest zoom (200 %: the page that much narrower, drawn
// twice as big, as the web view draws it). Each page is photographed (the page only, never the screen) and checked: the
// bug bash's checks (as checks.mjs) and the sweep's (sweepChecks.mjs: text over text, English on an Urdu page, Urdu set left
// to right, where Tab goes). Dark is pictured at 1280 and 100 %, and 1024 and 200 %, where the colours are what changes.
// In Urdu each case's steps find their controls by the Urdu of their English names (the catalogue).
//   node src/v2/gallery/sweep.mjs --out=DIR [--case=a-library,s-*] [--langs=en,ur] [--looks=1280-100-light] [--focus=0] [--pages=3]
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir, readFile, writeFile } from "node:fs/promises";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { appAtLaunch, CASES, closePanel, FLAGS, LAUNCH_FLAGS } from "./cases.mjs";
import { focusWalk, layoutAudit, sweepAudit } from "./sweepChecks.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..", "..", "..");
const arg = (name) => process.argv.find((a) => a.startsWith(`--${name}=`))?.split("=")[1];
const out = resolve(arg("out") ?? "sweep");
const onlyCases = arg("case")?.split(",");
const LANGS = (arg("langs") ?? "en,ur").split(",");
const withFocus = arg("focus") !== "0";
const PAGES = Number(arg("pages") ?? 3);
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";

/** [width, zoom %, theme]: every width and zoom in light; dark where its colours are what changes. */
const ALL_LOOKS = [[1280, 100, "light"], [1280, 200, "light"], [1024, 100, "light"], [1024, 200, "light"], [1280, 100, "dark"], [1024, 200, "dark"]];
// --looks=1280-100-light,1024-200-dark: a part of them (a second pass over a few screens).
const LOOKS = arg("looks") ? arg("looks").split(",").map((l) => l.split("-")).map(([w, z, t]) => [Number(w), Number(z), t]) : ALL_LOOKS;
const HEIGHT = 800;
/** Words that are people's, never the app's: titles, transcripts, names, snippets. */
const PEOPLE = [".el-transcript", ".el-segment", ".el-row__title", ".el-row__snippet", ".el-row__sub", ".el-page__title", ".el-recording__title",
  ".el-avatar", "[data-people]", ".el-memory", ".el-note", "[contenteditable]", "input", "textarea"];

const ur = JSON.parse(await readFile(join(desktop, "src", "i18n", "ur.json"), "utf8"));
// Settings is two levels: each page's level above (settingsRegistry.ts), opened first when a step names the page.
const ROOT_OF = Object.fromEntries([...(await readFile(join(desktop, "src", "lib", "settingsRegistry.ts"), "utf8"))
  .matchAll(/title: "([^"]+)", page: null, root: "([^"]+)", kind: "page"/g)].map((m) => [m[1], m[2]]));
// The catalogue's English that has Urdu of its own (not a brand or a number kept as it is).
const KEYS = Object.entries(ur).filter(([en, u]) => /[A-Za-z]{2}/.test(en) && u.trim() !== en.trim() && !/:[a-z_]+/i.test(en)).map(([en]) => en);

// In Urdu a step's English names are looked up in Urdu (getByRole("button", { name: "Trash" }) finds ردی).
const urduPages = new WeakSet();
const urduOf = (owner, name) => {
  const page = typeof owner.page === "function" ? owner.page() : owner;
  return urduPages.has(page) && typeof name === "string" && ur[name] ? ur[name] : name;
};
function speakUrdu(proto) {
  for (const method of ["getByRole", "getByLabel", "getByText", "getByPlaceholder", "getByTitle"]) {
    const plain = proto[method];
    if (!plain || plain.__swept) continue;
    const wrapped = function (first, options) {
      if (method === "getByRole") return plain.call(this, first, options?.name !== undefined ? { ...options, name: urduOf(this, options.name) } : options);
      return plain.call(this, urduOf(this, first), options);
    };
    wrapped.__swept = true;
    proto[method] = wrapped;
  }
}

const server = await createServer({ root: desktop, configFile: join(desktop, "vite.config.ts"), server: { port: 1460, strictPort: false }, logLevel: "error" });
await server.listen();
const base = server.resolvedUrls.local[0];
await mkdir(out, { recursive: true });
const browser = await chromium.launch();
const report = [];
/** One picture: a case in a language and a look. */
async function shoot([name, path, step], lang, [width, zoom, theme]) {
  const scale = zoom / 100;
  const page = await browser.newPage({ viewport: { width: Math.round(width / scale), height: Math.round(HEIGHT / scale) }, deviceScaleFactor: scale, colorScheme: theme, reducedMotion: "reduce" });
  page.setDefaultTimeout(15_000);
  speakUrdu(Object.getPrototypeOf(page));
  speakUrdu(Object.getPrototypeOf(page.locator("body")));
  if (lang === "ur") urduPages.add(page);
  const errors = [];
  page.on("pageerror", (e) => errors.push(e.message));
  try {
    const url = lang === "ur" ? `${base}${path.replace(`uiflags=${FLAGS},${LAUNCH_FLAGS}`, `uiflags=${FLAGS},${LAUNCH_FLAGS},v21_urdu`)}&applang=ur` : `${base}${path}`;
    await page.goto(`${url}&theme=${theme}`);
    await page.waitForTimeout(2200);
    // The sample Library reopens its last recording, and a narrow window folds the panel away: when a step can't find
    // what it needs, it goes back to the Library and opens the panel, tries again, then closes the panel it opened.
    const back = page.locator(".el-shell__main .el-page__back").first();
    const toggle = page.locator(".el-root").getByRole("button", { name: lang === "ur" ? /پینل دکھائیں/ : /^Show the .* panel$/ }).first();
    const flyoutClose = page.locator(".el-panel--flyout").getByRole("button", { name: lang === "ur" ? ur["Close panel"] : "Close panel" }).first();
    // The fixture's "settings" and "project" screens open the Library in the new shell: go to the place by the rail first
    // (only the rail's own buttons, never the page's).
    const place = name.startsWith("s-") ? null : /screen=settings/.test(path) ? "Settings" : /screen=(project|client)/.test(path) ? "Projects" : null;
    if (place) {
      await page.locator(".el-rail").getByRole("button", { name: lang === "ur" ? ur[place] : place, exact: true }).first().click({ timeout: 5000 }).catch(() => undefined);
      await page.waitForTimeout(1000);
    }
    let failure = null;
    if (step) {
      // The settings page a step goes to first, and its level above.
      const named = String(step).match(/name: "([^"]+)"/)?.[1];
      const root = named && ROOT_OF[named] ? page.locator(".el-root").getByRole("button", { name: lang === "ur" ? ur[ROOT_OF[named]] ?? ROOT_OF[named] : ROOT_OF[named], exact: true }).first() : null;
      for (const before of [null, ...(root ? [root] : []), back, toggle, "both"]) {
        try {
          if (before === "both") {
            if (await back.count()) await back.click({ timeout: 3000 });
            await page.waitForTimeout(600);
            if (await toggle.count()) await toggle.click({ timeout: 3000 });
          } else if (before) {
            if (!(await before.count())) continue;
            await before.click({ timeout: 3000 });
          }
          await page.waitForTimeout(500);
          try {
            await step(page, lang);
          } catch (e) {
            // Opened through its level above, the settings page is on screen (its name is a heading there, not a row).
            const heading = before === root && named ? page.locator(".el-shell__main").getByText(lang === "ur" ? ur[named] ?? named : named, { exact: true }).first() : null;
            if (!heading || !(await heading.isVisible())) throw e;
          }
          failure = null;
          break;
        } catch (e) {
          failure = e;
        }
      }
      // A panel opened over the page for the step is closed again (the page is what is pictured).
      if ((await flyoutClose.count()) && !(await page.locator("[aria-modal=true], [role=menu]").count())) {
        await flyoutClose.click({ timeout: 3000 }).catch(() => undefined);
      }
    }
    if (failure) errors.push(`step failed: ${String(failure.message).split("\n")[0]}`);
    await page.waitForTimeout(300);
    const file = `${name}-${lang}-${theme}-w${width}-z${zoom}.png`;
    await page.screenshot({ path: join(out, file) });
    const issues = [
      // The bug bash's checks (checks.mjs), with controls laid over a neighbour on purpose left out.
      ...(await page.evaluate(layoutAudit, { scope: ".el-root", layers: [".el-panel--flyout"], ignore: [".el-visually-hidden", ".el-row__hit", ".el-rec__hit"], notCut: [".el-progress", ".el-dialog", ".el-sheet", ".el-shell__main", ".g-app", ".el-shell"] })),
      ...(await page.evaluate(sweepAudit, { scope: ".el-root", layers: [".el-panel--flyout"], keys: lang === "ur" ? KEYS : [], skip: PEOPLE })),
      ...(withFocus && theme === "light" && zoom === 100 && !errors.length ? await focusWalk(page, 25) : []),
      ...errors.map((e) => `script error: ${e}`),
    ];
    report.push({ file, name, lang, theme, width, zoom, issues });
  } finally {
    await page.close();
  }
}
// Settings is two levels: each group's page holds all its pages as sections, so the sweep opens every group (the panel's
// list) and checks it at the top, the middle and the end of its scroll.
// The launch's names (appAtLaunch): Live & overlays is Tools & overlays, as the side bar's Tools. Storage is a group of
// its own, after Privacy & data.
const GROUPS = ["Recording", "Transcription & language", "Tools & overlays", "Privacy & data", "Storage", "Notifications", "Appearance",
  "Account & plan", "Setup & health", "Shortcuts & start-up", "About & help"];
const settingsCases = GROUPS.flatMap((group) => ["top", "middle", "end"].map((at) => [`s-${group.toLowerCase().replace(/[^a-z]+/g, "-")}-${at}`,
  `${appAtLaunch("settings")}&plan=pro`, async (page, lang) => {
    await page.locator(".el-rail").getByRole("button", { name: lang === "ur" ? ur.Settings : "Settings", exact: true }).first().click();
    await page.waitForTimeout(900);
    const word = (en) => (lang === "ur" ? ur[en] ?? en : en);
    const inPanel = page.locator(".el-panel").getByRole("button", { name: word(group), exact: true }).first();
    if (!(await inPanel.isVisible().catch(() => false))) {
      // A narrow window folds the panel away: the page's own "Show groups" opens it.
      const groups = page.locator(".el-shell__main").getByRole("button", { name: word("Show groups"), exact: true }).first();
      if (await groups.count()) await groups.click();
      await page.waitForTimeout(500);
    }
    await page.getByRole("button", { name: word(group), exact: true }).first().click();
    await page.waitForTimeout(900);
    const close = page.locator(".el-panel--flyout").getByRole("button", { name: lang === "ur" ? ur["Close panel"] : "Close panel" }).first();
    if (await close.count()) await close.click();
    await page.locator(".el-shell__main").evaluate((main, at) => {
      const scroller = [main, ...main.querySelectorAll("*")].find((el) => el.scrollHeight > el.clientHeight + 4 && ["auto", "scroll"].includes(getComputedStyle(el).overflowY)) ?? main;
      scroller.scrollTop = at === "top" ? 0 : at === "middle" ? (scroller.scrollHeight - scroller.clientHeight) / 2 : scroller.scrollHeight;
    }, at);
    await page.waitForTimeout(400);
  }]));
// The palette's steps with its words in the page's language: Home is no longer a rail item (REC-04) but the palette's
// "Home" (go.recordPage). A narrow window's panel, opened by the rail's first click, is closed before and after.
const palette = (words) => async (page, lang) => {
  await closePanel(page);
  await page.keyboard.press("Control+K");
  await page.waitForTimeout(400);
  await page.keyboard.type(lang === "ur" ? ur[words] ?? words : words);
  await page.waitForTimeout(400);
  await page.keyboard.press("Enter");
  await page.waitForTimeout(1200);
  await closePanel(page);
};
const helpTab = (tab) => async (page, lang) => {
  await palette("Help")(page, lang);
  await page.getByRole("tab", { name: lang === "ur" ? ur[tab] ?? tab : tab, exact: true }).click();
  await page.waitForTimeout(800);
};
const REPLACED = {
  // Help is in the rail only when there is room (else in its ⋯ More): the palette opens it at every width.
  "a-help": palette("Help"),
  "a-whats-new": helpTab("What's new"),
  "a-contact": helpTab("Contact support"),
  "a-home": palette("Home"),
};
const tasks = [];
for (const [name, kind, path, , own] of [...CASES, ...settingsCases.map(([n, p, st]) => [n, "app", p, null, st])]) {
  const step = REPLACED[name] ?? own;
  if (kind !== "app" || (onlyCases && !onlyCases.some((c) => name === c || (c.endsWith("*") && name.startsWith(c.slice(0, -1)))))) continue;
  // The floating windows (the recording controls, the after-call card, the captions: screen=controls) never zoom; only
  // the main window does (main.tsx). They are checked at 100 % only.
  const zooms = !/[?&]screen=controls/.test(path);
  for (const lang of LANGS) for (const look of LOOKS) if (zooms || look[1] === 100) tasks.push([[name, path, step], lang, look]);
}
try {
  let next = 0;
  await Promise.all(Array.from({ length: PAGES }, async () => {
    while (next < tasks.length) {
      const task = tasks[next++];
      try {
        await shoot(...task);
      } catch (e) {
        report.push({ file: null, name: task[0][0], lang: task[1], look: task[2], issues: [`could not open: ${String(e.message).split("\n")[0]}`] });
      }
      if (report.length % 20 === 0) await writeFile(join(out, "report.json"), JSON.stringify(report, null, 1));
    }
  }));
} finally {
  await browser.close();
  await server.close();
}
await writeFile(join(out, "report.json"), JSON.stringify(report, null, 1));
const bad = report.filter((r) => r.issues.length);
console.log(`${report.length} pages, ${bad.length} with findings`);
