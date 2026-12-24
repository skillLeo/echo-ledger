// The store kit (docs/LAUNCH.md 5.3 and 5.4): the icons, Google Play's feature graphic, the Microsoft Store's hero art
// and desktop screenshots, all drawn here; the Play phone screenshots come from the phone's host-rendered test
// (mobile: StoreShotsTest, `./gradlew :app:testFullDebugUnitTest --tests '*StoreShotsTest*'`) and are checked here.
// Light theme; the screens show the screens fixture's invented sample data, never a real person. The product's name is
// scripts/storeKit/brand.mjs's, the mark is web/public/mark.svg, so a new name or mark is a re-run. Every picture is
// checked against its store's rule (size, alpha, count, caption length) and the run fails on a miss. It writes
// docs/store/assets/<store>/… and docs/store/ASSETS.md (asset → spec → file).
//   node scripts/storeKit.mjs              everything
//   ONLY=graphics,desktop,check node scripts/storeKit.mjs
import { createServer } from "vite";
import { chromium } from "playwright";
import { mkdir, readFile, readdir, writeFile } from "node:fs/promises";
import { statSync } from "node:fs";
import { dirname, join, relative } from "node:path";
import { fileURLToPath } from "node:url";
import { FLAGS, LAUNCH_FLAGS } from "../src/v2/gallery/cases.mjs";
import { DESKTOP_CAPTIONS, PRODUCT_NAME, TAGLINE } from "./storeKit/brand.mjs";
import { decode, encode, opaque, pngInfo, withChannels } from "./storeKit/png.mjs";

const desktop = join(dirname(fileURLToPath(import.meta.url)), "..");
const repo = join(desktop, "..");
const store = join(repo, "docs", "store");
const assets = join(store, "assets");
const ONLY = process.env.ONLY ? process.env.ONLY.split(",") : null;
const wanted = (step) => !ONLY || ONLY.includes(step);
process.env.ECHOLEDGER_DEFAULT_SERVER ??= "https://ledger.example.com";

/** Each asset's rule, as the stores give it (docs/LAUNCH.md 5.3, 5.4). `alpha`: true needs the channel, false refuses it. */
const RULES = [
  { store: "Google Play", asset: "App icon", file: "play/icon-512.png", spec: "512 × 512 px, 32-bit PNG with alpha, at most 1,024 KB", width: 512, height: 512, alpha: true, maxBytes: 1024 * 1024 },
  { store: "Google Play", asset: "Feature graphic", file: "play/feature-graphic-1024x500.png", spec: "1,024 × 500 px, 24-bit PNG without alpha", width: 1024, height: 500, alpha: false },
  { store: "Google Play", asset: "Phone screenshots (4 or more)", files: /^play\/phone-\d+-[a-z-]+\.png$/, min: 4, max: 8, spec: "1,080 × 1,920 px (9:16), 24-bit PNG without alpha; at least 4 for the recommendation spots", width: 1080, height: 1920, alpha: false },
  { store: "Apple", asset: "App icon", file: "apple/icon-1024.png", spec: "1,024 × 1,024 px PNG without transparency (the App Store rounds the corners)", width: 1024, height: 1024, alpha: false },
  { store: "Microsoft", asset: "1:1 app tile icon", file: "microsoft/tile-300.png", spec: "300 × 300 px PNG", width: 300, height: 300 },
  { store: "Microsoft", asset: "16:9 Super hero art", file: "microsoft/hero-1920x1080.png", spec: "1,920 × 1,080 px PNG, no text in the image", width: 1920, height: 1080 },
  { store: "Microsoft", asset: "Desktop screenshots (4 or more)", files: /^microsoft\/desktop-\d+-[a-z-]+\.png$/, min: 4, max: 10, spec: "PNG, 1,366 × 768 px or larger, up to 3,840 × 2,160; captions up to 200 characters", minWidth: 1366, minHeight: 768, maxWidth: 3840, maxHeight: 2160 },
];

/** The Microsoft Store screenshots: scene, what opens it, and what shows once it is ready. */
const DESKTOP_SCENES = [
  ["library", "screen=library", "[data-row-id]"],
  ["transcript", "screen=library", '[role="tab"][aria-selected="true"]'],
  ["assistant", "screen=library&plan=pro&assistant=1", ".el-hub-choices"],
  // Projects and Settings open from the Library, as a person gets there: the Library's sync has run, so the panel's
  // line says "Synced", never "Not synced yet" (the sync starts on the Library only).
  ["project", "screen=library", '[data-v2="workspace"]'],
  ["calls", "screen=library", '[data-setting="calls.ask_unknown"]'],
];
/** The fixture's dates count from now: one fixed morning, so every run shows the same days and times. */
const NOW = new Date("2026-12-22T11:30:00+05:00");
const DESKTOP_SIZE = { width: 1366, height: 768 };
/** A number someone could call, which a store picture must never show. */
const PHONE_NUMBER = /\+\d{2}[\s-]?\d{3}[\s-]?\d{6,7}/;

const problems = [];

function markSvg(full) {
  return readFile(join(repo, "web", "public", "mark.svg"), "utf8").then((svg) => {
    const colour = svg.match(/<rect[^>]*fill="(#[0-9a-fA-F]{6})"/)?.[1];
    if (!colour) throw new Error("web/public/mark.svg: no plate colour");
    // A full-bleed plate for the stores that round the corners themselves (Play, Apple); the rounded mark otherwise.
    const drawn = full ? svg.replace(/(<rect[^>]*?)\s+rx="[\d.]+"/, "$1") : svg;
    return { colour, svg: drawn.replace(/\swidth="\d+"\sheight="\d+"/, ' width="100%" height="100%"') };
  });
}

/** The mark's wave alone (its first stroke), in a colour and a width of its own: the feature graphic's transcript card. */
function wave(svg, colour, width) {
  const d = svg.match(/<path[^>]*\sd="([^"]+)"/)?.[1] ?? "";
  return `<path fill="none" stroke="${colour}" stroke-width="${width}" stroke-linecap="round" stroke-linejoin="round" d="${d}"/>`;
}

/** The mark's own strokes (the wave and the two lines), without its plate. */
function markStrokes(svg) {
  return [...svg.matchAll(/<path[^>]*\/>/g)].map((m) => m[0]).join("");
}

async function tokensCss() {
  return readFile(join(desktop, "src", "tokens.css"), "utf8");
}

async function render(browser, { width, height, html, transparent = false }) {
  const page = await browser.newPage({ viewport: { width, height }, deviceScaleFactor: 1, colorScheme: "light", reducedMotion: "reduce" });
  await page.setContent(`<!doctype html><html><head><meta charset="utf-8"><style>html,body{margin:0;width:${width}px;height:${height}px;overflow:hidden}${transparent ? "html,body{background:transparent}" : ""}</style></head><body>${html}</body></html>`);
  await page.evaluate(() => document.fonts.ready);
  const text = await page.evaluate(() => document.body.innerText.trim());
  const shot = await page.screenshot({ omitBackground: transparent });
  await page.close();
  return { shot, text };
}

async function save(file, png, channels) {
  const path = join(assets, file);
  await mkdir(dirname(path), { recursive: true });
  const picture = decode(png);
  await writeFile(path, channels ? encode(withChannels(picture, channels)) : png);
}

async function graphics(browser) {
  const full = await markSvg(true);
  const rounded = await markSvg(false);
  const tokens = await tokensCss();

  const plate = (svg) => `<div style="width:100%;height:100%">${svg}</div>`;
  await save("play/icon-512.png", (await render(browser, { width: 512, height: 512, html: plate(full.svg) })).shot, 4);
  await save("apple/icon-1024.png", (await render(browser, { width: 1024, height: 1024, html: plate(full.svg) })).shot, 3);
  await save("microsoft/tile-300.png", (await render(browser, { width: 300, height: 300, html: plate(rounded.svg), transparent: true })).shot);

  // Play's feature graphic: the mark, the name and the tagline on the light canvas, and a transcript drawn as lines
  // (no words to read at the sizes Play shows it). Google covers nothing of it unless a video is added.
  const strokes = markStrokes(full.svg);
  const lines = [[0.92, true], [0.7, false], [0.84, false], [0.56, true], [0.88, false], [0.64, false]]
    .map(([w, me]) => `<div style="display:flex;gap:14px;align-items:center"><span style="flex:none;width:10px;height:10px;border-radius:50%;background:${me ? "var(--el-role-speaker-me, #2B63C6)" : "var(--el-role-speaker-them, #00715D)"}"></span><span style="height:12px;border-radius:6px;width:${Math.round(w * 100)}%;background:var(--el-role-border-default)"></span></div>`).join("");
  const feature = await render(browser, {
    width: 1024, height: 500,
    html: `<style>${tokens}</style>
      <div style="box-sizing:border-box;width:1024px;height:500px;display:flex;align-items:center;gap:56px;padding:0 64px;background:var(--el-role-bg-canvas);font-family:var(--el-font-family-sans, system-ui);color:var(--el-role-text-primary)">
        <div style="flex:1 1 0;display:flex;flex-direction:column;gap:20px">
          <div style="width:104px;height:104px">${rounded.svg}</div>
          <div style="font-size:60px;line-height:68px;font-weight:600;letter-spacing:-0.5px">${PRODUCT_NAME}</div>
          <div style="font-size:28px;line-height:38px;color:var(--el-role-text-secondary);max-width:440px">${TAGLINE}</div>
        </div>
        <div style="flex:0 0 380px;box-sizing:border-box;height:340px;padding:32px;border-radius:24px;background:var(--el-role-bg-surface);border:1px solid var(--el-role-border-default);box-shadow:0 24px 48px #0000001a;display:flex;flex-direction:column;justify-content:space-between">
          <svg viewBox="11 13 42 17" style="width:100%;height:64px">${wave(full.svg, full.colour, 3.5)}</svg>
          ${lines}
        </div>
      </div>`,
  });
  await save("play/feature-graphic-1024x500.png", feature.shot, 3);

  // The Microsoft Store's hero art: no text at all (checked), the mark's wave and lines large on its own colour.
  const hero = await render(browser, {
    width: 1920, height: 1080,
    // The Store crops it for each layout, so the mark sits in the middle and nothing else competes with it.
    html: `<div style="position:relative;width:1920px;height:1080px;overflow:hidden;background:radial-gradient(circle at 30% 20%, color-mix(in srgb, ${full.colour} 70%, #fff) 0, transparent 55%), linear-gradient(135deg, ${full.colour}, color-mix(in srgb, ${full.colour} 50%, #000))">
        <svg viewBox="0 0 64 64" style="position:absolute;left:50%;top:50%;width:560px;height:560px;transform:translate(-50%,-50%)">${strokes}</svg>
      </div>`,
  });
  if (hero.text) problems.push(`microsoft/hero-1920x1080.png: the hero art must carry no text, but shows "${hero.text}"`);
  await save("microsoft/hero-1920x1080.png", hero.shot, 3);
  console.log("graphics: icons, feature graphic and hero art drawn");
}

async function desktopShots(browser) {
  const server = await createServer({ root: desktop, logLevel: "error", server: { port: 5293, strictPort: false, fs: { allow: [repo] } } });
  await server.listen();
  const base = server.resolvedUrls.local[0];
  try {
    let n = 0;
    for (const [scene, query, ready] of DESKTOP_SCENES) {
      n += 1;
      const page = await browser.newPage({ viewport: DESKTOP_SIZE, colorScheme: "light", reducedMotion: "reduce", deviceScaleFactor: 2 });
      page.setDefaultTimeout(60_000);
      // The Microsoft Store lists the Windows app: the window's own title row and Windows' keys.
      await page.addInitScript(() => Object.defineProperty(Navigator.prototype, "platform", { get: () => "Win32", configurable: true }));
      await page.clock.setFixedTime(NOW);
      await page.goto(`${base}scripts/screens/index.html?${query}&theme=light&uiflags=${FLAGS},${LAUNCH_FLAGS}&platform=windows`);
      const rail = page.locator('nav[data-nav="main"]');
      await rail.waitFor();
      await page.waitForTimeout(800);
      if (scene === "assistant") await rail.locator(".el-rail__item", { hasText: "Assistant" }).first().click();
      if (scene === "library") await page.getByRole("button", { name: /^All recordings/ }).first().click();
      if (scene === "project" || scene === "calls") {
        await page.getByText(/^Synced/).first().waitFor();
        await rail.locator(".el-rail__item", { hasText: scene === "project" ? "Projects" : "Settings" }).first().click();
        await page.waitForTimeout(800);
      }
      if (scene === "project") await page.getByRole("main").getByText("Acme Holdings", { exact: true }).first().click();
      if (scene === "transcript") {
        // The opened recording's transcript at the top of its pane, under the player.
        await page.getByRole("tab", { name: "Transcript" }).first().waitFor();
        await page.evaluate(() => {
          const tab = [...document.querySelectorAll('[role="tab"]')].find((t) => t.textContent?.trim() === "Transcript");
          let area = tab?.parentElement;
          while (area && !(/(auto|scroll)/.test(getComputedStyle(area).overflowY) && area.scrollHeight > area.clientHeight + 1)) area = area.parentElement;
          if (tab && area) area.scrollTop += tab.getBoundingClientRect().top - area.getBoundingClientRect().top - 12;
        });
      }
      if (scene === "calls") {
        await page.evaluate(() => window.dispatchEvent(new CustomEvent("echoledger:open-settings-section", { detail: "calls.ask_unknown" })));
        await page.waitForTimeout(1500);
        // The picture shows the page, not a search's highlight.
        await page.mouse.click(DESKTOP_SIZE.width - 4, DESKTOP_SIZE.height - 4);
      }
      const shown = await page.locator(ready).first().waitFor({ timeout: 30_000 }).then(() => true, () => false);
      if (!shown) problems.push(`desktop ${scene}: ${ready} didn't show`);
      await page.mouse.move(0, 0);
      await page.evaluate(() => document.fonts.ready);
      await page.waitForTimeout(800);
      // A sample unknown caller is named by a phone number: its row stays out of the store pictures.
      await page.evaluate((source) => {
        const number = new RegExp(source);
        for (const row of document.querySelectorAll("[data-row-id]")) {
          const item = row.closest("li") ?? row;
          if (number.test(item.textContent ?? "")) item.style.display = "none";
        }
        // Anything else still naming one (a header, a status line) is reported by the check below.
      }, PHONE_NUMBER.source);
      const text = await page.evaluate(() => document.body.innerText);
      if (PHONE_NUMBER.test(text)) problems.push(`desktop ${scene}: a phone number shows (${text.match(PHONE_NUMBER)[0]})`);
      if (/Not synced/.test(text)) problems.push(`desktop ${scene}: the panel says it has not synced`);
      await save(`microsoft/desktop-${n}-${scene}.png`, await page.screenshot(), 3);
      await page.close();
      console.log(`desktop ${n} ${scene}: ${shown ? "done" : "MISSING"}`);
    }
  } finally {
    await server.close();
  }
}

/** The phone screenshots the host-rendered test wrote: without their alpha channel, as Play asks. */
async function phoneShots() {
  const dir = join(assets, "play");
  const files = (await readdir(dir).catch(() => [])).filter((f) => /^phone-\d+-[a-z-]+\.png$/.test(f));
  for (const f of files) {
    const path = join(dir, f);
    const picture = decode(await readFile(path));
    if (picture.channels === 4 && !opaque(picture)) problems.push(`play/${f}: has see-through pixels`);
    else if (picture.channels === 4) await writeFile(path, encode(withChannels(picture, 3)));
  }
  console.log(`phone: ${files.length} screenshots from the phone's test`);
}

async function listAssets() {
  const out = [];
  for (const dir of ["play", "apple", "microsoft"]) {
    for (const f of await readdir(join(assets, dir)).catch(() => [])) if (f.endsWith(".png")) out.push(`${dir}/${f}`);
  }
  return out.sort((a, b) => a.localeCompare(b, "en", { numeric: true }));
}

async function check() {
  const files = await listAssets();
  const rows = [];
  for (const rule of RULES) {
    const mine = rule.file ? files.filter((f) => f === rule.file) : files.filter((f) => rule.files.test(f));
    if (rule.file && !mine.length) problems.push(`${rule.file}: missing`);
    if (rule.min && mine.length < rule.min) problems.push(`${rule.store} ${rule.asset}: ${mine.length} of at least ${rule.min}`);
    if (rule.max && mine.length > rule.max) problems.push(`${rule.store} ${rule.asset}: ${mine.length}, at most ${rule.max}`);
    for (const f of mine) {
      const buf = await readFile(join(assets, f));
      const info = pngInfo(buf);
      const size = `${info.width} × ${info.height}`;
      if (rule.width && (info.width !== rule.width || info.height !== rule.height)) problems.push(`${f}: ${size}, needs ${rule.width} × ${rule.height}`);
      if (rule.minWidth && (info.width < rule.minWidth || info.height < rule.minHeight || info.width > rule.maxWidth || info.height > rule.maxHeight)) problems.push(`${f}: ${size}, needs ${rule.minWidth} × ${rule.minHeight} to ${rule.maxWidth} × ${rule.maxHeight}`);
      if (rule.alpha === true && !info.alpha) problems.push(`${f}: needs an alpha channel (32-bit PNG)`);
      if (rule.alpha === false && info.alpha) problems.push(`${f}: must have no alpha channel (24-bit PNG)`);
      if (rule.maxBytes && buf.length > rule.maxBytes) problems.push(`${f}: ${Math.round(buf.length / 1024)} KB, at most ${rule.maxBytes / 1024} KB`);
      const scene = f.match(/^microsoft\/desktop-\d+-([a-z-]+)\.png$/)?.[1];
      const caption = scene ? DESKTOP_CAPTIONS[scene] : null;
      if (scene && !caption) problems.push(`${f}: no caption`);
      if (caption && caption.length > 200) problems.push(`${f}: caption ${caption.length} characters, at most 200`);
      rows.push(`| ${rule.store} | ${rule.asset} | ${rule.spec} | [${f}](assets/${f}) | ${size}, ${info.alpha ? "with alpha" : "no alpha"}, ${Math.max(1, Math.round(statSync(join(assets, f)).size / 1024))} KB${caption ? ` · Caption: ${caption}` : ""} |`);
    }
  }
  const doc = `# Store assets

What each store asks for (docs/LAUNCH.md 5.3 and 5.4) and the file that answers it. Every file comes from
\`node desktop/scripts/storeKit.mjs\` (the phone screenshots from the phone's host-rendered StoreShotsTest first), which
checks each rule below and fails on a miss: re-run it after a design change, a new name or a new mark.

- Product name: \`${PRODUCT_NAME}\`, from desktop/scripts/storeKit/brand.mjs (one constant).
- Mark: web/public/mark.svg, as it is today (its indigo plate). If the mark changes colour, re-run.
- Content: the light theme, and only the screens fixture's invented sample data (made-up names and companies, no phone
  numbers: checked). No real person or customer appears.

| Store | Asset | Specification | File | Made |
|---|---|---|---|---|
${rows.join("\n")}
`;
  await writeFile(join(store, "ASSETS.md"), doc);
  console.log(`check: ${files.length} files, ${problems.length ? `${problems.length} problems` : "every rule met"}; ${relative(repo, join(store, "ASSETS.md"))} written`);
}

await mkdir(assets, { recursive: true });
const browser = await chromium.launch();
try {
  if (wanted("graphics")) await graphics(browser);
  if (wanted("desktop")) await desktopShots(browser);
  if (wanted("phone")) await phoneShots();
} finally {
  await browser.close();
}
if (wanted("check")) await check();

if (problems.length) {
  console.error(problems.join("\n"));
  process.exit(1);
}
