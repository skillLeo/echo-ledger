// From the file to the finished recording (DS-11): every state of the way in the Library, in the screens fixture with
// &uploads=way: waiting, uploading (one, two, twelve and 120 files, and the long list opened), its time left, checked by
// the server, without internet, kept here for a full storage, stopped, transcribed, improved, ready, at the plan's limit,
// and with very long names in three scripts. In English and in Urdu (right to left), light and dark, on a Mac at 1100 ×
// 760, and the narrowest window. Each picture is docs/design/screens/desktop/on-the-way/<state>-<lang>-<theme>.png. Then
// one file is followed from its upload to its place in its day, frame by frame.
// The run fails when a row's words or its actions run off it, when a file stands twice, when Cancel doesn't come with the
// pointer and with the keyboard, or isn't there on a touch screen, or when a file's row is gone for one frame, leaves its
// place before it is ready, or jumps on its way to its day.
//   node scripts/onTheWay.mjs            (ONLY=two,paused takes those states only; OUT=<folder> writes there)
import { createServer } from "vite";
import { chromium, webkit } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.env.OUT ?? join(desktop, "..", "docs", "design", "screens", "desktop", "on-the-way");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";

// One clock for every picture, so the sample's "today" is always the same morning.
const NOW = new Date(2027, 0, 1, 10, 32);
const ago = (minutes) => new Date(NOW.getTime() - minutes * 60_000).toISOString();
const file = (id, title, state = "queued", progress = null, more = {}) => ({
  id, sourceApp: "voice_note", title, startedAt: ago(1), durationMs: 0, state, lastError: null, attempts: 0, imported: true, progress, heldFor: null, ...more,
});
const call = (id, title, state, more = {}) => file(id, title, state, null, { imported: false, sourceApp: "zoom", durationMs: 2_820_000, ...more });
const recording = (id, title, more = {}) => ({
  id, deleted: false, updated_at: ago(1), client_ref: id, source_device: "desktop", source_device_label: "Desktop", source_app: "voice_note", source_app_label: "Voice note",
  device: { id: "d1", name: "Work laptop" }, client: null, title, started_at: ago(2), duration_ms: 252_000, status: "processing", marker_count: 0, tags: [], pinned: false, labels: [],
  opened: false, language: null, language_chip: "Auto", transcript: null,
  // The name its file had: the server keeps it for an import.
  file_name: title, title_auto: true, ...more,
});
const words = (more = {}) => ({ final_status: "processing", final_transcript_id: null, live_available: false, preview: null, ...more });
const done = (status, lines = 0) => words({
  final_status: "completed", final_transcript_id: "t-way", preview: "Haan ji, Thursday tak pohanch jayega.",
  views: { status, default: "roman", progress: lines ? { roman: { done: lines, total: 10 } } : {} },
});
const FILM = "Site visit, block C";
const SECOND = "Interview with the supplier";
const many = (n) => [file("u0", FILM, "uploading", 33), ...Array.from({ length: n - 1 }, (_, i) => file(`u${i + 1}`, i === 0 ? SECOND : `Voice note ${String(i + 1).padStart(3, "0")}`))];
const LONG = "Second meeting with the contractor about the kitchen, the two bathrooms, the roof and the new delivery dates for block C, recorded on the way back";
const LONG_UR = "ٹھیکیدار کے ساتھ دوسری ملاقات، باورچی خانہ، دونوں غسل خانے، چھت اور بلاک سی کی ترسیل کی نئی تاریخوں پر تفصیلی بات چیت";
const LONG_AR = "الاجتماع الثاني مع المقاول حول المطبخ والحمّامين والسقف ومواعيد التسليم الجديدة للمبنى ج، في طريق العودة إلى المكتب";
const WHY = "The server could not verify this upload.";

/** Each state: the core's queue, the server's recordings, and what to do before the picture. */
const STATES = {
  one: { uploads: many(1) },
  two: { uploads: many(2) },
  "two-pointer": { uploads: many(2), pointer: true },
  "two-keyboard": { uploads: many(2), keyboard: true },
  // A time left is measured: the percents come 21 seconds apart.
  "time-left": { uploads: many(2), pace: [12, 19, 26] },
  twelve: { uploads: many(12) },
  "hundred-twenty": { uploads: many(120) },
  "hundred-twenty-open": { uploads: many(120), open: true },
  checking: { uploads: [file("u0", FILM, "verifying", 100), file("u1", SECOND)] },
  paused: { uploads: [file("u0", FILM, "queued", 42, { attempts: 1, lastError: "You're offline. Check your internet connection and try again." }), file("u1", SECOND)] },
  "storage-full": { uploads: [file("u0", FILM, "storage_full", null, { storageFullAt: ago(60), storageFullDays: 7 }), call("u1", "Board call", "storage_full", { storageFullAt: ago(60), storageFullDays: 7 })] },
  failed: { uploads: [file("u0", FILM, "failed", null, { lastError: WHY }), call("u1", "Board call", "failed", { lastError: WHY })] },
  "failed-among": { uploads: [file("u0", FILM, "failed", null, { lastError: WHY }), file("u1", SECOND, "uploading", 33)] },
  transcribing: { recordings: [recording("s1", SECOND, { transcript: words({ final_progress: { done: 1, total: 3, eta_seconds: 170 } }) }), recording("s2", FILM, { started_at: ago(4), transcript: words() })] },
  improving: { recordings: [recording("s1", SECOND, { status: "completed", transcript: done("making", 6) })] },
  ready: { recordings: [recording("s1", "Delivery dates with Kestrel Foods", { file_name: FILM, status: "completed", transcript: done("ready") })] },
  limit: { recordings: [recording("s1", SECOND, { status: "failed", transcript: words({ final_status: "failed", final_error_code: "budget_exceeded" }) })] },
  "long-names": { uploads: [file("u0", LONG, "uploading", 33), file("u1", LONG_UR), file("u2", LONG_AR)], recordings: [recording("s1", LONG, { started_at: ago(3), transcript: words() })] },
};

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5297, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
await mkdir(out, { recursive: true });
const problems = [];

async function open(browser, { lang, theme, width = 1100, height = 760, motion = "reduce", touch = false }) {
  const page = await browser.newPage({ viewport: { width, height }, colorScheme: theme, reducedMotion: motion, deviceScaleFactor: 2, ...(touch ? { hasTouch: true, isMobile: true } : {}) });
  page.setDefaultTimeout(120_000);
  await page.clock.install({ time: NOW });
  await page.addInitScript(() => Object.defineProperty(Navigator.prototype, "platform", { get: () => "MacIntel", configurable: true }));
  const urdu = lang === "ur" ? "&lang=ur&applang=ur" : "";
  await page.goto(`${base}scripts/screens/index.html?screen=library&uploads=way&theme=${theme}&platform=macos&lights=1&computer=macos${urdu}&uiflags=${FLAGS},${LAUNCH_FLAGS},v21_urdu,row_menu_v2,labels_v2`);
  await page.locator("[data-v2=library]").first().waitFor();
  // The fixture opens a recording: Esc shows the list.
  for (let n = 0; n < 8 && (await page.locator(".el-lib-row2").count()) === 0; n++) {
    await page.keyboard.press("Escape");
    await page.waitForTimeout(250);
  }
  await page.locator(".el-lib-row2").waitFor();
  await page.evaluate(async ([film]) => (await import("/src/lib/films.ts")).rememberFiles([`/a/${film}.mp4`]), [FILM]);
  await page.evaluate(() => {
    if (document.activeElement instanceof HTMLElement) document.activeElement.blur();
    for (const el of document.querySelectorAll("*")) if (el.scrollTop) el.scrollTop = 0;
  });
  return page;
}
/** The core's queue and the server's recordings. What was brought in here and isn't ready stands in Importing (lib/importing.ts). */
const to = (page, { uploads = [], recordings = [] }) => page.evaluate(async ([u, r]) => {
  const { keepImporting } = await import("/src/lib/importing.ts");
  keepImporting(r.map((i) => ({ id: i.id, sessionId: i.id, imported: true, heldFor: null })));
  await window.wayTo(u, r);
}, [uploads, recordings]);

/** What is wrong with the rows on screen: words or actions past their row, or a file that stands twice. */
const faults = (page) => page.evaluate(() => {
  const found = [];
  const seen = new Set();
  for (const row of document.querySelectorAll(".el-way, .el-rec--way")) {
    const title = row.querySelector(".el-rec__title")?.textContent ?? "";
    const box = row.getBoundingClientRect();
    if (box.top > window.innerHeight) continue;
    for (const part of row.querySelectorAll(".el-rec__title, .el-way__line, .el-rec__meta, .el-way__act, .el-ring, .el-rec__end")) {
      const b = part.getBoundingClientRect();
      if (b.width && (b.left < box.left - 1 || b.right > box.right + 1)) found.push(`“${title}”: ${part.className} runs off its row`);
    }
    const id = row.getAttribute("data-way-id") ?? row.querySelector("[data-row-id]")?.getAttribute("data-row-id");
    if (seen.has(id)) found.push(`“${title}” stands twice`);
    seen.add(id);
  }
  return found;
});

const only = process.env.ONLY?.split(",");
const browsers = { chromium: await chromium.launch(), webkit: await webkit.launch() };
try {
  for (const lang of ["en", "ur"]) {
    for (const theme of ["light", "dark"]) {
      const page = await open(browsers.webkit, { lang, theme });
      for (const [name, state] of Object.entries(STATES).filter(([n]) => !only || only.includes(n))) {
        await to(page, {});
        for (const progress of state.pace ?? []) {
          await to(page, { uploads: state.uploads.map((u, i) => (i ? u : { ...u, progress })) });
          await page.clock.runFor(21_000);
        }
        await to(page, state);
        await page.mouse.move(2, 2);
        await page.waitForTimeout(500);
        const cancel = page.locator(".el-way__act--quiet").first();
        if (state.pointer || state.keyboard) {
          if (await cancel.evaluate((el) => getComputedStyle(el).opacity) !== "0") problems.push(`${name}-${lang}-${theme}: Cancel stands there before anybody comes`);
          if (state.pointer) await page.locator(".el-way").first().hover();
          else await cancel.focus();
          await page.waitForTimeout(300);
          if (await cancel.evaluate((el) => getComputedStyle(el).opacity) !== "1") problems.push(`${name}-${lang}-${theme}: Cancel doesn't come`);
        }
        if (state.open) await page.locator(".el-way-part__head .el-way__act").first().click();
        await page.evaluate(() => document.fonts.ready);
        await page.waitForTimeout(300);
        for (const fault of await faults(page)) problems.push(`${name}-${lang}-${theme}: ${fault}`);
        await page.screenshot({ path: join(out, `${name}-${lang}-${theme}.png`) });
        if (state.open) await page.locator(".el-way-part__head .el-way__act").first().click();
      }
      await page.close();
    }
    const narrow = await open(browsers.webkit, { lang, theme: "dark", width: 860, height: 560 });
    await to(narrow, STATES["long-names"]);
    await narrow.waitForTimeout(600);
    for (const fault of await faults(narrow)) problems.push(`narrow-${lang}: ${fault}`);
    await narrow.screenshot({ path: join(out, `narrow-${lang}-dark.png`) });
    await narrow.close();
  }
  // A touch screen has no pointer that could rest on a row: Cancel stands there.
  const touch = await open(browsers.chromium, { lang: "en", theme: "dark", touch: true });
  await to(touch, STATES.two);
  await touch.waitForTimeout(500);
  if (await touch.locator(".el-way__act--quiet").first().evaluate((el) => getComputedStyle(el).opacity) !== "1") problems.push("touch: Cancel isn't there");
  await touch.screenshot({ path: join(out, "two-touch-en-dark.png") });
  await touch.close();

  // One file from its upload to its day, in both engines: where its row stands in every frame, and whether it is ready there
  // (its circle has its colour).
  for (const [engine, browser] of Object.entries(browsers)) {
    const page = await open(browser, { lang: "en", theme: "dark", motion: "no-preference" });
    const session = { sessionId: "s-way" };
    const at = { started_at: NOW.toISOString() };
    await to(page, { uploads: [file("a", FILM, "uploading", 100, session), file("b", SECOND)] });
    await page.waitForTimeout(600);
    await page.evaluate(() => {
      window.frames0 = [];
      const look = () => {
        const rows = [...document.querySelectorAll('[data-way-id="s-way"], li:has(> [data-row-id="s-way"])')];
        window.frames0.push([rows.length, rows[0]?.getBoundingClientRect().top ?? null, /--tint-/.test(rows[0]?.querySelector(".el-rec-avatar")?.className ?? "")]);
        window.looking = requestAnimationFrame(look);
      };
      look();
    });
    const second = [file("b", SECOND, "uploading")];
    await to(page, { uploads: second });
    await page.waitForTimeout(400);
    await to(page, { uploads: second, recordings: [recording("s-way", FILM, { ...at, transcript: words() })] });
    await page.waitForTimeout(500);
    await to(page, { uploads: second, recordings: [recording("s-way", FILM, { ...at, status: "completed", transcript: done("making", 6) })] });
    await page.waitForTimeout(500);
    await to(page, { uploads: second, recordings: [recording("s-way", "Delivery dates with Kestrel Foods", { ...at, file_name: FILM, status: "completed", transcript: done("ready") })] });
    await page.waitForTimeout(2_200);
    const frames = await page.evaluate(() => { cancelAnimationFrame(window.looking); return window.frames0; });
    const start = frames[0][1];
    const way = Math.abs(frames.at(-1)[1] - start);
    const steps = frames.slice(1).map(([, top], i) => Math.abs((top ?? 0) - (frames[i][1] ?? 0)));
    const seen = frames.filter(([, top, ready]) => ready && Math.abs(top - start) < 1).length;
    console.log(`${engine}: ${frames.length} frames, ready in its place for ${seen} of them, then ${Math.round(way)} px to its day, the longest step ${Math.round(Math.max(...steps))} px`);
    if (frames.some(([n]) => n !== 1)) problems.push(`${engine}: the file's row was gone, or there twice, in ${frames.filter(([n]) => n !== 1).length} frames`);
    if (frames.some(([, top, ready]) => !ready && Math.abs(top - start) >= 1)) problems.push(`${engine}: the file left its place before it was ready`);
    if (seen < 30) problems.push(`${engine}: nobody can see where it became ready`);
    if (way < 50 || Math.max(...steps) > way * 0.7) problems.push(`${engine}: the file's row jumped to its day`);
    await page.close();
  }
} finally {
  await Promise.all(Object.values(browsers).map((b) => b.close()));
  await server.close();
}
if (problems.length) {
  console.error(`\n${problems.join("\n")}`);
  process.exit(1);
}
console.log("every row whole, every file once, Cancel with the pointer, the keyboard and a finger");
