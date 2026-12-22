// The Call Assistant in one click during a call: its button on a call's pill (closed; the pointer resting on it,
// which opens nothing; the controls opened from the face, in its place; a click that started nothing, its line under
// the pill) and in the captions' header, in English and Urdu windows, light and dark; and the card the moment it turns
// on, before the relay is ready and with nothing heard (Listening…, Connecting, Help me now), light and dark. With the
// launch's flags (cases.mjs FLAGS): the new name, its headset and card v2.
// Each picture is the window alone, at the size the core gives it, into the folder given (default
// docs/design/screens/desktop/assist-one-click/<name>.png). The run fails when a button is missing, cut, not in its
// language, or moves when the controls open.
//   node scripts/assistOneClick.mjs [out-dir]
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir } from "node:fs/promises";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { readFileSync } from "node:fs";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const out = process.argv[2] ? resolve(process.argv[2]) : join(desktop, "..", "docs", "design", "screens", "desktop", "assist-one-click");
const UR = JSON.parse(readFileSync(join(desktop, "src", "i18n", "ur.json"), "utf8"));
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";

const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5264, strictPort: false } });
await server.listen();
const base = server.resolvedUrls.local[0];
const browser = await chromium.launch();
await mkdir(out, { recursive: true });
const problems = [];
const word = (lang) => (lang === "ur" ? UR["Call Assistant"] : "Call Assistant");
try {
  for (const lang of ["en", "ur"]) {
    for (const theme of ["light", "dark"]) {
      const page = await browser.newPage({ viewport: { width: 1200, height: 1100 }, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
      await page.goto(`${base}scripts/screens/index.html?screen=controls&theme=${theme}&uiflags=${FLAGS},${LAUNCH_FLAGS}&assist=on${lang === "ur" ? "&applang=ur" : ""}`);
      const pill = page.locator("[data-testid=recording-pill-v2]").first();
      await pill.waitFor({ timeout: 60_000 });
      // The pill window closed, as the core sizes it (overlay::PILL_SIZE, 352 x 84).
      await page.evaluate(() => { document.querySelectorAll(".screens-window")[0].style.height = "84px"; });
      // The core's once-a-second recording state reaches the captions too.
      await page.evaluate(async () => window.fixtureEmit("recording:state", await window.__TAURI_INTERNALS__.invoke("recording_state")));
      await page.evaluate(() => document.fonts.ready);
      await page.waitForTimeout(400);
      const name = `${lang}-${theme}`;
      const button = page.getByRole("button", { name: word(lang) }).first();
      if (!(await button.count())) problems.push(`${name}: no Live Assist button on the pill`);
      const fits = (loc) => loc.evaluate((el) => {
        const box = el.getBoundingClientRect();
        const room = el.closest(".screens-window").getBoundingClientRect();
        return box.left >= room.left && box.right <= room.right && el.scrollWidth <= el.clientWidth + 1;
      });
      if (!(await fits(button))) problems.push(`${name}: the pill's Live Assist button is cut`);
      const frames = page.locator(".screens-window");
      await frames.nth(0).screenshot({ path: join(out, `pill-${name}.png`) });
      const closed = await button.boundingBox();
      // Resting on it, as a person reaching for it does: the controls never open there, so it never moves; its tip shows.
      await page.mouse.move(closed.x + closed.width / 2, closed.y + closed.height / 2);
      await page.waitForTimeout(900);
      if (await page.locator("#el-pill-controls").count()) problems.push(`${name}: resting on Live Assist opened the controls`);
      const still = await button.boundingBox();
      if (!still || Math.abs(still.x - closed.x) >= 1 || Math.abs(still.y - closed.y) >= 1) problems.push(`${name}: the Live Assist button moved under the pointer`);
      await frames.nth(0).screenshot({ path: join(out, `pill-${name}-hover.png`) });
      // Opened from the face (a click on its middle): the controls take the button's place, the face where it was.
      const face = await page.locator(".el-pill__summary").first().boundingBox();
      const at = { x: face.x + face.width / 2, y: face.y + face.height / 2 };
      await page.mouse.click(at.x, at.y);
      await page.waitForSelector("#el-pill-controls", { timeout: 5_000 }).catch(() => undefined);
      await page.waitForTimeout(400);
      if (!(await page.locator("#el-pill-controls").count())) problems.push(`${name}: the controls did not open`);
      const under = await page.evaluate(({ x, y }) => !!document.elementFromPoint(x, y)?.closest(".el-pill__summary"), at);
      if (!under) problems.push(`${name}: the face moved from under the pointer when the controls opened`);
      await frames.nth(0).screenshot({ path: join(out, `pill-${name}-open.png`) });
      await page.mouse.click(at.x, at.y);
      await page.mouse.move(5, 1000);
      await page.waitForTimeout(300);
      const open = still ?? closed;
      // A click that started nothing: its short row under the pill, inside the closed window (which never grows for it),
      // the button where it was.
      const inWindow = async () => {
        const [b, w] = [await button.boundingBox(), await frames.nth(0).boundingBox()];
        return b && w ? { x: b.x - w.x, y: b.y - w.y } : null;
      };
      const placed = await inWindow();
      await page.evaluate(() => {
        const frame = document.querySelectorAll(".screens-window")[0];
        const real = window.__TAURI_INTERNALS__.invoke;
        window.__TAURI_INTERNALS__.invoke = (cmd, args, ...rest) => {
          if (cmd === "assist_open") return Promise.reject("relay unavailable");
          if (cmd === "pill_expanded") frame.style.height = args?.warning ? "132px" : "84px";
          return real(cmd, args, ...rest);
        };
      });
      await button.click();
      await page.getByTestId("pill-problem").waitFor({ timeout: 5_000 }).catch(() => problems.push(`${name}: no line for a click that started nothing`));
      await page.waitForTimeout(300);
      const after = await inWindow();
      if (!placed || !after || Math.abs(after.x - placed.x) >= 1 || Math.abs(after.y - placed.y) >= 1) problems.push(`${name}: the Live Assist button moved when its click failed (${JSON.stringify(placed)} to ${JSON.stringify(after)})`);
      const rowFits = await page.getByTestId("pill-problem").evaluate((el) => {
        const box = el.getBoundingClientRect();
        const room = el.closest(".screens-window").getBoundingClientRect();
        return box.bottom <= room.bottom + 0.5 && box.left >= room.left && box.right <= room.right && room.height <= 84.5;
      }).catch(() => false);
      if (!rowFits) problems.push(`${name}: the failed click's row is not inside the closed 84 px window`);
      await frames.nth(0).screenshot({ path: join(out, `pill-${name}-failed.png`) });
      // The other side not heard: in the face, held at its width (an ellipsis, the whole line in its tooltip).
      await page.evaluate(async () => {
        const state = await window.__TAURI_INTERNALS__.invoke("recording_state");
        await window.fixtureEmit("recording:state", state);
      });
      await page.evaluate(() => window.fixtureEmit("capture:far_side", { silent: true, seconds: 30 }));
      await page.waitForTimeout(8_500);
      const heard = await inWindow();
      // Said whole with its icon: never a word cut with an ellipsis.
      const status = await page.evaluate(() => {
        const el = document.querySelector(".el-pill__summary .el-pill__status:not(.el-pill__sizer)");
        return el ? { text: el.textContent ?? "", cut: el.scrollWidth > el.clientWidth + 1, icon: !!el.querySelector("svg") } : null;
      });
      const noSound = lang === "ur" ? UR["No sound"] : "No sound";
      if (!status || status.text !== noSound || status.cut || !status.icon) problems.push(`${name}: the not-heard status is ${JSON.stringify(status)}, not "${noSound}" whole with its icon`);
      if (!heard || Math.abs(heard.x - placed.x) >= 1) problems.push(`${name}: the Live Assist button moved for "Not hearing the other side" (${JSON.stringify(placed)} to ${JSON.stringify(heard)})`);
      await frames.nth(0).screenshot({ path: join(out, `pill-${name}-not-hearing.png`) });
      // The captions window (560 x 150) with the button in its header.
      const captions = frames.nth(2);
      const inHeader = captions.getByRole("button", { name: word(lang) });
      if (!(await inHeader.count())) problems.push(`${name}: no Live Assist button on the captions`);
      else if (!(await fits(inHeader))) problems.push(`${name}: the captions' Live Assist button is cut`);
      const said = (await inHeader.count()) ? (await inHeader.textContent())?.trim() : "";
      if (lang === "ur" && /[A-Za-z]/.test(said)) problems.push(`${name}: Latin letters in the captions' Urdu button`);
      await captions.screenshot({ path: join(out, `captions-${name}.png`) });
      console.log(`${name}: Live Assist at ${Math.round(closed.x)} (resting ${Math.round(open.x)}), captions ${said}`);
      await page.close();
    }
  }
  // No face says a word cut short, in any picture: its text never ends in an ellipsis, and nothing in it overflows.
  for (const lang of ["en", "ur"]) {
    const page = await browser.newPage({ viewport: { width: 1200, height: 1100 }, reducedMotion: "reduce", deviceScaleFactor: 1 });
    await page.goto(`${base}scripts/screens/index.html?screen=controls&uiflags=${FLAGS},${LAUNCH_FLAGS}&assist=on${lang === "ur" ? "&applang=ur" : ""}`);
    await page.locator("[data-testid=recording-pill-v2]").first().waitFor({ timeout: 60_000 });
    await page.evaluate(() => document.fonts.ready);
    for (const [step, emit] of [["name", null], ["no-sound", ["capture:far_side", { silent: true, seconds: 30 }]]]) {
      if (emit) await page.evaluate(([event, payload]) => window.fixtureEmit(event, payload), emit);
      await page.waitForTimeout(emit ? 8_500 : 300);
      const face = await page.locator(".el-pill__summary").first().evaluate((el) => ({
        text: el.innerText.trim(),
        cut: [...el.querySelectorAll(".el-pill__status:not(.el-pill__sizer)")].some((s) => s.scrollWidth > s.clientWidth + 1),
      }));
      if (face.text.endsWith("…") || face.cut) problems.push(`face-${lang}-${step}: "${face.text}" is cut`);
    }
    await page.close();
  }
  // The card the moment Live Assist turns on (its window, 560 x 440): before the relay is ready, then ready.
  for (const lang of ["en", "ur"]) {
    for (const theme of ["light", "dark"]) {
    for (const ready of [false, true]) {
      const name = `card-${lang}-${theme}-${ready ? "listening" : "connecting"}`;
      const page = await browser.newPage({ viewport: { width: 560, height: 440 }, colorScheme: theme, reducedMotion: "reduce", deviceScaleFactor: 2 });
      const urdu = lang === "ur" ? ",v21_urdu&lang=ur&applang=ur" : "";
      await page.goto(`${base}scripts/screens/index.html?screen=controls-assist-listening&theme=${theme}&uiflags=${FLAGS},${LAUNCH_FLAGS}${urdu}${ready ? "&ready=1" : ""}`);
      const card = page.locator("[data-testid=assist-card]").first();
      await card.waitFor({ timeout: 60_000 });
      await page.evaluate(() => document.fonts.ready);
      await page.waitForTimeout(400);
      const listening = lang === "ur" ? UR["Listening…"] : "Listening…";
      const help = lang === "ur" ? UR["Help me now"] : "Help me now";
      if (!(await card.getByText(listening).count())) problems.push(`${name}: no ${listening}`);
      if (!(await card.getByRole("button", { name: help }).count())) problems.push(`${name}: no ${help}`);
      await page.screenshot({ path: join(out, `${name}.png`) });
      console.log(`${name}: ${(await card.textContent())?.trim().slice(0, 120)}`);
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
