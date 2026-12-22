// The desktop v2 accessibility pass: axe-core on every gallery and app-path screen in light and dark, a check that every
// control has a name, and keyboard-only walks of the top five tasks (record, find a recording, transcribe, delete with
// Undo, change a setting) in the app's fixture mode as people will see it (cases.mjs appAtLaunch: every v2 flag and the
// launch's). Prints a JSON report.
//   node src/v2/gallery/a11y.mjs --out=DIR [--only=axe|keys] [--screens=a-home,a-set-*]
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir, writeFile } from "node:fs/promises";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { appAtLaunch } from "./cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..", "..", "..");
const arg = (name) => process.argv.find((a) => a.startsWith(`--${name}=`))?.split("=")[1];
const out = resolve(arg("out") ?? join(desktop, "..", "docs", "v2", "bugbash", "desktop-a11y"));
const only = arg("only");
/** Some screens only, by name ("a-set-*": every name with that start). */
const screens = arg("screens")?.split(",");
const wanted = (name) => !screens || screens.some((s) => name === s || (s.endsWith("*") && name.startsWith(s.slice(0, -1))));
const axePath = join(desktop, "node_modules", "axe-core", "axe.min.js");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";

const app = appAtLaunch;
const rail = (page) => page.locator('nav[data-nav="main"]');
/** A rail place by its id (NavRail's data-place), whatever the launch calls it: "live" is Tools, "coach" Call Assistant. */
const place = (id) => async (page) => {
  await rail(page).locator(`[data-place="${id}"]`).first().click();
  await page.waitForTimeout(1200);
};
/** A command by its words in the palette (Ctrl+K): Home is no longer a rail place (REC-04) but the palette's "Home". */
const palette = (words) => async (page) => {
  await page.keyboard.press("Control+K");
  await page.waitForTimeout(400);
  await page.keyboard.type(words);
  await page.waitForTimeout(400);
  await page.keyboard.press("Enter");
  await page.waitForTimeout(1200);
};
const steps = (...all) => async (page) => {
  for (const step of all) await step(page);
};
const click = (name, wait = 900) => async (page) => {
  await page.getByRole("button", { name, exact: true }).first().click();
  await page.waitForTimeout(wait);
};
const tab = (name, wait = 800) => async (page) => {
  await page.getByRole("tab", { name, exact: true }).first().click();
  await page.waitForTimeout(wait);
};
const project = click("Acme Holdings", 1200);
/** The Library's first recording (its row, by the recording it opens). */
const firstRecording = steps(place("library"), async (page) => {
  await page.locator("button[data-row-id]").first().click();
  await page.waitForTimeout(1200);
});
const northwind = steps(place("library"), click("Weekly sync with Northwind", 1500));
/**
 * Settings is two levels: a group from the panel's list, whose page holds its pages as sections. `section` scrolls one
 * into view; `open` opens a row's own page (Replacements, Call sites) by its name.
 */
const settings = (group, { section, open } = {}) => async (page) => {
  await page.locator(".el-panel").getByRole("button", { name: group, exact: true }).first().click();
  await page.getByRole("heading", { name: group, exact: true }).first().waitFor();
  await page.waitForTimeout(900);
  if (section) await page.getByRole("heading", { name: section, exact: true }).first().scrollIntoViewIfNeeded();
  if (open) await click(open)(page);
};
const help = click("Help", 1200);
const guides = steps(help, tab("Guides"));

/** [name, path, steps] */
const SCREENS = [
  ["g-library", "?v2gallery&screen=library&lang=en"],
  ["g-library-ur", "?v2gallery&screen=library&lang=ur"],
  ["g-recording", "?v2gallery&screen=recording&lang=en"],
  ["g-settings", "?v2gallery&screen=settings&lang=en"],
  ["g-library-loading", "?v2gallery&screen=library&state=loading&lang=en"],
  ["g-library-error", "?v2gallery&screen=library&state=error&lang=en"],
  ["g-recording-empty", "?v2gallery&screen=recording&state=empty&lang=en"],
  ["g-assist", "?v2gallery&screen=assist&lang=en"],
  ["g-plan-ur", "?v2gallery&screen=plan&lang=ur"],
  ["g-kit", "?v2gallery&screen=kit&lang=en"],
  ["g-kit-ur", "?v2gallery&screen=kit&lang=ur"],
  ["a-library", app("library"), place("library")],
  ["a-recording", app("library"), firstRecording],
  ["a-recording-screens", app("library"), northwind],
  ["a-screen-viewer", app("library"), steps(northwind, async (page) => { await page.getByRole("region", { name: /screens?$/ }).getByRole("button").first().click(); await page.waitForTimeout(800); })],
  ["a-trash", app("library"), click("Trash", 1200)],
  ["a-home", app("library"), palette("Home")],
  // The launch's names: Live is Tools; a prep starts from Call Assistant's page's choices (Get ready).
  ["a-live", app("library"), place("live")],
  ["a-live-translate", app("library"), steps(place("live"), click("Live Translate", 800))],
  ["a-live-translate-ended", `${app("library")}&translate=ended`, steps(place("live"), click("Live Translate", 800))],
  ["a-prep", app("library"), steps(place("coach"), async (page) => { await page.locator('.el-hub-choice[data-kind="client"]').click(); await page.waitForTimeout(800); })],
  ["a-ask", app("library"), place("ask")],
  ["a-project", app("project"), project],
  ["a-project-memory", app("project"), steps(project, tab("Memory & instructions"))],
  ["a-settings", app("settings")],
  ["a-setup", app("settings-mac"), settings("Setup & health")],
  ["a-help", app("settings"), help],
  ["a-help-guide", app("settings"), steps(guides, click("After a call", 800))],
  ["a-whats-new", app("settings"), steps(help, tab("What's new"))],
  ["a-contact", app("settings"), steps(help, tab("Contact support", 500))],
  ["a-set-voice", app("settings"), settings("Recording", { section: "Voice notes & dictation" })],
  ["a-set-replacements", app("settings"), settings("Recording", { open: "Replacements" })],
  ["a-set-history", app("settings"), settings("Recording", { open: "Recent dictations" })],
  ["a-set-captions", app("settings"), settings("Tools & overlays", { section: "Captions" })],
  ["a-set-caption-style", app("settings"), settings("Tools & overlays", { open: "Style" })],
  ["a-set-calls", app("settings"), settings("Recording", { section: "Calls & meetings" })],
  ["a-set-call-sites", app("settings"), settings("Recording", { open: "Call sites" })],
  ["a-set-language", app("settings"), settings("Transcription & language", { section: "Language" })],
  ["a-set-words", app("settings"), settings("Transcription & language", { section: "Custom words" })],
  ["a-set-key", `${app("settings")}&plan=free`, settings("Transcription & language", { section: "Transcription key" })],
  ["a-set-privacy", app("settings"), settings("Privacy & data")],
  ["a-set-consent", app("settings"), settings("Privacy & data", { open: "Recording consent" })],
  ["a-set-delete", app("settings"), settings("Privacy & data", { open: "Delete my account" })],
  ["a-set-lock", app("settings"), settings("Privacy & data", { section: "App lock" })],
  ["a-set-pin", app("settings"), settings("Privacy & data", { open: "PIN" })],
  ["a-set-security", app("settings"), settings("Account & plan", { section: "Sign-in & security" })],
  ["a-set-activity", app("settings"), settings("Account & plan", { open: "Sign-in activity" })],
  ["a-set-share", app("settings"), settings("Tools & overlays", { section: "Screen-share privacy" })],
  ["a-set-share-mac", app("settings-mac"), settings("Tools & overlays", { section: "Screen-share privacy" })],
  ["a-set-share-check", app("settings-mac"), settings("Tools & overlays", { open: "Check screen-share privacy" })],
  ["a-set-notifications", app("settings"), settings("Notifications")],
  ["a-set-mic", app("settings"), settings("Recording", { section: "Microphone & audio" })],
  ["a-set-mic-mac", app("settings-mac"), settings("Recording", { section: "Microphone & audio" })],
  ["a-set-screen", `${app("settings")}&plan=pro`, settings("Recording", { section: "Screen moments" })],
  ["a-set-excluded", `${app("settings")}&plan=pro`, settings("Recording", { open: "Never capture these apps" })],
  ["a-set-storage", `${app("settings")}&plan=pro`, settings("Storage")],
  ["a-set-appearance", app("settings"), settings("Appearance")],
  ["a-set-shortcuts", app("settings"), settings("Shortcuts & start-up", { section: "Keyboard shortcuts" })],
  ["a-set-shortcuts-mac", app("settings-mac"), settings("Shortcuts & start-up", { open: "Change Dictation" })],
  ["a-set-profile", app("settings"), settings("Account & plan", { section: "Profile" })],
  ["a-set-plan-free", `${app("settings")}&plan=free`, steps(settings("Account & plan", { section: "Plan & usage" }), async (page) => { await page.getByRole("button", { name: /^See every feature/ }).first().click(); await page.waitForTimeout(500); })],
  ["a-set-plan-pro", `${app("settings")}&plan=pro`, settings("Account & plan", { section: "Plan & usage" })],
  ["a-set-plan-request", `${app("settings")}&plan=free&request=awaiting_payment`, settings("Account & plan", { section: "Plan & usage" })],
  ["a-set-plan-near", `${app("settings")}&plan=pro&near=1`, settings("Account & plan", { section: "Plan & usage" })],
  ["a-set-devices", app("settings"), settings("Account & plan", { section: "Devices" })],
  ["a-set-about", app("settings"), settings("About & help", { section: "About" })],
  ["a-set-technical", app("settings"), settings("About & help", { open: "Technical details" })],
  ["a-set-mac-check", app("settings-mac"), steps(guides, async (page) => { await page.getByRole("button", { name: /^Mac check/ }).first().click(); await page.waitForTimeout(900); })],
  ["a-set-mac-check-report", app("settings-mac-check"), steps(guides, async (page) => { await page.getByRole("button", { name: /^Mac check/ }).first().click(); await page.waitForTimeout(900); })],
  // The controls canvas is taller than the window (the pill below its fold, where nothing scrolls): opened by its keys.
  ["a-controls", app("controls"), async (page) => { await page.getByRole("button", { name: /Show the controls/ }).press("Enter"); await page.waitForTimeout(400); }],
];

/** Runs in the page: controls without a name the screen reader could read, inside the v2 screens. */
function unnamedControls() {
  const roles = "button, a[href], input:not([type=hidden]), select, textarea, [role=button], [role=switch], [role=combobox], [role=tab], [role=menuitem], [role=option], [role=radio], [role=checkbox], [role=slider]";
  const found = [];
  for (const el of document.querySelectorAll(`.el-root ${roles.split(", ").join(", .el-root ")}`)) {
    const r = el.getBoundingClientRect();
    if (r.width === 0 && r.height === 0) continue;
    const labelledby = (el.getAttribute("aria-labelledby") ?? "").split(/\s+/).filter(Boolean).map((id) => document.getElementById(id)?.textContent ?? "").join(" ");
    const labels = el.labels ? [...el.labels].map((l) => l.textContent).join(" ") : "";
    const name = (el.getAttribute("aria-label") || labelledby || labels || el.textContent || el.getAttribute("title") || el.getAttribute("placeholder") || "").trim();
    if (!name) found.push(`${el.tagName.toLowerCase()}.${[...el.classList].slice(0, 2).join(".")}`);
  }
  return found;
}

const server = await createServer({ root: desktop, configFile: join(desktop, "vite.config.ts"), server: { port: 1460, strictPort: false }, logLevel: "error" });
await server.listen();
const base = server.resolvedUrls.local[0];
await mkdir(out, { recursive: true });
const browser = await chromium.launch();
const report = { axe: [], keys: [] };

async function open(path, theme = "light") {
  const page = await browser.newPage({ viewport: { width: 1280, height: 800 }, colorScheme: theme, reducedMotion: "reduce" });
  await page.goto(`${base}${path}&theme=${theme}`);
  await page.waitForTimeout(path.includes("v2gallery") ? 700 : 2200);
  return page;
}

try {
  if (only !== "keys") {
    for (const [name, path, step] of SCREENS.filter(([n]) => wanted(n))) for (const theme of ["light", "dark"]) {
      const page = await open(path, theme);
      try {
        if (step) await step(page);
      } catch (e) {
        report.axe.push({ name, theme, error: `step failed: ${String(e.message).split("\n")[0]}` });
        await page.close();
        continue;
      }
      await page.addScriptTag({ path: axePath });
      // The controls canvas also shows today's caption overlay (not v2): only the v2 pill and after-call card are checked
      // there; the overlay's own findings are listed apart (classic).
      const context = name === "a-controls" ? { include: [["[data-testid=recording-pill-v2]"], [".el-aftercall-stack"]] } : null;
      const result = await page.evaluate(async (ctx) => {
        // eslint-disable-next-line no-undef
        const r = await axe.run(ctx ?? document, { runOnly: { type: "tag", values: ["wcag2a", "wcag2aa", "wcag21a", "wcag21aa", "wcag22aa", "best-practice"] } });
        return r.violations.map((v) => ({
          id: v.id, impact: v.impact, help: v.help,
          nodes: v.nodes.map((n) => ({ target: n.target.join(" "), v2: !!document.querySelector(n.target.join(" "))?.closest(".el-root:not(.el-embedded), .el-embedded"), summary: n.failureSummary?.split("\n").slice(0, 2).join(" ") })),
        }));
      }, context);
      if (name === "a-controls") {
        const classic = await page.evaluate(async () => {
          // eslint-disable-next-line no-undef
          const r = await axe.run({ include: [[".overlay-root"], [".overlay-body"]] }, { runOnly: { type: "tag", values: ["wcag2aa"] } });
          return r.violations.map((v) => `${v.id} (${v.impact}): ${v.nodes.map((n) => n.target.join(" ")).join(", ")}`);
        }).catch(() => []);
        report.classic = [...(report.classic ?? []), ...classic.map((c) => `${theme}: ${c}`)];
      }
      const unnamed = await page.evaluate(unnamedControls);
      report.axe.push({ name, theme, violations: result, unnamed });
      await page.close();
    }
  }

  if (only !== "axe") {
    // Keyboard only: Tab (Shift+Tab) to a control by its name, then Enter or Space; every focus stop must show its ring.
    const tabTo = async (page, test, limit = 80) => {
      for (let i = 1; i <= limit; i++) {
        await page.keyboard.press("Tab");
        const hit = await page.evaluate((src) => {
          const el = document.activeElement;
          if (!el || el === document.body) return null;
          const by = (el.getAttribute("aria-labelledby") ?? "").split(/\s+/).filter(Boolean).map((id) => document.getElementById(id)?.textContent ?? "").join(" ");
          const name = (el.getAttribute("aria-label") || by || el.textContent || "").trim();
          // The ring is on the control (an outline or a spread shadow), on the field around an input (.el-input and the
          // title row's search draw it for theirs), or on a rail item's icon.
          const spreadOnly = (shadow) => shadow !== "none" && shadow.split(/,(?![^(]*\))/).some((one) => {
            const [x, y, blur, spread] = one.replace(/rgba?\([^)]*\)/g, "").trim().split(/\s+/).map(parseFloat);
            return x === 0 && y === 0 && blur === 0 && spread > 0;
          });
          const ringOn = (node) => {
            const style = getComputedStyle(node);
            return (style.outlineStyle !== "none" && parseFloat(style.outlineWidth) > 0) || spreadOnly(style.boxShadow);
          };
          const ring = [el, el.closest(".el-input, .el-titlerow__search"), el.querySelector(":scope > .el-rail__icon, :scope .el-rail__icon")].some((n) => n && ringOn(n));
          return new RegExp(src).test(name) ? { name, ring, presses: 0 } : null;
        }, test.source);
        if (hit) return { ...hit, presses: i };
      }
      throw new Error(`no focus stop matched ${test} in ${limit} presses`);
    };
    const calls = (page) => page.evaluate(() => window.__calls ?? []);
    const spy = (page) => page.evaluate(() => {
      const internals = window.__TAURI_INTERNALS__;
      const orig = internals.invoke.bind(internals);
      window.__calls = [];
      internals.invoke = (cmd, args, opts) => { window.__calls.push(cmd); return orig(cmd, args, opts); };
    });
    const walk = async (name, path, steps) => {
      const page = await open(path);
      await spy(page);
      const log = [];
      try {
        await steps(page, async (re, key = "Enter") => {
          const stop = await tabTo(page, re);
          log.push(`${stop.presses} × Tab → "${stop.name}"${stop.ring ? "" : " (NO FOCUS RING)"}${key ? `, ${key}` : ""}`);
          if (key) await page.keyboard.press(key);
          await page.waitForTimeout(500);
          return stop;
        }, log);
        report.keys.push({ name, ok: true, log, calls: await calls(page) });
      } catch (e) {
        report.keys.push({ name, ok: false, log, error: String(e.message).split("\n")[0], calls: await calls(page) });
      }
      await page.screenshot({ path: join(out, `keys-${name}.png`) });
      await page.close();
    };

    /** The focused control's name, as the walks read it. */
    const named = (page) => page.evaluate(() => {
      const el = document.activeElement;
      const by = (el?.getAttribute("aria-labelledby") ?? "").split(/\s+/).filter(Boolean).map((id) => document.getElementById(id)?.textContent ?? "").join(" ");
      return (el?.getAttribute("aria-label") || by || el?.textContent?.trim()) ?? el?.tagName;
    });
    /** Opens a recording from the Library's list, then its Recording actions menu, and chooses Delete (its last item). */
    const deleteFromRecording = async (page, go, log) => {
      await go(/^Library$/);
      await go(/^Weekly sync with Northwind$/);
      await page.waitForTimeout(1200);
      await go(/^Recording actions$/);
      await page.keyboard.press("End");
      const item = await named(page);
      if (!/^Delete/.test(item)) throw new Error(`End in Recording actions is on "${item}", not Delete`);
      log.push(`End → "${item}", Enter`);
      await page.keyboard.press("Enter");
      await page.waitForTimeout(500);
      if (!(await calls(page)).includes("delete_session")) throw new Error("delete_session was not sent");
    };

    // The rail's Record opens its menu on Record now (the Home page is the palette's at launch, no longer a rail place).
    await walk("record", app("library"), async (page, go, log) => {
      // The rail is one Tab stop (its current place); Home moves to its first item, Record.
      await go(/^Library$/, null);
      await page.keyboard.press("Home");
      if ((await named(page)) !== "Record") throw new Error(`Home in the rail is on "${await named(page)}", not Record`);
      log.push('Home → "Record", Enter');
      await page.keyboard.press("Enter");
      await page.waitForTimeout(500);
      const item = await named(page);
      if (!/^Record now/.test(item)) throw new Error(`Record's menu opened on "${item}", not Record now`);
      log.push(`its menu on "${item}", Enter`);
      await page.keyboard.press("Enter");
      await page.waitForTimeout(500);
      if (!(await calls(page)).includes("record_now")) throw new Error("record_now was not sent");
      log.push("record_now sent");
    });
    await walk("find", app("library"), async (page, go, log) => {
      await go(/^Library$/);
      await go(/^Search recordings$/, null);
      await page.keyboard.type("Contract");
      await page.waitForTimeout(300);
      await go(/^Contract review$/);
      await page.waitForTimeout(1200);
      const h1 = await page.locator("[data-v2=library] h1").first().textContent();
      if (h1 !== "Contract review") throw new Error(`opened "${h1}"`);
      log.push(`search, the row, Enter → "${h1}"`);
    });
    // A call whose transcription failed waits in Needs you; its page offers Try again.
    await walk("transcribe", app("library"), async (page, go, log) => {
      await go(/^Library$/);
      await go(/^Needs you/);
      await go(/^\+92 300 1234567$/);
      await page.waitForTimeout(1200);
      log.push(`opened "${await page.locator("[data-v2=library] h1").first().textContent()}"`);
      await go(/^(Transcribe|Try again)$/);
      if (!(await calls(page)).includes("session_retranscribe")) throw new Error("session_retranscribe was not sent");
      log.push("session_retranscribe sent");
    });
    await walk("delete-undo", app("library"), async (page, go, log) => {
      await deleteFromRecording(page, go, log);
      await go(/^Undo$/);
      if (!(await calls(page)).includes("session_restore")) throw new Error("session_restore was not sent");
      await page.waitForTimeout(600);
      const focused = await named(page);
      if (focused !== "Weekly sync with Northwind") throw new Error(`after Undo the focus was on ${focused}`);
      log.push(`focus back on "${focused}"`);
      log.push("delete_session, then Undo → session_restore");
    });
    await walk("undo-keys", app("library"), async (page, go, log) => {
      await deleteFromRecording(page, go, log);
      await page.waitForTimeout(400);
      const from = await named(page);
      await page.keyboard.press("F6");
      if ((await named(page)) !== "Undo") throw new Error(`F6 put focus on ${await named(page)}`);
      log.push(`F6 from "${from}" → "Undo"`);
      await page.keyboard.press("F6");
      if ((await named(page)) !== from) throw new Error(`F6 again put focus on ${await named(page)}`);
      log.push(`F6 again → back on "${from}"`);
      await page.keyboard.press("ControlOrMeta+z");
      await page.waitForTimeout(600);
      if (!(await calls(page)).includes("session_restore")) throw new Error("Cmd/Ctrl+Z didn't send session_restore");
      log.push(`Cmd/Ctrl+Z → session_restore; focus stays on "${await named(page)}"`);
    });
    await walk("setting", app("settings"), async (page, go, log) => {
      await go(/^Search settings$/, null);
      await page.keyboard.type("live captions");
      await page.waitForTimeout(400);
      await go(/^Live captions while recording$/);
      await page.waitForTimeout(800);
      const sw = await go(/^Live captions while recording$/, "Space");
      if (!(await calls(page)).includes("update_settings")) throw new Error(`update_settings was not sent (focus on "${sw.name}")`);
      log.push("update_settings sent");
    });
  }
} finally {
  await browser.close();
  await server.close();
}
await writeFile(join(out, `report${only ? `-${only}` : ""}.json`), `${JSON.stringify(report, null, 1)}\n`);
const serious = report.axe.flatMap((r) => (r.violations ?? []).filter((v) => v.impact === "serious" || v.impact === "critical").map((v) => `${r.name}/${r.theme}: ${v.id} (${v.impact}) ×${v.nodes.length}`));
const other = report.axe.flatMap((r) => (r.violations ?? []).filter((v) => v.impact !== "serious" && v.impact !== "critical").map((v) => `${r.name}/${r.theme}: ${v.id} (${v.impact}) ×${v.nodes.length}`));
console.log(`axe: ${report.axe.length} pages, ${serious.length} serious or critical, ${other.length} moderate or minor`);
serious.forEach((s) => console.log("  !", s));
other.forEach((s) => console.log("  ·", s));
for (const r of report.axe) if (r.error) console.log("  step:", r.name, r.theme, r.error);
for (const r of report.axe) if (r.unnamed?.length) console.log("  unnamed:", r.name, r.theme, r.unnamed.join(", "));
for (const c of report.classic ?? []) console.log("  classic overlay:", c);
for (const k of report.keys) console.log(`keys ${k.name}: ${k.ok ? "ok" : `FAILED (${k.error})`}\n    ${k.log.join("\n    ")}`);
