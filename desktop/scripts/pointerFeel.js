// Run inside a page by scripts/pointers.mjs --feel: everything that has the hand, one of each kind, with how it looks now and how big the place for the mouse is.
export function pressable() {
  const all = [...document.querySelectorAll("*")].filter((el) => getComputedStyle(el).cursor === "pointer" && (!el.parentElement || getComputedStyle(el.parentElement).cursor !== "pointer"));
  const seen = new Map();
  for (const el of all) {
    const r = el.getBoundingClientRect();
    if (r.width < 1 || r.height < 1 || r.bottom < 1 || r.right < 1 || r.top > innerHeight - 1 || r.left > innerWidth - 1) continue;
    const x = Math.min(innerWidth - 2, Math.max(1, r.left + r.width / 2)), y = Math.min(innerHeight - 2, Math.max(1, r.top + r.height / 2));
    const hit = document.elementFromPoint(x, y);
    if (!hit || !(el === hit || el.contains(hit))) continue;
    const cls = String(el.className?.baseVal ?? el.className).split(" ").filter((c) => !/active|selected|current|open|on$/.test(c)).slice(0, 2).join(".");
    const state = el.getAttribute("aria-pressed") === "true" || el.getAttribute("aria-selected") === "true" || el.hasAttribute("aria-current") || el.getAttribute("aria-checked") === "true" ? " (chosen)" : "";
    const key = `${el.tagName.toLowerCase()}.${cls}${state}`;
    if (!seen.has(key)) seen.set(key, { key, x, y, w: Math.round(r.width), h: Math.round(r.height), words: el.textContent.trim().slice(0, 24) });
  }
  return [...seen.values()];
}
/** How the thing under a point looks: its colours and lines, and those of what is in it and around it. */
export function looks([x, y]) {
  const hit = document.elementFromPoint(x, y);
  if (!hit) return "";
  let el = hit;
  while (el.parentElement && getComputedStyle(el.parentElement).cursor === "pointer") el = el.parentElement;
  const parts = [el.parentElement?.parentElement, el.parentElement, el, ...el.querySelectorAll("*")].filter(Boolean).slice(0, 60);
  const of = (e, pseudo) => { const s = getComputedStyle(e, pseudo); return [s.backgroundColor, s.backgroundImage.slice(0, 60), s.color, s.borderTopColor, s.borderBottomColor, s.boxShadow, s.textDecorationLine, s.opacity, s.filter, s.fill, s.stroke, s.visibility].join("|"); };
  return parts.map((e) => of(e) + of(e, "::before") + of(e, "::after")).join("\n");
}
