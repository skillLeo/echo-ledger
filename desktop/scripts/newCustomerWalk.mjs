// The computer app as a new customer meets it, step by step: signing in, the setup guide, the empty app, permissions, recording, the
// Library, People & projects, the Assistant, settings, search and the small windows of a call. The real views in the screens fixture
// (scripts/screens/main.tsx) with invented people, in English and Urdu, light and dark, on a Mac and on Windows, in a normal and in the
// smallest window. (The call window itself: madadEveryScreen.mjs --pictures and madadNowShots.mjs.)
//   node scripts/newCustomerWalk.mjs <outdir> [--only=name,name*] [--langs=en,ur] [--looks=mac-light,win-dark,mac-dark-small,win-light-small]
//     [--built=<folder>]  the built page is kept there and used again, so several runs of one state build it once   [--jobs=4]
// Pictures: <step>_<look>_<lang>.png, and measures.json with, for each: page errors, a window that scrolls sideways, words cut off,
// buttons that lie on each other, and in Urdu the English that is still there.
import { build, preview } from "vite";
import { chromium, webkit } from "playwright";
import { existsSync } from "node:fs";
import { mkdir, mkdtemp, readFile, rm, writeFile } from "node:fs/promises";
import { tmpdir } from "node:os";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
if (!process.argv[2] || process.argv[2].startsWith("--")) throw new Error("give an output folder");
const out = resolve(process.argv[2]);
const arg = (name, dflt) => (process.argv.find((a) => a.startsWith(`--${name}=`))?.slice(name.length + 3) ?? dflt).split(",").filter(Boolean);
const only = arg("only", "");
const wanted = (name) => only.length === 0 || only.some((o) => (o.endsWith("*") ? name.startsWith(o.slice(0, -1)) : o === name));
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
await mkdir(out, { recursive: true });

const LOOKS = {
  "mac-light": { platform: "macos", theme: "light", width: 1280, height: 800 },
  "win-dark": { platform: "windows", theme: "dark", width: 1280, height: 800 },
  "mac-dark-small": { platform: "macos", theme: "dark", width: 860, height: 620 },
  "win-light-small": { platform: "windows", theme: "light", width: 860, height: 620 },
};
const ON = `${FLAGS},${LAUNCH_FLAGS},projects_v2,row_menu_v2,labels_v2,v21_win_titlebar,v21_zoom,call_rules,md_window,md_check,md_people,md_agreed,md_page,gt_captions,gt_doubt,v21_urdu`;
const catalogue = JSON.parse(await readFile(join(desktop, "src/i18n/ur.json"), "utf8"));
/** The words as this language has them. */
const words = (lang) => (text) => (lang === "ur" ? catalogue[text] ?? text : text);

const press = async (page, name, more = {}) => page.getByRole(more.role ?? "button", { name, exact: more.exact ?? true }).first().click({ timeout: more.timeout ?? 8000 });
const onRail = async (page, t, name) => {
  await page.locator('nav[data-nav="main"] button').first().waitFor();
  const item = page.locator('nav[data-nav="main"]').getByRole("button", { name: t(name) });
  if (await item.count()) return item.first().click();
  await page.getByTestId("rail-more").getByRole("button").first().click();
  await page.getByRole("menuitem", { name: t(name) }).first().click();
};
/** So many steps on in the setup guide: "Continue", and on its test page, where nothing was recorded, "Skip the test". */
const onward = (times) => async (page, t) => {
  for (let i = 0; i < times; i++) await page.getByRole("button", { name: t("Continue"), exact: true }).or(page.getByRole("button", { name: t("Skip the test"), exact: true })).first().click({ timeout: 8000 });
};
/**
 * The setup's sign-in page on a computer nobody has signed in on: after the welcome page and a Mac's permissions. The last button
 * of the row goes on. Without the setup around it the form is the page after "Skip setup": that is another page, so it says so.
 */
const toSignIn = async (page, t) => {
  for (let i = 0; i < 6 && !(await page.locator("form.sign-in").isVisible().catch(() => false)); i++) {
    await page.locator(".el-wizard__actions button").last().click({ timeout: 8000 });
  }
  await page.locator(".el-wizard form.sign-in").waitFor({ timeout: 8000 });
};
/** That sign-in page with this password sent. */
const typedPassword = (password) => async (page, t) => {
  await toSignIn(page, t);
  await page.getByRole("textbox").first().fill("omar@example.com");
  await press(page, t("Continue"));
  const field = page.locator("input[type=password]").first();
  await field.fill(password, { timeout: 8000 });
  await field.press("Enter");
  await page.waitForTimeout(400);
};
const settings = (group) => async (page, t) => {
  await page.locator(".settings-root, [data-v2=settings], .el-settings-page").first().waitFor();
  await page.waitForTimeout(400);
  if (!group) return;
  // In a narrow window the groups stand on the page itself.
  const beside = await page.getByTestId("nav-panel").isVisible().catch(() => false);
  const row = beside ? page.getByTestId("nav-panel").getByText(t(group), { exact: true }) : page.locator("[data-v2=settings]").getByRole("button", { name: t(group), exact: true });
  await row.first().click({ timeout: 5000 });
};
/** The panel's search over every setting: in a narrow window the title row's toggle opens it. */
const settingsSearch = async (page, t, text) => {
  await settings(null)(page, t);
  if (!(await page.getByTestId("nav-panel").isVisible().catch(() => false))) await page.evaluate(() => window.dispatchEvent(new Event("echoledger:show-panel")));
  await page.locator('[data-testid="nav-panel"] input').first().fill(text);
};
const place = (name) => async (page, t) => onRail(page, t, name);
/** Help stands at the foot of the rail, not among the places; in a low window it is in the account's menu. */
const help = async (page, t) => {
  const icon = page.getByRole("button", { name: t("Help"), exact: true });
  await page.locator('nav[data-nav="main"] button').first().waitFor();
  if (await icon.count()) return icon.first().click();
  await page.getByRole("button", { name: new RegExp(`^${t("Account")}`) }).first().click();
  await page.getByRole("menuitem", { name: t("Help") }).first().click();
};

const list = async (page, t) => {
  const back = page.locator("main .el-page__back, main").getByRole("button", { name: t("Library"), exact: true }).first();
  if (await back.count()) await back.click();
};
const rowMenu = async (page, t) => { await list(page, t); await page.locator("[data-recording-id], [data-row-id]").nth(1).click({ button: "right" }); };
const recordingTab = (name) => async (page, t) => page.locator("main").getByRole("tab", { name: t(name), exact: true }).first().click();

/** Opens the side panel when it is closed, as in a small window. */
const panel = async (page) => {
  if (await page.getByTestId("nav-panel").isVisible().catch(() => false)) return;
  await page.evaluate(() => window.dispatchEvent(new Event("echoledger:show-panel")));
};

/** A project's page with its menu open (its "More"), or one item of it picked. */
const projectMenu = async (page, t, name) => {
  await page.locator("main").getByRole("button", { name: /Acme Holdings/ }).first().click();
  await page.getByText(/Chicago|شکاگو/).first().waitFor({ timeout: 8000 });
  await page.locator("main").getByRole("button", { name: t("More"), exact: true }).first().click({ timeout: 8000 });
  if (name) await page.getByRole("menuitem", { name: t(name) }).first().click({ timeout: 8000 });
};

/** name, the fixture's address, what to do. `mac` / `win`: only there. */
const STEPS = [
  ["01-sign-in", "sign-in"],
  ["02-sign-in-code", "sign-in-code", async (page, t) => {
    await page.getByRole("textbox").first().fill("new@example.com");
    await press(page, t("Continue"));
  }],
  // A new customer's first start: nobody has signed in on this computer, so the setup signs in on a page of its own.
  ["02-first-start", "onboarding&signedout=1", null],
  ["02-first-sign-in", "onboarding&signedout=1", toSignIn],
  ["02-first-code", "onboarding&signedout=1", async (page, t) => {
    await toSignIn(page, t);
    await page.getByRole("textbox").first().fill("new@example.com");
    await press(page, t("Continue"));
    await page.locator("input[autocomplete=one-time-code]").first().waitFor({ timeout: 8000 });
  }],
  ["02-first-password", "onboarding&signedout=1", async (page, t) => {
    await toSignIn(page, t);
    await page.getByRole("textbox").first().fill("omar@example.com");
    await press(page, t("Continue"));
    await page.locator("input[type=password]").first().waitFor({ timeout: 8000 });
  }],
  ["02-first-wrong", "onboarding&signedout=1", typedPassword("wrong")],
  ["02-first-two-steps", "onboarding&signedout=1", typedPassword("right")],
  ["02-first-profile", "onboarding&signedout=1", async (page, t) => {
    await toSignIn(page, t);
    await page.getByRole("textbox").first().fill("new@example.com");
    await press(page, t("Continue"));
    const code = page.locator("input[autocomplete=one-time-code]").first();
    await code.fill("123456", { timeout: 8000 });
    await code.press("Enter");
    await page.locator("input[type=checkbox]").first().waitFor({ timeout: 8000 });
  }],
  ["02-first-advanced", "onboarding&signedout=1", async (page, t) => {
    await toSignIn(page, t);
    await page.locator(".sign-in-advanced > button").click({ timeout: 8000 });
  }],
  ["02-first-pair", "onboarding&signedout=1", async (page, t) => {
    await toSignIn(page, t);
    await page.getByRole("button", { name: t("Sign in with a code") }).first().click({ timeout: 8000 });
  }],
  ["03-setup-1", "onboarding", null],
  ["03-setup-2", "onboarding", onward(1)],
  ["03-setup-3", "onboarding", onward(2)],
  ["03-setup-4", "onboarding", onward(3)],
  // A Mac has a page for each of its three permissions, and so three pages more than Windows.
  ["03-setup-5", "onboarding", onward(4), "mac"],
  ["03-setup-6", "onboarding", onward(5), "mac"],
  ["03-setup-7", "onboarding", onward(6), "mac"],
  ["04-first-day", "library-empty&firstday=1&plan=pro&trial=5", async (page) => page.locator(".el-first-day").waitFor()],
  ["04-first-day-list", "library-empty&firstday=1&plan=pro&trial=5", async (page) => { await page.locator(".el-first-day__choice").first().click(); }],
  ["05-empty", "library-empty"],
  ["06-permission-lost", "library-lost-mac", async (page) => { await page.getByTestId("permission-loss").waitFor(); }, "mac"],
  ["06-permission-set-up", "library-lost-mac", async (page, t) => { await page.getByTestId("permission-loss").getByRole("button", { name: t("Set up") }).click(); }, "mac"],
  ["07-record", "record"],
  ["07-record-not-ready", "record-not-ready"],
  ["08-recording", "record-recording"],
  ["09-library", "library"],
  // The open recording's Back leads to the list; its tabs, its Share, its menus and a row's own menu.
  ["09-list", "library", async (page, t) => list(page, t)],
  ["09-list-menu", "library", async (page, t) => rowMenu(page, t)],
  ["09-rec-notes", "library", recordingTab("Call notes")],
  ["09-rec-details", "library", recordingTab("Details")],
  ["09-rec-share", "library", async (page, t) => page.locator("main").getByRole("button", { name: t("Share"), exact: true }).first().click()],
  ["09-rec-export", "library", async (page, t) => page.locator("main").getByRole("button", { name: t("Export"), exact: true }).first().click()],
  // The windows that open over a page: each one a new customer meets while the first recordings are looked through.
  ...["Send to WhatsApp…", "Speakers", "History", "Find", "Find and replace", "Edit text", "Review"].map((name) =>
    [`30-${name.toLowerCase().replace(/[^a-z]+/g, "-").replace(/-$/, "")}`, "library", async (page, t) => page.locator("main").getByRole("button", { name: t(name), exact: true }).first().click()]),
  ["30-more", "library", async (page, t) => page.locator("main").getByRole("button", { name: t("More copy options"), exact: true }).first().click({ timeout: 8000 })],
  // The button stands in the side panel, which is closed in a small window.
  ["31-new-project", "projects", async (page, t) => {
    await panel(page);
    await page.getByRole("button", { name: t("New project") }).first().click({ timeout: 8000 });
  }],
  ["31-move", "library", async (page, t) => { await rowMenu(page, t); await page.getByRole("menuitem", { name: t("Move to project") }).first().click(); }],
  ["31-labels", "library", async (page, t) => { await rowMenu(page, t); await page.getByRole("menuitem", { name: t("Labels") }).first().click(); }],
  ["31-rename", "library", async (page, t) => { await rowMenu(page, t); await page.getByRole("menuitem", { name: t("Rename…") }).first().click(); }],
  ["31-chosen", "library", async (page, t) => { await rowMenu(page, t); await page.getByRole("menuitem", { name: t("Select") }).first().click(); }],
  ["31-trash", "library", async (page, t) => { await rowMenu(page, t); await page.getByRole("menuitem", { name: t("Move to Trash") }).first().click(); }],
  // The windows that are still classic's, in the new design's clothes: a question, a project moved, a project deleted.
  // (`pagemenus`: on a Mac these menus are the system's own, which no picture can show, so the page draws them.)
  ["32-question", "library&bin=1&pagemenus=1", async (page, t) => {
    await list(page, t);
    await panel(page);
    await page.getByRole("button", { name: new RegExp(`^${t("Trash")}`) }).first().click({ timeout: 8000 });
    await page.getByText("Supplier call with Bilal").first().waitFor();
    await page.locator("main").click({ button: "right", position: { x: 300, y: 420 } });
    await page.getByRole("menuitem", { name: new RegExp(`^${t("Empty Trash")}`) }).first().click({ timeout: 8000 });
  }],
  ["32-project-menu", "projects", async (page, t) => projectMenu(page, t)],
  ["32-project-move", "projects", async (page, t) => projectMenu(page, t, "Move…")],
  ["32-project-share", "projects", async (page, t) => projectMenu(page, t, "Share link…")],
  ["32-project-delete", "projects", async (page, t) => projectMenu(page, t, "Delete project…")],
  ["15-help", "library", help],
  ["15-help-keys", "library", async (page, t) => { await help(page, t); await page.getByRole("tab", { name: t("Shortcuts") }).click(); }],
  ["10-people", "projects"],
  ["10-people-none", "projects&people=none"],
  ["10-project", "projects", async (page) => page.locator("main").getByRole("button", { name: /Acme Holdings/ }).first().click()],
  ["10-person", "projects", async (page) => { await page.locator("main").getByRole("button", { name: /James/ }).first().click(); }],
  ["11-assistant", "library&plan=pro&assistant=1", async (page, t) => onRail(page, t, "Call Assistant")],
  ["12-tools", "library", place("Tools")],
  ["13-ask", "library", place("Ask")],
  ["14-activity", "activity"],
  ["16-settings", "settings", settings(null)],
  ...["Recording", "Transcription & language", "Tools & overlays", "Privacy & data", "Storage", "Labels", "Notifications", "Appearance", "Account & plan", "Setup & health", "Shortcuts & start-up", "About & help"]
    .map((group, n) => [`17-settings-${String(n + 1).padStart(2, "0")}`, "settings", settings(group)]),
  ["18-settings-search", "settings", async (page, t) => settingsSearch(page, t, t("Microphone").slice(0, 5))],
  ["18-settings-search-none", "settings", async (page, t) => settingsSearch(page, t, "qqzz")],
  ["19-search", "library", async (page) => { await page.keyboard.press("Control+k"); await page.keyboard.press("Meta+k"); }],
  ["19-search-typed", "library", async (page, t, look) => {
    await page.keyboard.press(look.platform === "macos" ? "Meta+k" : "Control+k");
    await page.locator(".palette-input").fill("budget");
  }],
  ["19-search-none", "library", async (page, t, look) => {
    await page.keyboard.press(look.platform === "macos" ? "Meta+k" : "Control+k");
    await page.locator(".palette-input").fill("qqzz");
  }],
  ["20-plan-free", "settings&plan=free", settings("Account & plan")],
  ["21-small-windows", "controls", async (page) => { await page.locator("[data-testid=recording-pill-v2]").waitFor(); }],
  ["21-small-windows-nosound", "controls-nosound", async (page) => { await page.locator("[data-testid=recording-pill-v2]").waitFor(); }],
  ["21-record-question", "controls&mic=app", null],
];

/** Runs in the page: what stands there wrongly. */
function measure({ lang, known }) {
  const found = [];
  const root = document.documentElement;
  if (root.scrollWidth > root.clientWidth + 1) found.push(`the window scrolls sideways: ${root.scrollWidth} > ${root.clientWidth}`);
  const seen = (el) => { const b = el.getBoundingClientRect(); const s = getComputedStyle(el); return b.width > 1 && b.height > 1 && s.visibility !== "hidden" && Number(s.opacity) > 0.05 && b.bottom > 0 && b.top < innerHeight && b.right > 0 && b.left < innerWidth; };
  const says = (el) => (el.textContent ?? "").trim().replace(/\s+/g, " ").slice(0, 60);
  const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
  const parents = new Set();
  const english = new Set();
  for (let n = walker.nextNode(); n; n = walker.nextNode()) {
    const text = n.nodeValue.trim();
    const el = n.parentElement;
    if (!text || !el || el.closest("script, style, .el-visually-hidden, .sr-only, [aria-hidden=true]") || !seen(el)) continue;
    parents.add(el);
    if (lang === "ur" && (known[text] || (/[A-Za-z]{3,} [A-Za-z]{2,}/.test(text) && !/[؀-ۿ]/.test(text)))) english.add(`${known[text] ? "HAS URDU " : ""}"${text.slice(0, 90)}"`);
  }
  for (const el of parents) {
    const s = getComputedStyle(el);
    if (s.display === "inline") continue;
    if (el.scrollWidth > el.clientWidth + 1 && s.overflowX !== "visible") found.push(`${s.textOverflow === "ellipsis" ? "shortened …" : "CUT OFF"} "${says(el)}" ${el.clientWidth} of ${el.scrollWidth} (${String(el.className).slice(0, 50)})`);
    if (el.scrollHeight > el.clientHeight + 3 && s.overflowY === "hidden" && s.webkitLineClamp === "none") found.push(`CUT OFF below "${says(el)}" ${el.clientHeight} of ${el.scrollHeight} (${String(el.className).slice(0, 50)})`);
    const b = el.getBoundingClientRect();
    if (b.right > innerWidth + 1 || b.left < -1) found.push(`OUTSIDE the window "${says(el)}" (${String(el.className).slice(0, 50)})`);
  }
  // Only the part of a button that shows: what a scrolling box has cut off lies on nothing.
  const shown = (el) => {
    const b = el.getBoundingClientRect();
    const part = { left: b.left, top: b.top, right: b.right, bottom: b.bottom };
    for (let at = el.parentElement; at && at !== document.body; at = at.parentElement) {
      if (getComputedStyle(at).overflowY === "visible") continue;
      const c = at.getBoundingClientRect();
      part.top = Math.max(part.top, c.top);
      part.bottom = Math.min(part.bottom, c.bottom);
    }
    return part;
  };
  const buttons = [...document.querySelectorAll("button, [role=button], a[href]")].filter(seen).map((el) => [el, shown(el)]);
  for (let i = 0; i < buttons.length; i++) for (let j = i + 1; j < buttons.length; j++) {
    const [one, a] = buttons[i], [two, b] = buttons[j];
    if (one.contains(two) || two.contains(one)) continue;
    if (Math.min(a.right, b.right) - Math.max(a.left, b.left) > 2 && Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top) > 2) {
      const top = document.elementFromPoint((Math.max(a.left, b.left) + Math.min(a.right, b.right)) / 2, (Math.max(a.top, b.top) + Math.min(a.bottom, b.bottom)) / 2);
      if (top && (one.contains(top) || two.contains(top))) found.push(`on each other: "${says(one) || one.getAttribute("aria-label")}" and "${says(two) || two.getAttribute("aria-label")}"`);
    }
  }
  for (const text of english) found.push(`ENGLISH ${text}`);
  return found;
}

// Built once and for development: only then the address may name the flags.
process.env.NODE_ENV = "development";
const PAGE = "scripts/screens/index.html";
const [kept] = arg("built", "");
const built = kept ?? (await mkdtemp(join(tmpdir(), "customer-walk-")));
if (!existsSync(join(built, PAGE))) await build({ root: desktop, base: "./", mode: "development", logLevel: "error", build: { outDir: built, emptyOutDir: true, minify: false, target: "es2022", reportCompressedSize: false, rollupOptions: { input: join(desktop, PAGE) } } });
const server = await preview({ root: desktop, base: "/", logLevel: "error", build: { outDir: built }, preview: { port: 5271, strictPort: false } });
const base = server.resolvedUrls.local[0];
const table = [];
const known = Object.fromEntries(Object.entries(catalogue).filter(([en, ur]) => en !== ur && !en.includes(":") && /[a-z]{3}/.test(en)).map(([en]) => [en, true]));

async function shot(browser, name, screen, act, lookName, look, lang) {
  const page = await browser.newPage({ viewport: { width: look.width, height: look.height }, colorScheme: look.theme, reducedMotion: "reduce", deviceScaleFactor: look.platform === "macos" ? 2 : 1.5 });
  const wrong = [];
  page.on("pageerror", (e) => wrong.push(`error: ${e.message}`));
  const mac = look.platform === "macos";
  await page.addInitScript((is) => Object.defineProperty(Navigator.prototype, "platform", { get: () => is, configurable: true }), mac ? "MacIntel" : "Win32");
  // Before the sign-in the app follows the language it had, or the computer's.
  if (lang === "ur" && /^sign-in|&signedout=1/.test(screen)) await page.addInitScript(() => {
    localStorage.setItem("echoledger-language", JSON.stringify({ on: true, account: null }));
    Object.defineProperty(Navigator.prototype, "languages", { get: () => ["ur"], configurable: true });
    Object.defineProperty(Navigator.prototype, "language", { get: () => "ur", configurable: true });
  });
  try {
    const at = screen.replace(/^onboarding/, mac ? "onboarding-mac" : "onboarding-windows");
    await page.goto(`${base}${PAGE}?screen=${at}&theme=${look.theme}&uiflags=${ON}&platform=${look.platform}&server=new&keep=1&storage=normal${mac ? "&lights=1&computer=macos" : "&wintitle=1"}${lang === "ur" ? "&lang=ur&applang=ur" : ""}`);
    await page.waitForSelector("#root > *", { timeout: 60_000 });
    await page.waitForTimeout(900);
    if (act) await act(page, words(lang), look);
    // Away from every button, also from the window's own.
    await page.mouse.move(look.width - 2, look.height - 2);
    await page.evaluate(() => document.fonts.ready);
    await page.waitForTimeout(600);
    wrong.push(...await page.evaluate(measure, { lang, known }));
  } catch (e) {
    wrong.push(`STOPPED: ${e.message.split("\n").slice(0, 3).join(" ")}`);
  }
  await page.screenshot({ path: join(out, `${name}_${lookName}_${lang}.png`) }).catch(() => undefined);
  await page.close();
  table.push({ name, look: lookName, lang, wrong });
}

const browsers = {};
try {
  const looks = arg("looks", Object.keys(LOOKS).join(","));
  const all = STEPS.filter(([name]) => wanted(name)).flatMap(([name, screen, act, where]) => looks.filter((l) => !where || l.startsWith(where)).flatMap((l) => arg("langs", "en,ur").map((lang) => [name, screen, act, l, LOOKS[l], lang])));
  // The Mac's engine for a Mac's window, Windows' for Windows'.
  browsers.mac = await webkit.launch();
  browsers.win = await chromium.launch();
  const next = async () => { for (let one = all.shift(); one; one = all.shift()) await shot(browsers[one[3].slice(0, 3)], ...one); };
  await Promise.all(Array.from({ length: Number(arg("jobs", "4")[0]) }, next));
} finally {
  await Promise.all(Object.values(browsers).map((b) => b.close()));
  await server.close();
  if (!kept) await rm(built, { recursive: true, force: true });
}
table.sort((a, b) => `${a.name}${a.look}${a.lang}`.localeCompare(`${b.name}${b.look}${b.lang}`));
await writeFile(join(out, "measures.json"), JSON.stringify(table, null, 1));
const stopped = table.filter(({ wrong }) => wrong.some((w) => /^(STOPPED|error)/.test(w)));
for (const { name, look, lang, wrong } of stopped) console.log(`${name} ${look} ${lang}: ${wrong.filter((w) => /^(STOPPED|error)/.test(w)).join(" · ").slice(0, 300)}`);
console.log(`${table.length} pictures, ${stopped.length} stopped`);
