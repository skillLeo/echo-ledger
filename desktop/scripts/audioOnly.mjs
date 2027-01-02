// MX-219: a call kept as audio only (the × on the card after it), in the older Library and in the newer one, in the
// screens fixture with &uploads=way: its row and its page with Transcribe, the table, the question with the plan's minutes
// (enough, none left, offline), then waiting, in parts, written and failed; a phone's call with its live captions, and one a
// teammate sent. In the older look on a Mac, light and dark, 1280 × 800 and the narrowest window; in an Urdu window too (the
// new frame round the older Library); and the newer Library's page and table, which share the rule. The player stands at 0:12
// of a call of 1:23 whose file the web view takes for 2:50. Each picture is
// docs/design/screens/desktop/audio-only/<prefix>-<state>-<look>-<theme>.png.
// The run fails when an audio only recording says that it is being transcribed, when its page has no Transcribe, when one
// that is being transcribed or is somebody else's has one, when the clock stands still, when the length is not the
// recording's, or when words are cut.
//   node scripts/audioOnly.mjs after       (OUT=<folder> writes there; ONLY=page,table takes those states only;
//                                           ENGINE=chromium draws them as on Windows, else WebKit as on a Mac)
import { createServer } from "vite";
import { chromium, webkit } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.env.OUT ?? join(desktop, "..", "docs", "design", "screens", "desktop", "audio-only");
const prefix = process.argv[2] ?? "after";
const only = process.env.ONLY?.split(",");
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";

// One clock for every picture, so the sample's "today" is always the same morning.
const NOW = new Date(2027, 0, 2, 10, 32);
const ago = (minutes) => new Date(NOW.getTime() - minutes * 60_000).toISOString();
const none = { final_status: null, final_transcript_id: null, live_available: false, preview: null };
const call = (more = {}, text = {}) => ({
  id: "kept", deleted: false, updated_at: ago(1), client_ref: "kept", source_device: "desktop", source_device_label: "Desktop", source_app: "whatsapp", source_app_label: "WhatsApp",
  device: { id: "d1", name: "Work laptop" }, client: { id: "c-north", name: "Northwind" }, title: "Call with Omar Khan", title_source: "person", started_at: ago(43), ended_at: ago(41),
  duration_ms: 83_000, marker_count: 0, tags: [], pinned: false, labels: [], opened: true, language: null, language_chip: "Auto",
  status: "audio_only", facets: { source: "whatsapp", status: "not_transcribed", kind: "call", state: "audio_only" }, ...more, transcript: { ...none, ...text },
});
const going = (text) => call({ status: "processing", facets: { status: "processing", kind: "call", state: "transcribing" } }, { final_status: "pending", final_transcript_id: "t-kept", ...text });
const minutes = (n, left) => ({ sessions_transcribe_estimate: { minutes: n, minutes_left: left, items: [{ id: "kept", minutes: n }] } });
const OFFLINE = { sessions_transcribe_estimate: { refuse: "You're offline. Check your internet connection and try again." } };

/** Each state: the recording as the server has it, what the core answers, and what to do before the picture. */
const STATES = {
  page: { item: call(), says: "audio" },
  table: { item: call(), says: "audio", table: true },
  question: { item: call(), says: "audio", ask: true, answers: minutes(2, 120) },
  // Opened from the older table, the recording stands in a drawer over it, and the question over both.
  drawer: { item: call(), says: "audio", table: true, drawer: true, ask: true, answers: minutes(2, 120) },
  "no-minutes": { item: call(), says: "audio", ask: true, answers: minutes(2, 0) },
  offline: { item: call(), says: "audio", ask: true, answers: OFFLINE },
  waiting: { item: going(), says: "going", transcript: { status: "pending", segments: [] } },
  parts: { item: going({ final_status: "processing", final_progress: { done: 1, total: 3, eta_seconds: 20 } }), says: "going", transcript: { status: "processing", segments: [] } },
  written: {
    item: call({ status: "completed", facets: { status: "transcribed", kind: "call", state: "transcribed" } }, { final_status: "completed", final_transcript_id: "t-kept", preview: "Good morning." }),
    says: "ready", transcript: { status: "completed", segments: [
      { channel: 2, speaker: "Client", start_ms: 0, end_ms: 6_000, text: "Good morning. Did the samples arrive?" },
      { channel: 1, speaker: "Me", start_ms: 7_000, end_ms: 15_000, text: "They did, yesterday. The blue one is the right colour." },
      { channel: 2, speaker: "Client", start_ms: 16_000, end_ms: 27_000, text: "Then please send me the offer for two hundred pieces." },
      { channel: 1, speaker: "Me", start_ms: 28_000, end_ms: 36_000, text: "You will have it on Monday morning." },
    ] },
  },
  captions: {
    item: call({ source_device: "phone", source_device_label: "Phone" }, { live_available: true, live_transcript_id: "t-kept", preview: "Good morning." }), says: "audio",
    transcript: { kind: "live", status: "completed", segments: [
      { channel: 2, speaker: "Client", start_ms: 0, end_ms: 6_000, text: "Good morning. Did the samples arrive?" },
      { channel: 1, speaker: "Me", start_ms: 7_000, end_ms: 15_000, text: "They did, yesterday." },
    ] },
  },
  sent: {
    item: call(), says: "theirs",
    answers: { shared_with_me: { data: [{ id: "sh-1", kind: "session", from: { name: "Imran Sheikh", email: "imran@example.com" }, note: null, title: "Call with Omar Khan", sent_at: ago(20), saved_at: null, client: null, session: call({ client: null }) }] } },
  },
  failed: {
    item: call({ status: "failed", facets: { status: "failed", kind: "call", state: "failed" } }, { final_status: "failed", final_transcript_id: "t-kept", final_error_code: "provider_timeout" }),
    says: "failed", transcript: { status: "failed", segments: [], error_code: "provider_timeout" },
  },
};
/** The looks: the older one as customers have it, the older Library in an Urdu window, and the newer Library. */
const OLD = { flags: "", states: Object.keys(STATES) };
const LOOKS = {
  older: { ...OLD, width: 1280, height: 800 },
  "older-narrow": { ...OLD, width: 860, height: 560, states: ["page", "question", "waiting"] },
  "older-urdu": { flags: "&lang=ur&applang=ur&uiflags=ui_v2.shell,v21_urdu", states: ["page", "question"], width: 1280, height: 800 },
  newer: { flags: `&uiflags=${FLAGS},${LAUNCH_FLAGS},v21_urdu,row_menu_v2,labels_v2`, states: ["page", "table"], width: 1280, height: 800, v2: true },
};

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5301, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
await mkdir(out, { recursive: true });
const problems = [];

/** The window with the sample Library, and the core's answers for this recording put before the fixture's own. */
async function open(browser, look, theme, table) {
  const page = await browser.newPage({ viewport: { width: look.width, height: look.height }, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
  page.setDefaultTimeout(120_000);
  await page.clock.install({ time: NOW });
  await page.addInitScript((layout) => {
    Object.defineProperty(Navigator.prototype, "platform", { get: () => "MacIntel", configurable: true });
    for (const key of ["echoledger-library-layout", "echoledger-v2-library-layout"]) localStorage.setItem(key, layout);
  }, table ? "table" : "list");
  await page.goto(`${base}scripts/screens/index.html?screen=library&uploads=way&theme=${theme}&platform=macos&lights=1&computer=macos${look.flags}`);
  await page.locator(look.v2 ? "[data-v2=library]" : "[data-testid=library-list] :is(.item, .lib-row)").first().waitFor({ state: "attached" });
  await page.evaluate(() => {
    // 170 s of silence: a file that the web view takes for longer than the call was.
    const rate = 8000, data = new Uint8Array(rate * 170).fill(128), head = new DataView(new ArrayBuffer(44));
    const text = (at, s) => [...s].forEach((c, i) => head.setUint8(at + i, c.charCodeAt(0)));
    text(0, "RIFF"); head.setUint32(4, 36 + data.length, true); text(8, "WAVE"); text(12, "fmt ");
    head.setUint32(16, 16, true); head.setUint16(20, 1, true); head.setUint16(22, 1, true); head.setUint32(24, rate, true);
    head.setUint32(28, rate, true); head.setUint16(32, 1, true); head.setUint16(34, 8, true); text(36, "data"); head.setUint32(40, data.length, true);
    const sound = URL.createObjectURL(new Blob([head.buffer, data], { type: "audio/wav" }));
    window.own = {};
    const before = window.__TAURI_INTERNALS__.invoke;
    window.__TAURI_INTERNALS__.invoke = (cmd, args, options) => {
      if (cmd === "session_detail" && args?.id === "kept") return Promise.resolve({ id: "kept", playback_url: sound, markers: [], speaker_names: { Client: "Omar Khan" } });
      if (cmd === "transcript_detail" && args?.id === "t-kept") return Promise.resolve({ id: "t-kept", kind: "final", language: "en", suggestions: [], views: null, error: null, ...window.own.transcript });
      const answer = window.own.answers?.[cmd];
      if (answer) return answer.refuse ? Promise.reject(answer.refuse) : Promise.resolve(answer);
      return before(cmd, args, options);
    };
  });
  return page;
}

/** What the window says of the recording, for the checks. */
const said = (page, v2) => page.evaluate((newer) => {
  const row = [...document.querySelectorAll(newer ? ".el-lib-row2, .el-lib-table tbody tr, [data-row-id]" : ".item, .lib-row")].map((r) => (newer ? r.closest("li, tr") ?? r : r)).find((r) => /Omar Khan/.test(r.textContent ?? ""));
  const page = document.querySelector(newer ? ".el-page" : ".detail");
  const steps = page?.querySelector("[data-testid=recording-steps]")?.textContent ?? "";
  const buttons = [...(page?.querySelectorAll("button") ?? [])].map((b) => b.textContent?.trim());
  return {
    row: row?.textContent ?? "", steps, page: page?.textContent ?? "",
    transcribe: buttons.some((b) => b === "Transcribe" || b === "ٹرانسکرائب کریں"),
    cut: [...(page?.querySelectorAll("[data-testid=audio-only] *, .transcript-bar *") ?? [])].filter((el) => el.scrollWidth > el.clientWidth + 1 && getComputedStyle(el).display !== "inline").map((el) => el.textContent),
    time: page?.querySelector(newer ? ".el-player__time, .el-player" : ".player-time")?.textContent?.match(/\d+:\d\d \/ \d+:\d\d/)?.[0] ?? "",
  };
}, v2);

const browser = await (process.env.ENGINE === "chromium" ? chromium : webkit).launch();
try {
  for (const [name, look] of Object.entries(LOOKS)) {
    for (const theme of ["light", "dark"]) {
      for (const key of look.states.filter((k) => !only || only.includes(k))) {
        const state = STATES[key], label = `${key}-${name}-${theme}`;
        const page = await open(browser, look, theme, !!state.table);
        await page.evaluate((s) => {
          window.own = { answers: s.answers, transcript: s.transcript };
          return window.wayTo([], [s.item]);
        }, state);
        await page.waitForTimeout(300);
        // The fixture opens a recording of its own: back to the list, then the table as it is, or the call's page.
        const sent = state.says === "theirs";
        if (sent) await page.getByRole("button", { name: "With me" }).click();
        const row = sent ? page.getByRole("button", { name: "Open", exact: true }).first() : page.locator(look.v2 ? "[data-row-id=kept]" : "[data-row=kept]").first();
        for (let n = 0; n < 8 && !(await row.isVisible()); n++) {
          await page.keyboard.press("Escape");
          await page.waitForTimeout(250);
        }
        await row.waitFor();
        if (state.table) await page.keyboard.press("Escape");
        if (!state.table || state.drawer) await row.click();
        await page.waitForTimeout(500);
        // 12 seconds into the call.
        const sound = page.locator("audio");
        if ((!state.table || state.drawer) && await sound.count()) {
          await sound.first().evaluate((el) => new Promise((done) => {
            const go = () => { el.addEventListener("seeked", () => done(), { once: true }); el.currentTime = 12.4; };
            if (el.readyState >= 1) go(); else el.addEventListener("loadedmetadata", go, { once: true });
            setTimeout(done, 4000);
          }));
          await page.waitForTimeout(250);
        }
        // The whole block with its button in view (a narrow window shows the page's head first).
        if (!look.v2 && !state.ask) await page.evaluate(() => document.querySelector(".detail [data-testid=audio-only]")?.scrollIntoView({ block: "nearest" }));
        const now = await said(page, look.v2);
        if (state.ask) {
          const button = page.locator(look.v2 ? ".el-page button" : ".detail button").filter({ hasText: /^(Transcribe|ٹرانسکرائب کریں)$/ });
          if (await button.count()) {
            // Pressed twice, as people do: the question comes once, and stays.
            await button.first().evaluate((el) => el.scrollIntoView({ block: "center" }));
            await page.waitForTimeout(200);
            const at = await button.first().boundingBox();
            await page.mouse.move(at.x + at.width / 2, at.y + at.height / 2);
            for (const clickCount of [1, 2]) {
              await page.mouse.down({ clickCount });
              await page.mouse.up({ clickCount });
              await page.waitForTimeout(150);
            }
            await page.waitForTimeout(600);
            if (await page.locator(".el-dialog").count() !== 1) problems.push(`${label}: a double click on Transcribe leaves no question`);
          } else problems.push(`${label}: there is no Transcribe to press`);
        }
        // The newer table is wider than its pane: its Status stands at the end.
        if (state.table) await page.evaluate(() => {
          for (let el = document.querySelector("table"); el; el = el.parentElement) if (el.scrollWidth > el.clientWidth + 1) el.scrollLeft = el.scrollWidth;
        });
        await page.evaluate(() => document.fonts.ready);
        await page.mouse.move(2, 2);
        await page.waitForTimeout(250);
        await page.screenshot({ path: join(out, `${prefix}-${label}.png`) });
        console.log(`${label}: ${JSON.stringify({ row: now.row.slice(0, 90), steps: now.steps, transcribe: now.transcribe, time: now.time })}`);
        const making = /Transcribing|ٹرانسکرپٹ بن رہا/;
        if (state.says === "audio") {
          if (making.test(now.row) || making.test(now.steps)) problems.push(`${label}: says that its text is being made`);
          // The newer page stands in the list's place: it says it itself.
          if (!/Audio only|صرف آڈیو/.test(now.row || now.page)) problems.push(`${label}: doesn't say Audio only`);
          if ((!state.table || state.drawer) && !now.transcribe) problems.push(`${label}: no Transcribe`);
        } else if (now.transcribe) problems.push(`${label}: offers Transcribe`);
        if (state.says === "going" && !making.test(now.row)) problems.push(`${label}: its row doesn't say that it is being transcribed`);
        for (const cut of now.cut) problems.push(`${label}: “${cut}” is cut`);
        if ((!state.table || state.drawer) && now.time !== "0:12 / 1:23") problems.push(`${label}: the player says ${now.time || "nothing"}, not 0:12 / 1:23`);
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
console.log("audio only says so, with Transcribe; what is being transcribed says that; every clock runs, at the recording's own length");
