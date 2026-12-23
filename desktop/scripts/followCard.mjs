// Card v2's window follows its card (overlay/follow.rs), for the pictures: the page says how tall its card needs to be
// (the screens harness keeps the card's own report, `assist_card_fit`, as window.__assistNeeded; the screen help scenes
// measure it with the same neededHeight) and the viewport takes that height, at most `most` (the height the person
// dragged the window to), until it no longer changes.
//   import { followCard } from "./followCard.mjs"; await followCard(page, 560, 440);
// `menuWhole`: ⋯ as it opens in that window, whole in it with nothing scrolled inside it.

/** Sets `page`'s viewport to the height its card needs, at most `most`; returns that height. */
export async function followCard(page, width, most) {
  let height = page.viewportSize()?.height ?? most;
  for (let round = 0; round < 6; round++) {
    await page.waitForTimeout(300);
    const needed = await page.evaluate(() => (window.__neededHeight ? window.__neededHeight() : window.__assistNeeded ?? null));
    if (!needed) return height;
    const next = Math.min(most, Math.ceil(needed));
    if (next === height) return height;
    height = next;
    await page.setViewportSize({ width, height });
  }
  return height;
}

/**
 * ⋯ open in the card's window: whole in it (its top and its last row's end inside) and nothing scrolled inside it. Its
 * longest fits a 440-tall window; a shorter one lifts it over the header (the card's liftMenu). A problem, or null.
 */
export async function menuWhole(page) {
  const fit = await page.locator(".el-assist__menu--v2").first().evaluate((menu) => {
    const r = menu.getBoundingClientRect();
    return { top: Math.round(r.top), bottom: Math.round(r.bottom), window: innerHeight, scrolls: menu.scrollHeight > menu.clientHeight + 1 };
  });
  return fit.scrolls || fit.top < 0 || fit.bottom > fit.window ? `⋯ is not whole in its window (${JSON.stringify(fit)})` : null;
}
