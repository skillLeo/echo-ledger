// The page with the keyboard alone: everything that can be pressed is reached once, one always sees where the keyboard is, and Esc closes what
// was opened and brings the keyboard back. The walk is the one of madadFrameShots.mjs (--keys).

/** Everything the Tab key has to stop at: of a group of choices only the chosen one. Each gets a number. */
const stops = () => {
  document.querySelectorAll("[data-stop]").forEach((el) => delete el.dataset.stop);
  // How the boxes around a stop look without the keyboard: a card may show for its button where the keyboard is.
  const still = document.head.appendChild(document.createElement("style"));
  still.textContent = "*, ::before, ::after { transition: none !important; }";
  window.madadBoxes = (el) => { const all = []; for (let at = el; at && all.length < 7; at = at.parentElement) { const own = getComputedStyle(at); all.push([own.outline, own.borderColor, own.boxShadow, own.backgroundColor].join()); } return all; };
  const group = (el) => (el.type === "radio" ? [...document.querySelectorAll(`input[type="radio"][name="${CSS.escape(el.name)}"]`)] : [el]);
  return [...document.querySelectorAll("button, input, select, textarea, a[href], summary, [tabindex], [role=button]")]
    .filter((el) => !el.disabled && !el.closest("[inert]") && el.checkVisibility({ visibilityProperty: true }))
    // One of a row of tabs or choices that the arrow keys move along is left out by itself (tabindex -1) while another one of the row is in.
    .filter((el) => el.tabIndex >= 0 || (el.matches("button, a[href], input, select, textarea") && !el.closest("[role=tablist], [role=radiogroup], [role=toolbar], [role=listbox], [role=menu]")))
    .filter((el) => { const all = group(el); return el === (all.find((one) => one.checked) ?? all[0]); })
    .map((el, n) => { el.dataset.stop = n; el.madadRest = window.madadBoxes(el); const b = el.getBoundingClientRect(); return { name: (el.getAttribute("aria-label") || el.textContent.trim() || String(el.className)).slice(0, 40), at: [b.x, b.y, b.width, b.height].map(Math.round), who: el.closest("[class*=md]")?.className.match(/\bmd[\w-]+/)?.[0] ?? "" }; });
};

/** Where the keyboard is now, and whether one sees it. A choice shows it on its label. */
const stopped = () => {
  const el = document.activeElement;
  if (!el || el === document.body) return null;
  const shown = [el, el.closest("label"), el.nextElementSibling].filter(Boolean);
  const marked = shown.some((one) => { const own = getComputedStyle(one); return (own.outlineStyle !== "none" && parseFloat(own.outlineWidth) > 0) || own.boxShadow !== "none"; });
  const around = el.madadRest && window.madadBoxes(el).some((one, n) => n > 0 && one !== el.madadRest[n]);
  const b = (el.closest("label") ?? el).getBoundingClientRect();
  const top = document.elementFromPoint(b.x + b.width / 2, b.y + b.height / 2);
  const seen = Boolean(top) && shown.some((one) => one.contains(top) || top.contains(one));
  el.dataset.stop ??= -1 - document.querySelectorAll('[data-stop^="-"]').length;
  return { n: Number(el.dataset.stop), name: (el.getAttribute("aria-label") || el.textContent.trim() || String(el.className)).slice(0, 40), marked: marked || around, seen, at: [b.x, b.y, b.width, b.height].map(Math.round), who: el.closest("[class*=md]")?.className.match(/\bmd[\w-]+/)?.[0] ?? "" };
};

export async function walk(page) {
  // What lies over the page closes when the keyboard leaves it, so the walk begins at its front.
  await page.evaluate(() => { const over = document.activeElement?.closest("[role=dialog], [role=menu], [role=listbox]"); document.activeElement?.blur(); if (over) { over.tabIndex = -1; over.focus(); } });
  const all = await page.evaluate(stops);
  const reached = new Set();
  const found = [];
  // What was pressed before the walk is where it begins, so the end of the page comes once in the middle of it: then it goes on from the top.
  let ends = 0;
  for (let i = 0; i < all.length * 2 + 6; i++) {
    await page.keyboard.press("Tab");
    const { n, name, marked, seen, at, who } = (await page.evaluate(stopped)) ?? { n: null };
    if (n === null && ends++ === 0) continue;
    if (n === null || reached.has(n)) break;
    reached.add(n);
    if (n < 0) found.push({ what: `the keyboard stops at "${name}", which nobody can press`, at, who });
    if (!marked) found.push({ what: `nothing shows that the keyboard is on "${name}"`, at, who });
    if (!seen) found.push({ what: `the keyboard is on "${name}", but it lies under something or outside the window`, at, who });
  }
  all.forEach(({ name, at, who }, n) => { if (!reached.has(n)) found.push({ what: `the keyboard does not reach "${name}"`, at, who }); });
  return found;
}

/** Everything that opens is opened with Enter and closed with Esc. */
export async function escape(page) {
  const found = [];
  const closed = page.locator('button[aria-expanded="false"]:not([aria-disabled="true"]):visible');
  const count = await closed.count();
  await page.evaluate(() => { document.querySelectorAll('button[aria-expanded="false"]').forEach((el, n) => { el.dataset.opens = n; }); });
  const ids = await closed.evaluateAll((els) => els.map((el) => el.dataset.opens));
  for (const id of ids.slice(0, count)) {
    const button = page.locator(`[data-opens="${id}"]`);
    if (!(await button.isVisible().catch(() => false))) continue;
    const { name, at, who } = await button.evaluate((el) => { const b = el.getBoundingClientRect(); return { name: (el.getAttribute("aria-label") || el.textContent.trim()).slice(0, 40), at: [b.x, b.y, b.width, b.height].map(Math.round), who: el.closest("[class*=md]")?.className.match(/\bmd[\w-]+/)?.[0] ?? "" }; });
    await button.focus();
    await page.keyboard.press("Enter");
    await page.waitForTimeout(60);
    // What opens in the page itself, as a fold, stays until it is pressed again: only what lies over the page is closed with Esc.
    const over = await button.evaluate((el) => {
      if (el.getAttribute("aria-expanded") !== "true") return "nothing";
      const place = document.getElementById(el.getAttribute("aria-controls") ?? "") ?? document.querySelector("[role=dialog], [role=menu], [role=listbox]");
      for (let own = place; own; own = own.parentElement) if (/absolute|fixed/.test(getComputedStyle(own).position)) return "over";
      return place?.matches("[role=dialog]") ? "over" : "fold";
    }).catch(() => "nothing");
    if (over !== "over") { if (over === "fold") await button.press("Enter").catch(() => {}); continue; }
    await page.keyboard.press("Escape");
    await page.waitForTimeout(60);
    const after = await button.evaluate((el) => ({ open: el.getAttribute("aria-expanded") === "true", back: document.activeElement === el })).catch(() => null);
    if (!after) continue;
    if (after.open) { found.push({ what: `Esc does not close what "${name}" opened`, at, who }); await button.press("Enter").catch(() => {}); }
    else if (!after.back) found.push({ what: `after Esc the keyboard is not back on "${name}"`, at, who });
  }
  return found;
}
