// The whole-UI sweep's checks beyond the bug bash's (checks.mjs), shared by the desktop and the web console sweeps
// (FIX-09): text drawn over other text, English left on an Urdu page, Urdu set left to right, and where Tab goes.
// Each runs in the page (page.evaluate) and answers in words; the scope is the app's own part of the page.

/**
 * Runs in the page. [scope]: the CSS selector of what is checked (the desktop's ".el-root", the console's "body");
 * [keys]: the English of the words the app has in Urdu (the catalogue's keys), so a page in Urdu that still shows one
 * of them is said; [skip]: selectors whose words are people's (titles, transcripts, names), never the app's.
 */
export function sweepAudit({ scope, keys, skip, layers = [] }) {
  const found = [];
  const root = document.querySelector(scope) ?? document.body;
  const urdu = document.documentElement.lang === "ur" || document.documentElement.dir === "rtl" || !!root.closest("[dir=rtl]") || root.matches("[dir=rtl]");
  const known = new Set(keys);
  // Words the page says are in another language (lang="en": the server's English guide, a language's own name) or kept
  // as written (translate="no": a plan's or an app's name) are the app's choice, never words left out of the translation.
  const otherLanguage = (el) => {
    if (el.closest('[translate="no"]')) return true;
    const lang = el.closest("[lang]")?.getAttribute("lang")?.trim();
    return !!lang && !/^ur(-|$)/i.test(lang);
  };
  const people = (el) => !!el.closest(skip.join(",")) || otherLanguage(el);
  const label = (el) => {
    const t = (el.getAttribute("aria-label") || el.textContent || "").trim().replace(/\s+/g, " ").slice(0, 70);
    return `${el.tagName.toLowerCase()}.${[...el.classList].slice(0, 2).join(".")} "${t}"`;
  };
  const shown = (el) => {
    // A closed <details> hides its content without display: none (content-visibility), which only this sees.
    if (el.checkVisibility && !el.checkVisibility({ opacityProperty: true, visibilityProperty: true, contentVisibilityAuto: true })) return false;
    const r = el.getBoundingClientRect();
    if (r.width <= 1 || r.height <= 1) return false;
    let [left, top, right, bottom] = [r.left, r.top, r.right, r.bottom];
    for (let p = el; p; p = p.parentElement) {
      const s = getComputedStyle(p);
      if (s.display === "none" || s.visibility === "hidden" || s.clipPath !== "none" || Number(s.opacity) === 0) return false;
      // Clipped by a box it sits in (a folded group of zero height, a scrolled-away list).
      if (p !== el && (s.overflowX !== "visible" || s.overflowY !== "visible")) {
        const b = p.getBoundingClientRect();
        [left, top, right, bottom] = [Math.max(left, b.left), Math.max(top, b.top), Math.min(right, b.right), Math.min(bottom, b.bottom)];
      }
    }
    return (right - left) * (bottom - top) >= r.width * r.height * 0.5;
  };
  // With a dialog open only the dialog counts: the page behind it sits under its scrim.
  // …and so does a panel laid over the page ([layers]: the desktop's flyout panel).
  const modal = [...document.querySelectorAll(["[aria-modal=true]", "dialog[open]", ...layers].join(","))].filter(shown).pop();
  const area = modal ?? root;
  const texts = [];
  const walker = document.createTreeWalker(area, NodeFilter.SHOW_TEXT);
  for (let node = walker.nextNode(); node; node = walker.nextNode()) {
    const words = node.textContent.trim();
    const el = node.parentElement;
    if (!words || !el || el.closest("script, style, noscript, template, [aria-hidden=true], .el-visually-hidden, .sr-only, .fi-sr-only, .el-sr") || !shown(el)) continue;
    const range = document.createRange();
    range.selectNodeContents(node);
    // Each run of words as far as it is drawn: cut to the boxes that clip it (an ellipsis, a scrolled list).
    let clip = { left: -Infinity, top: -Infinity, right: Infinity, bottom: Infinity };
    for (let p = el; p && p !== document.documentElement; p = p.parentElement) {
      const ps = getComputedStyle(p);
      if (ps.overflowX === "visible" && ps.overflowY === "visible") continue;
      const b = p.getBoundingClientRect();
      clip = { left: Math.max(clip.left, b.left), top: Math.max(clip.top, b.top), right: Math.min(clip.right, b.right), bottom: Math.min(clip.bottom, b.bottom) };
    }
    const rects = [...range.getClientRects()].map((r) => {
      const left = Math.max(r.left, clip.left);
      const top = Math.max(r.top, clip.top);
      const right = Math.min(r.right, clip.right);
      const bottom = Math.min(r.bottom, clip.bottom);
      return { left, top, right, bottom, width: right - left, height: bottom - top };
    }).filter((r) => r.width > 1 && r.height > 1);
    let floats = false;
    for (let p = el; p && !floats; p = p.parentElement) floats = ["fixed", "sticky"].includes(getComputedStyle(p).position);
    if (rects.length) texts.push({ node, el, words, rects, floats });
  }

  // Text over text: two runs of words whose boxes cross (each its own element, neither inside the other).
  for (let i = 0; i < texts.length; i++) {
    for (let j = i + 1; j < texts.length; j++) {
      const a = texts[i];
      const b = texts[j];
      if (a.el === b.el || a.el.contains(b.el) || b.el.contains(a.el) || a.floats || b.floats) continue;
      const crosses = a.rects.some((r) => b.rects.some((q) => {
        const w = Math.min(r.right, q.right) - Math.max(r.left, q.left);
        const h = Math.min(r.bottom, q.bottom) - Math.max(r.top, q.top);
        return w > 3 && h > Math.min(r.height, q.height) * 0.4;
      }));
      if (crosses) found.push(`text over text: ${label(a.el)} / ${label(b.el)}`);
    }
  }

  if (urdu) {
    for (const { el, words } of texts) {
      if (people(el)) continue;
      // English the app has in Urdu, drawn as it is: a word left out of the translation.
      if (known.has(words)) found.push(`English on the Urdu page: "${words}" (${label(el)})`);
      // Urdu laid out left to right: it starts at the left edge of its box instead of the right.
      if (/^[؀-ۿ]/.test(words)) {
        const s = getComputedStyle(el);
        if (s.direction === "ltr" && (s.textAlign === "left" || s.textAlign === "start") && el.getBoundingClientRect().width > 160) {
          found.push(`Urdu set left to right: ${label(el)}`);
        }
      }
    }
    for (const el of area.querySelectorAll("[aria-label], [title], [placeholder]")) {
      if (people(el) || !shown(el)) continue;
      for (const attr of ["aria-label", "title", "placeholder"]) {
        const value = (el.getAttribute(attr) ?? "").trim();
        if (value && known.has(value)) found.push(`English on the Urdu page (${attr}): "${value}"`);
      }
    }
  }
  return [...new Set(found)];
}

/**
 * Runs in the page: where focus is now and whether it can be seen, with how the focused control looks (`look`, part by
 * part: the outline, shadow, border and background of it, of the three parts round it, of the first parts in it and of
 * its ::before and ::after), and marks it. With `{ left: true }`, how the control marked last looks now that focus has
 * left it: a ring is what changes between the two, so a shadow it always has is not one. `holds` marks the parts that
 * hold the control focus went to (the page round it, a group, a part inside it): one of those may change for that
 * control, not for this one. `ring`: its own outline as drawn ("none" when none shows). `why` instead when it can't be
 * read: the control left the page, or kept focus.
 */
export function focusNow({ left = false } = {}) {
  const MARK = "data-sweep-focus";
  // The look at the end of any transition, never halfway.
  for (const a of document.getAnimations()) {
    if (a instanceof CSSTransition) {
      try {
        a.finish();
      } catch {
        // A transition that can't end (none in practice) is read as it is.
      }
    }
  }
  // Its own outline as drawn ("none" when none shows): a ring that is there while it has focus and gone once focus left
  // is its own, whatever holds the control focus went to (a tab's panel holds its first control).
  const ringOf = (el) => {
    const st = getComputedStyle(el);
    const shows = st.outlineStyle !== "none" && parseFloat(st.outlineWidth) > 0 && !/^transparent$|^rgba\(.*,\s*0\)$/.test(st.outlineColor);
    return shows ? [st.outlineStyle, st.outlineWidth, st.outlineColor, st.outlineOffset].join(" ") : "none";
  };
  const lookOf = (el, into = null) => {
    const parts = [el];
    for (let p = el.parentElement, n = 0; p && n < 3; p = p.parentElement, n++) parts.push(p);
    parts.push(...[...el.querySelectorAll("*")].slice(0, 12));
    const said = (node, pseudo) => {
      const st = getComputedStyle(node, pseudo);
      if (pseudo && st.content === "none") return "";
      // No outline is drawn when its style is none, whatever its width, colour and offset say.
      const outline = st.outlineStyle === "none" || parseFloat(st.outlineWidth) === 0 ? "none" : [st.outlineStyle, st.outlineWidth, st.outlineColor, st.outlineOffset].join(" ");
      return [outline, st.boxShadow, st.borderColor, st.backgroundColor].join(" ");
    };
    const look = [...parts.map((p) => said(p)), said(el, "::before"), said(el, "::after")];
    return { look, holds: [...parts, el, el].map((p) => !!into && p.contains(into)) };
  };
  if (left) {
    const was = document.querySelector(`[${MARK}]`);
    const now = document.activeElement;
    if (!was) return { look: null, why: "it left the page" };
    if (was === now) return { look: null, why: "it kept focus" };
    const into = now && now !== document.body && now !== document.documentElement ? now : null;
    return { ...lookOf(was, into), ring: ringOf(was), why: null };
  }
  const el = document.activeElement;
  if (!el || el === document.body || el === document.documentElement) return null;
  for (const marked of document.querySelectorAll(`[${MARK}]`)) marked.removeAttribute(MARK);
  el.setAttribute(MARK, "");
  const r = el.getBoundingClientRect();
  const s = getComputedStyle(el);
  const t = (el.getAttribute("aria-label") || el.textContent || el.getAttribute("placeholder") || "").trim().replace(/\s+/g, " ").slice(0, 50);
  return {
    name: `${el.tagName.toLowerCase()}.${[...el.classList].slice(0, 2).join(".")} "${t}"`,
    seen: r.width > 1 && r.height > 1 && r.bottom > 0 && r.right > 0 && r.top < innerHeight && r.left < innerWidth && s.visibility !== "hidden",
    look: lookOf(el).look,
    ring: ringOf(el),
    x: r.left + r.width / 2,
    y: r.top + r.height / 2,
  };
}

/**
 * Presses Tab [count] times from the top of the page and says where focus went that a person can't follow: onto
 * something they can't see, onto something that looks the same focused as not (no ring), or nowhere (stuck). Each
 * control's look is judged once focus has left it, against its look while it had focus; a control that can't be judged
 * so (it left the page, or the only change is in a part that holds the next control) is said as not judged, for a
 * person to look at.
 */
export async function focusWalk(page, count = 30) {
  const found = [];
  await page.evaluate(() => (document.activeElement instanceof HTMLElement ? document.activeElement.blur() : undefined));
  let last = null;
  let still = 0;
  /** The control focus was on, while its look without focus is still to be read. */
  let pending = null;
  const judge = async () => {
    if (!pending) return;
    const { look: before, name, ring } = pending;
    pending = null;
    const after = await page.evaluate(focusNow, { left: true });
    if (after.look === null) {
      found.push(`focus ring not judged: ${name} (${after.why})`);
      return;
    }
    // Its own outline drawn while it had focus and gone once focus left: its ring.
    if (ring !== "none" && after.ring === "none") return;
    const changed = after.look.map((part, i) => part !== before[i]);
    if (changed.some((c, i) => c && !after.holds[i])) return;
    // What changed is only in a part that holds the next control: its ring, or this one's, can't be told apart.
    found.push(changed.some(Boolean) ? `focus ring not judged: ${name} (what changed holds the next control too)` : `focus with no ring: ${name}`);
  };
  for (let i = 0; i < count; i++) {
    await page.keyboard.press("Tab");
    await judge();
    const now = await page.evaluate(focusNow, {});
    if (!now) continue;
    if (!now.seen) found.push(`focus on something not on screen: ${now.name}`);
    else pending = now;
    if (last && now.name === last.name && now.x === last.x && now.y === last.y) {
      if (++still >= 8) {
        found.push(`focus stuck on ${now.name}`);
        break;
      }
    } else {
      still = 0;
    }
    last = now;
  }
  await page.evaluate(() => (document.activeElement instanceof HTMLElement ? document.activeElement.blur() : undefined));
  await judge();
  await page.evaluate(() => document.querySelectorAll("[data-sweep-focus]").forEach((el) => el.removeAttribute("data-sweep-focus")));
  return [...new Set(found)];
}

/**
 * Runs in the page: the bug bash's layout checks (checks.mjs) for any page, its [scope] a selector (the console's
 * "body"): the page scrolling sideways, text cut without an ellipsis, words past the window's edge, controls on top of
 * each other. [ignore]: selectors of parts that are meant to be so (a hidden-until-hover layer, a skip link).
 */
export function layoutAudit({ scope, ignore = [], notCut = [], layers = [] }) {
  const found = [];
  const vw = window.innerWidth;
  const root = document.scrollingElement ?? document.documentElement;
  if (root.scrollWidth > vw + 1) found.push(`page scrolls sideways (${root.scrollWidth} > ${vw})`);
  const label = (el) => {
    const t = (el.getAttribute("aria-label") || el.textContent || "").trim().replace(/\s+/g, " ").slice(0, 60);
    return `${el.tagName.toLowerCase()}.${[...el.classList].slice(0, 2).join(".")} "${t}"`;
  };
  const scrollsX = (el) => {
    for (let p = el.parentElement; p; p = p.parentElement) {
      const o = getComputedStyle(p).overflowX;
      if (o === "auto" || o === "scroll") return true;
    }
    return false;
  };
  /** What of each element is drawn: its box cut to the boxes that clip it (a scrolled list, the page under a bar). */
  const drawn = new Map();
  const visible = (el) => {
    if (el.checkVisibility && !el.checkVisibility({ opacityProperty: true, visibilityProperty: true, contentVisibilityAuto: true })) return false;
    const r = el.getBoundingClientRect();
    if (r.width <= 0 || r.height <= 0) return false;
    let [left, top, right, bottom] = [r.left, r.top, r.right, r.bottom];
    for (let p = el; p; p = p.parentElement) {
      const s = getComputedStyle(p);
      if (s.visibility === "hidden" || s.display === "none" || s.clipPath !== "none" || Number(s.opacity) === 0) return false;
      if (p !== el && (s.overflowX !== "visible" || s.overflowY !== "visible")) {
        const b = p.getBoundingClientRect();
        [left, top, right, bottom] = [Math.max(left, b.left), Math.max(top, b.top), Math.min(right, b.right), Math.min(bottom, b.bottom)];
      }
    }
    if ((right - left) * (bottom - top) < r.width * r.height * 0.5) return false;
    drawn.set(el, { left, top, right, bottom });
    return !(ignore.length && el.closest(ignore.join(",")));
  };
  // A control laid over its neighbour on purpose (a row's ⋯ on the row's end, a split button's menu half): one of the
  // two is positioned over the other inside the same box.
  const overlay = (a, b) => {
    const placed = (el) => ["absolute", "fixed"].includes(getComputedStyle(el).position) || ["absolute", "fixed"].includes(getComputedStyle(el.parentElement ?? el).position);
    const near = a.parentElement === b.parentElement || a.parentElement?.parentElement === b.parentElement?.parentElement;
    return near && (placed(a) || placed(b));
  };
  // A bar fixed to the window (the bottom navigation, a sticky header) lies over what scrolls under it by design.
  const floats = (el) => {
    for (let p = el; p; p = p.parentElement) if (["fixed", "sticky"].includes(getComputedStyle(p).position)) return true;
    return false;
  };
  const modal = [...document.querySelectorAll(["[aria-modal=true]", "dialog[open]", ...layers].join(","))].filter(visible).pop();
  const base = modal ?? document.querySelector(scope) ?? document.body;
  const all = [...base.querySelectorAll("*")].filter(visible);
  for (const el of all) {
    const s = getComputedStyle(el);
    const clips = s.overflowX === "hidden" || s.overflowX === "clip";
    if (clips && el.scrollWidth > el.clientWidth + 2 && s.textOverflow !== "ellipsis" && el.textContent.trim() && el.children.length <= 3
      && !el.matches([".sr-only, .fi-sr-only, .el-sr, [role=dialog], dialog, main, aside, nav, body, html", ...notCut].join(", "))) {
      found.push(`cut without an ellipsis: ${label(el)}`);
    }
    const r = el.getBoundingClientRect();
    if ((r.right > vw + 1 || r.left < -1) && !scrollsX(el) && el.children.length === 0 && el.textContent.trim()) found.push(`past the window's edge: ${label(el)}`);
  }
  const controls = all.filter((el) => el.matches("button, a[href], input:not([type=hidden]), select, textarea, [role=switch], [role=combobox]"));
  for (let i = 0; i < controls.length; i++) {
    for (let j = i + 1; j < controls.length; j++) {
      if (controls[i].contains(controls[j]) || controls[j].contains(controls[i]) || floats(controls[i]) || floats(controls[j]) || overlay(controls[i], controls[j])) continue;
      // What is drawn of each: a row scrolled under its list's edge is cut there, never over what is beyond it.
      const a = drawn.get(controls[i]);
      const b = drawn.get(controls[j]);
      const w = Math.min(a.right, b.right) - Math.max(a.left, b.left);
      const h = Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top);
      if (w > 2 && h > 2) found.push(`controls overlap: ${label(controls[i])} / ${label(controls[j])}`);
    }
  }
  return [...new Set(found)];
}
