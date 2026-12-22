// Card v2's window follows its card (overlay/follow.rs), for the pictures: the page says how tall its card needs to be
// (the screens harness keeps the card's own report, `assist_card_fit`, as window.__assistNeeded; the screen help scenes
// measure it with the same neededHeight) and the viewport takes that height, at most `most` (the height the person
// dragged the window to), until it no longer changes.
//   import { followCard } from "./followCard.mjs"; await followCard(page, 560, 440);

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
