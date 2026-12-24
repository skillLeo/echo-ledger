// The free trial offer for a new account from the app (2.0.0-bt, plan.trial_offer): the Library's line with Start your
// free trial, and the profile card in Settings with the button beside Upgrade. English and Urdu, light and dark, on a
// Mac, at the main window's default size (945 × 719), in the screens fixture, window only, into
// docs/design/screens/desktop/app-trial/<screen>-<lang>-<theme>.png.
// The fixture's own plan gets the offer as the server would send it (its entitlements answer, wrapped here).
// The run fails when the offer's line or its button doesn't show, or the line is cut.
//   node scripts/trialOffer.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = join(desktop, "..", "docs", "design", "screens", "desktop", "app-trial");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
/** [picture, fixture screen, the part with the offer]: the fixture's home is the Library with its top. */
const SCREENS = [["library", "home", ".el-trial-line"], ["settings", "settings", ".el-profile"]];

/** Wraps the fixture's IPC mock as it is installed: its entitlements answer carries the offer, on the Free plan. */
function withOffer() {
  const internals = {};
  let invoke;
  Object.defineProperty(internals, "invoke", {
    configurable: true,
    get: () => invoke,
    set: (fn) => {
      invoke = async (cmd, args, options) => {
        const answer = await fn(cmd, args, options);
        if (cmd !== "entitlements_get" || !answer?.plan) return answer;
        return { ...answer, plan: { ...answer.plan, key: "free", name: "Free", trial: null, trial_offer: { url: "https://ledger.example.com/app/trial", days: 7, plan: "pro" } } };
      };
    },
  });
  Object.defineProperty(window, "__TAURI_INTERNALS__", { configurable: true, writable: true, value: internals });
}

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5296, strictPort: false, fs: { allow: [join(desktop, "..")] } } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];

try {
  for (const [screenName, fixture, part] of SCREENS) {
    for (const lang of ["en", "ur"]) {
      for (const theme of ["light", "dark"]) {
        const name = `${screenName}-${lang}-${theme}`;
        const page = await browser.newPage({ viewport: { width: 945, height: 719 }, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
        page.setDefaultTimeout(60_000);
        await page.addInitScript(() => Object.defineProperty(Navigator.prototype, "platform", { get: () => "MacIntel", configurable: true }));
        await page.addInitScript(withOffer);
        const urdu = lang === "ur" ? ",v21_urdu&applang=ur&lang=ur" : "";
        await page.goto(`${base}scripts/screens/index.html?screen=${fixture}&theme=${theme}&uiflags=${FLAGS},${LAUNCH_FLAGS}${urdu}&plan=free&platform=macos&lights=1&computer=macos`);
        if (lang === "ur") await page.waitForFunction(() => document.documentElement.dir === "rtl", null, { timeout: 30_000 }).catch(() => undefined);
        try {
          await page.locator(part).first().waitFor();
          await page.waitForTimeout(800);
          const seen = await page.evaluate((sel) => {
            const box = document.querySelector(sel);
            const line = box?.querySelector("[data-testid=trial-offer-line], [data-testid=trial-offer]");
            const button = [...(box?.querySelectorAll("button") ?? [])].find((b) => /free trial|مفت آزمائش/.test(b.textContent ?? ""));
            return { line: line?.textContent ?? null, button: !!button, cut: !!line && (line.scrollWidth > line.clientWidth + 1 || line.scrollHeight > line.clientHeight + 1) };
          }, part);
          if (!seen.line) problems.push(`${name}: no offer line`);
          if (!seen.button) problems.push(`${name}: no Start your free trial`);
          if (seen.cut) problems.push(`${name}: the offer's line is cut`);
          await page.mouse.move(0, 0);
          await page.screenshot({ path: join(out, `${name}.png`) });
          console.log(`${name}: ${seen.line}`);
        } catch (e) {
          problems.push(`${name}: ${String(e.message).split("\n")[0]}`);
        }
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
