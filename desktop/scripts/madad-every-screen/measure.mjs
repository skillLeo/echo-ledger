// One open page, measured: in every size, in its colours, its letters, and with the keyboard alone.
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { escape, walk } from "./keyboard.mjs";
import { measureSpoken } from "./spoken.mjs";

const here = dirname(fileURLToPath(import.meta.url));
const axePath = join(here, "../../node_modules/axe-core/axe.min.js");

/** After a new size: two frames, so the page has laid itself out and React has answered. */
export const settle = (page) => page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(() => setTimeout(done, 40)))));

/**
 * The window in this size. A page that is no window of ours goes on below its edge: it is measured in a window as high as the page, because the
 * browser says only of what stands in the window what lies on it.
 */
export async function fit(page, { width, height, whole = false }) {
  await page.setViewportSize({ width, height });
  await settle(page);
  for (let i = 0; i < 4 && !whole; i++) {
    const high = await page.evaluate(() => document.scrollingElement.scrollHeight);
    if (high <= page.viewportSize().height) break;
    await page.setViewportSize({ width, height: Math.min(high, 16_000) });
    await settle(page);
  }
}

export async function prepare(page) {
  await page.evaluate(() => document.fonts.ready);
  await page.addScriptTag({ path: join(here, "inPage.js") });
  await settle(page);
}

/** Which font really draws each text. Only Chromium can say it. app: a page in the app's own window, where the menus' letters are the system's and Urdu is in Nastaliq. */
async function letters(page, words, app) {
  const cdp = await page.context().newCDPSession(page);
  try {
    await cdp.send("DOM.enable");
    await cdp.send("CSS.enable");
    const { root } = await cdp.send("DOM.getDocument", { depth: 0 });
    const { nodeIds } = await cdp.send("DOM.querySelectorAll", { nodeId: root.nodeId, selector: "[data-look-words]" });
    const order = await page.$$eval("[data-look-words]", (els) => els.map((el) => Number(el.dataset.lookWords)));
    const used = await Promise.all(nodeIds.map((nodeId) => cdp.send("CSS.getPlatformFontsForNode", { nodeId }).then(({ fonts }) => fonts, () => [])));
    return used.flatMap((fonts, n) => {
      const { text, arabic, lang, voice, at, who } = words[order[n]];
      const found = [];
      const has = (name) => fonts.some(({ familyName }) => name.test(familyName));
      const add = (what) => found.push({ what: `${what}: "${text}"`, at, who });
      for (const { familyName, isCustomFont } of fonts) if (!isCustomFont && !app) add(`letters from the system's font ${familyName}`);
      if (arabic && lang === "ur" && has(/Nastaliq/) && has(/Plex Sans Arabic|Naskh/)) add("Urdu in two faces");
      else if (arabic && lang === "ur" && voice === "said" && !has(/Nastaliq/)) add("Urdu that is said, not in Nastaliq");
      else if (arabic && lang === "ur" && voice === "own" && !app && has(/Nastaliq/)) add("the window's own Urdu in Nastaliq");
      if (arabic && lang === "ar" && has(/Nastaliq/)) add("Arabic in the Urdu face");
      return found;
    });
  } finally {
    await cdp.detach();
  }
}

/** parts: the page shows single parts between its own English labels, and is no screen itself. */
export const measureLooks = async (page, { lang, engine, parts = false, app = false }) => {
  const { found, words } = await page.evaluate((given) => window.madadMeasures.looks(given), { lang, parts });
  return engine === "chromium" ? [...found, ...(await letters(page, words, app)), ...(await measureSpoken(page, { lang, parts }))] : found;
};
export const measurePlaces = (page, { whole = false }) => page.evaluate((given) => window.madadMeasures.places(given), { whole });
export const measureColours = (page) => page.evaluate(() => window.madadMeasures.colours());

/** The rest of the rules for people who see or move less. The contrast is measured by us: axe-core says nothing of signs. */
export async function measureRules(page, { whole = false }) {
  await page.addScriptTag({ path: axePath });
  return page.evaluate(async (runOnly) => (await window.axe.run(document, { runOnly, rules: { "color-contrast": { enabled: false }, "label-content-name-mismatch": { enabled: true } } })).violations.flatMap((v) => v.nodes.slice(0, 5).map((node) => {
    const el = document.querySelector(node.target[0]);
    const b = el?.getBoundingClientRect() ?? { x: 0, y: 0, width: 0, height: 0 };
    return { what: `${v.id} (${v.impact}): ${v.help}, at ${node.target.join(" ")}`, at: [b.x + scrollX, b.y + scrollY, b.width, b.height].map(Math.round), who: /\bmd[a-z][\w-]*/.exec(node.target.join(" ") + el?.closest("[class*=md]")?.className)?.[0] ?? "" };
  })), ["wcag2a", "wcag2aa", "wcag21a", "wcag21aa", "wcag22aa", ...(whole ? ["best-practice"] : [])]);
}

/** Last, because it moves the page. */
export const measureKeys = async (page) => [...(await walk(page)), ...(await escape(page))];
