// V23-22: the Assistant page (ca_prep_v2, ca_tiers) in the main window, in the screens fixture with &assistant=1: the
// page with How it works, the page during a Zoom call, a new Job interview (its boxes, the name, when, the answer
// language and the tiers), the interview prep filled in (typed text, a CV, a voice note), a voice note recording,
// a Client or boss meeting, Practice, Coming up (an armed prep, a scheduled one and two drafts) and its Delete question, "Here's what I understood" (top and end), a quick question answered by voice (the
// recording bar in its field's place), and Call Assistant's rows on the Change plan sheet. At 1280 × 800, 1024 × 700 and 800 × 600, English and Urdu, light and dark, window only, into
// docs/design/screens/desktop/assistant-hub/<lang>-<theme>-<width>-<scene>.png (or the folder given). The run fails when
// a scene doesn't show, the page runs wider than the window, the three choices are not the same size, an Urdu window
// isn't right to left, or a banned word shows.
//   node scripts/assistantHub.mjs [out-dir]        (ONLY=hub,understood takes those scenes; LANGS=ur, SIZES=1280)
// CA_FLAGS_ON=1: with every Call Assistant flag on, into docs/design/screens/desktop/ca-flags-on/assistant.
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS, caFlags, caFlagsFolder } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.argv[2] ? resolve(process.argv[2]) : join(desktop, "..", "docs", "design", "screens", "desktop", caFlagsFolder("assistant") ?? "assistant-hub");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";
const ALL_SIZES = [{ width: 1280, height: 800 }, { width: 1024, height: 700 }, { width: 800, height: 600 }];
const SIZES = process.env.SIZES ? ALL_SIZES.filter((s) => process.env.SIZES.split(",").includes(String(s.width))) : ALL_SIZES;
const LANGS = process.env.LANGS ? process.env.LANGS.split(",") : ["en", "ur"];
const ONLY = process.env.ONLY ? process.env.ONLY.split(",") : null;
const wanted = (scene) => !ONLY || ONLY.includes(scene);
const BANNED = /undetectable|stealth|invisible to|cheat|bypass/i;
const WORDS = {
  en: { rail: "Assistant", interview: "Job interview", client: "Client or boss meeting", practice: "Practice", back: "Call Assistant", int: "Frontend developer", meeting: "Kestrel Foods weekly", coming: "Coming up", draft: "Landlord about the deposit", kind: "Ayesha Khan CV.pdf" },
  ur: { rail: "اسسٹنٹ", interview: "نوکری کا انٹرویو", client: "کلائنٹ یا باس سے میٹنگ", practice: "مشق", back: "کال اسسٹنٹ", int: "Frontend developer", meeting: "Kestrel Foods weekly", coming: "آنے والے", draft: "Landlord about the deposit", kind: "Ayesha Khan CV.pdf" },
};

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5287, strictPort: false, fs: { allow: [join(desktop, "..")] } } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];

async function open(size, theme, lang, query) {
  const page = await browser.newPage({ viewport: size, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
  page.setDefaultTimeout(60_000);
  await page.addInitScript(() => Object.defineProperty(Navigator.prototype, "platform", { get: () => "MacIntel", configurable: true }));
  const urdu = lang === "ur" ? ",v21_urdu&applang=ur&lang=ur" : "";
  await page.goto(`${base}scripts/screens/index.html?${query}&assistant=1&theme=${theme}&uiflags=${FLAGS},${caFlags(LAUNCH_FLAGS)}${urdu}&platform=macos&lights=1&computer=macos`);
  if (lang === "ur") await page.waitForFunction(() => document.documentElement.dir === "rtl", null, { timeout: 30_000 }).catch(() => undefined);
  return page;
}

try {
  for (const lang of LANGS) {
    const w = WORDS[lang];
    for (const theme of ["light", "dark"]) {
      for (const size of SIZES) {
        const label = (scene) => `${lang}-${theme}-${size.width}-${scene}`;
        const settle = async () => {
          const flyout = page.locator('[data-testid="nav-panel"].el-panel--flyout');
          if (await flyout.count()) await page.keyboard.press("Escape");
          await page.mouse.move(0, 0);
          await page.evaluate(() => document.fonts.ready);
          await page.waitForTimeout(600);
        };
        const check = async (scene, must) => {
          const found = await page.locator(must).count();
          if (!found) problems.push(`${label(scene)}: ${must} didn't show`);
          const facts = await page.evaluate(() => {
            const pageEl = document.querySelector('[data-v2^="assistant"]');
            const box = pageEl?.getBoundingClientRect();
            const wide = pageEl ? [...pageEl.querySelectorAll("*")].filter((el) => {
              const r = el.getBoundingClientRect();
              return r.width > 0 && box && (r.right > box.right + 1.5 || r.left < box.left - 1.5) && !el.closest("details:not([open])") && !el.closest(".el-page__back") && !el.closest(".el-scrim");
            }).slice(0, 3).map((el) => el.className || el.tagName) : [];
            const tiles = [...document.querySelectorAll(".el-hub-choice")].map((el) => { const r = el.getBoundingClientRect(); return `${Math.round(r.width)}x${Math.round(r.height)}`; });
            return { wide, tiles, text: document.body.innerText, dir: document.documentElement.dir || "ltr", scroll: document.documentElement.scrollWidth - document.documentElement.clientWidth };
          });
          if (facts.wide.length) problems.push(`${label(scene)}: wider than the page: ${facts.wide.join(", ")}`);
          if (facts.scroll > 1) problems.push(`${label(scene)}: the window scrolls sideways`);
          if (facts.tiles.length && new Set(facts.tiles).size !== 1) problems.push(`${label(scene)}: the choices differ in size ${facts.tiles.join(" ")}`);
          if (BANNED.test(facts.text)) problems.push(`${label(scene)}: a banned word shows`);
          if (lang === "ur" && facts.dir !== "rtl") problems.push(`${label(scene)}: not right to left`);
        };
        const shot = async (scene, must) => {
          await settle();
          await check(scene, must);
          await page.screenshot({ path: join(out, `${label(scene)}.png`) });
        };
        const toHub = async () => {
          const back = page.locator(".el-prep .el-page__back");
          if (await back.count()) await back.first().click();
          await page.locator('[data-v2="assistant"]').waitFor();
        };
        /**
         * The page's own scroller (scrollIntoView would move the window's title bar too) puts a block's top edge 16 px under
         * its top; when the page ends before that, the nearest edge above it that fits (a block before it, or one it is
         * in), so a picture never starts in the middle of a line.
         */
        const toEdge = (locator) => locator.evaluate((el) => {
          let s = el.parentElement;
          while (s && s.scrollHeight <= s.clientHeight + 1) s = s.parentElement;
          if (!s) return;
          const max = s.scrollHeight - s.clientHeight;
          const top = (node) => node.getBoundingClientRect().top - s.getBoundingClientRect().top + s.scrollTop - 16;
          const edges = [];
          for (let n = el; n && n !== s; n = n.parentElement) {
            edges.push(top(n));
            for (let p = n.previousElementSibling; p; p = p.previousElementSibling) edges.push(top(p));
          }
          s.scrollTop = Math.max(0, edges.filter((e) => e <= max + 0.5).sort((a, b) => b - a)[0] ?? 0);
        });
        const scroll = (where) => page.evaluate((to) => {
          const el = document.querySelector('[data-v2^="assistant"]');
          let s = el;
          while (s && s.scrollHeight <= s.clientHeight + 1) s = s.parentElement;
          if (s) s.scrollTop = to === "end" ? s.scrollHeight : 0;
          else window.scrollTo(0, to === "end" ? document.body.scrollHeight : 0);
        }, where);

        let page = await open(size, theme, lang, "screen=library&plan=pro");
        const rail = page.locator('nav[data-nav="main"]');
        await rail.waitFor();
        await page.waitForTimeout(800);
        await rail.locator(".el-rail__item", { hasText: w.rail }).first().click();
        await page.locator('[data-v2="assistant"]').waitFor();
        if (wanted("hub")) await shot("hub", ".el-hub-choices");
        if (wanted("coming-up") || wanted("delete")) {
          const coming = page.locator(`section.el-group[aria-label="${w.coming}"]`);
          await coming.locator(".el-row").first().waitFor();
          await toEdge(coming);
          // Armed first, then the soonest scheduled, then the drafts by their last change; the empty draft isn't listed.
          const titles = await coming.locator(".el-row").evaluateAll((rows) => rows.map((r) => r.textContent ?? ""));
          const order = [w.int, w.meeting, w.draft, w.kind].map((x) => titles.findIndex((t) => t.includes(x)));
          if (order.some((i, n) => i !== n) || titles.length !== 4) problems.push(`${label("coming-up")}: rows ${JSON.stringify(titles)}`);
          if (wanted("coming-up")) await shot("coming-up", `section.el-group[aria-label="${w.coming}"] .el-row`);
          if (wanted("delete")) {
            await coming.locator(".el-row", { hasText: w.draft }).locator("button[aria-label]").last().click();
            await page.locator('[role="alertdialog"]').waitFor();
            await shot("delete", '[role="alertdialog"]');
            await page.keyboard.press("Escape");
            await page.locator('[role="alertdialog"]').waitFor({ state: "detached" });
          }
          await scroll("top");
        }

        if (wanted("interview-new")) {
          await page.locator(".el-hub-choice", { hasText: w.interview }).click();
          await page.locator('[data-v2="assistant-prep"][data-kind="interview"]').waitFor();
          await scroll("top");
          await shot("interview-new", ".el-box");
          await scroll("end");
          await shot("interview-new-end", ".el-prep__actions");
          await toHub();
        }
        if (wanted("interview") || wanted("voice-note")) {
          await page.locator(".el-row", { hasText: w.int }).first().click();
          await page.locator('[data-v2="assistant-prep"][data-kind="interview"]').waitFor();
          await page.locator(".el-bubble").first().waitFor();
          await scroll("top");
          if (wanted("interview")) await shot("interview", ".el-bubble");
          if (wanted("voice-note")) {
            await page.locator('[data-prep-box="cv"] button[aria-label="' + (lang === "ur" ? "وائس نوٹ" : "Voice note") + '"]').first().click();
            await page.locator(".el-box__input--recording").waitFor();
            await page.waitForTimeout(3600);
            await shot("voice-note", ".el-box__input--recording");
            await page.locator(".el-box__input--recording button").first().click();
          }
          await toHub();
        }
        if (wanted("client")) {
          await page.locator(".el-hub-choice", { hasText: w.client }).click();
          await page.locator('[data-v2="assistant-prep"][data-kind="client"]').waitFor();
          await scroll("top");
          await shot("client", ".el-box");
          await toHub();
        }
        if (wanted("practice")) {
          await page.locator(".el-hub-choice", { hasText: w.practice }).click();
          await page.locator('[data-v2="assistant-prep"][data-kind="practice"]').waitFor();
          await scroll("top");
          await shot("practice", ".el-box");
          await toHub();
        }
        if (wanted("understood")) {
          await page.locator(".el-row", { hasText: w.meeting }).first().click();
          await page.locator('[data-testid="understood"]').waitFor();
          await scroll("top");
          await shot("understood", '[data-testid="understood"]');
          await scroll("end");
          await shot("understood-end", ".el-understood__go");
          await toHub();
        }
        await page.close();

        // The quick questions' mic shows only on a server that reads a spoken answer without keeping a voice note.
        if (wanted("quick-voice")) {
          page = await open(size, theme, lang, "screen=library&plan=pro&voicewords=1");
          await page.locator('nav[data-nav="main"]').waitFor();
          await page.waitForTimeout(800);
          await page.locator('nav[data-nav="main"] .el-rail__item', { hasText: w.rail }).first().click();
          await page.locator(".el-row", { hasText: w.meeting }).first().click();
          await page.locator('[data-testid="understood"]').waitFor();
          await page.locator(".el-understood__quick .el-understood__quick-input button").first().click();
          await page.locator(".el-understood__quick .el-box__input--recording").waitFor();
          await page.waitForTimeout(2600);
          await toEdge(page.locator(".el-understood__card", { has: page.locator(".el-understood__quick") }).first());
          await shot("quick-voice", ".el-understood__quick .el-box__input--recording");
          await page.close();
        }
        // The server can't hear spoken words now (503): the microphone goes, and that question says to type.
        if (wanted("quick-voice-off")) {
          page = await open(size, theme, lang, "screen=library&plan=pro&voicewords=off");
          await page.locator('nav[data-nav="main"]').waitFor();
          await page.waitForTimeout(800);
          await page.locator('nav[data-nav="main"] .el-rail__item', { hasText: w.rail }).first().click();
          await page.locator(".el-row", { hasText: w.meeting }).first().click();
          await page.locator('[data-testid="understood"]').waitFor();
          await page.locator(".el-understood__quick .el-understood__quick-input button").first().click();
          await page.locator(".el-understood__quick .el-box__input--recording button").last().click();
          await page.locator('.el-understood__quick [role="status"]').waitFor();
          await page.evaluate(() => document.activeElement instanceof HTMLElement && document.activeElement.blur());
          await page.evaluate(() => document.querySelector(".el-understood__quick")?.scrollIntoView({ block: "center" }));
          await page.waitForTimeout(400);
          await shot("quick-voice-off", ".el-understood__quick");
          await page.close();
        }
        if (wanted("on-call")) {
          page = await open(size, theme, lang, "screen=library&plan=pro&rec=1");
          await page.locator('nav[data-nav="main"]').waitFor();
          await page.waitForTimeout(2500);
          await page.locator('nav[data-nav="main"] .el-rail__item', { hasText: w.rail }).first().click();
          await page.locator(".el-hub-now:not(.el-hub-check)").waitFor();
          await shot("on-call", ".el-hub-now:not(.el-hub-check)");
          await page.close();
        }
        if (wanted("plan-rows")) {
          page = await open(size, theme, lang, "screen=settings&plan=business&plandown=1");
          await page.locator("[data-v2=settings]").first().waitFor();
          await page.waitForTimeout(1000);
          await page.evaluate(() => window.dispatchEvent(new CustomEvent("echoledger:open-settings-section", { detail: "plan" })));
          await page.waitForTimeout(1500);
          await page.locator("#plans-below [data-testid=plan-pro] button").first().click();
          await page.locator('[data-testid="change-plan-assistant"]').waitFor();
          // The section's heading whole at the top of the scrolled list, clear of the title's hairline and its fade.
          await page.evaluate(() => {
            const section = document.querySelector('[data-testid="change-plan-assistant"]');
            const body = section?.closest(".el-dialog__body");
            if (!section || !body) return;
            body.scrollTop = Math.max(0, section.getBoundingClientRect().top - body.getBoundingClientRect().top + body.scrollTop - 24);
          });
          await page.mouse.move(0, 0);
          await page.waitForTimeout(700);
          await page.evaluate(() => document.fonts.ready);
          const heading = await page.evaluate(() => {
            const head = document.querySelector('[data-testid="change-plan-assistant"] h3')?.getBoundingClientRect();
            const body = document.querySelector(".el-dialog__body")?.getBoundingClientRect();
            return head && body ? head.top >= body.top + 16 && head.bottom <= body.bottom : false;
          });
          if (!heading) problems.push(`${label("plan-rows")}: the section's heading isn't whole in view`);
          const rows = await page.locator('[data-testid="change-plan-assistant"] .el-change-row').count();
          if (rows < 2) problems.push(`${label("plan-rows")}: ${rows} rows`);
          if (lang === "ur" && (await page.evaluate(() => document.documentElement.dir)) !== "rtl") problems.push(`${label("plan-rows")}: not right to left`);
          await page.screenshot({ path: join(out, `${label("plan-rows")}.png`) });
          await page.close();
        }
        console.log(`${label("")}done`);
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
console.log(`Pictures in ${out}`);
