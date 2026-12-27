// What somebody would see on the test page right now, read from the page itself: which lines stand there with which words, and
// whether something is cut off, out of sight or on top of something else.
import type { WindowLang } from "../../src/madad/words";
import { plain } from "./plain.mjs";

/** The id of the line behind a row: React's key of the component that drew it. */
function idOf(line: Element): string {
  type Fiber = { key: string | null; return: Fiber | null };
  const name = Object.keys(line).find((key) => key.startsWith("__reactFiber"));
  let fiber = name ? (line as unknown as Record<string, Fiber | null>)[name] : null;
  while (fiber && !fiber.key) fiber = fiber.return;
  return fiber?.key ?? "";
}

export interface DrawnLine {
  id: string;
  /** Both rows, without the marks that only steer the direction. */
  words: string;
  /** A coloured or red place in it. */
  marks: string[];
  time?: string;
}

/** The lines of each column, from top to bottom. A line that was taken back keeps its place without words: it is left out. */
export function drawnLines(): Record<string, DrawnLine[]> {
  const out: Record<string, DrawnLine[]> = {};
  for (const column of document.querySelectorAll<HTMLElement>(".mdb-column")) {
    out[column.dataset.list ?? ""] = [...column.querySelectorAll<HTMLElement>(".mdw-line:not([data-gone])")].map((line) => ({
      id: idOf(line),
      words: plain([...line.querySelectorAll(".mdw-small, .mdw-big")].map((row) => row.textContent).join(" | ")),
      marks: [...line.querySelectorAll<HTMLElement>("[data-mark]")].map((el) => el.dataset.mark!),
      time: line.closest(".mdb-row")?.querySelector(".mdb-time")?.textContent ?? undefined,
    }));
  }
  return out;
}

/** Rounding of the screen. */
const NOTHING = 1;
/** The room that may stand under the captions: the place of a small note. */
const AROUND = 60;
const seen = (el: Element) => {
  const { width, height } = el.getBoundingClientRect();
  return width > 1 && height > 1 && getComputedStyle(el).visibility !== "hidden";
};
/** Part of a line that ends in "…" on purpose. */
const endsInDots = (el: Element, place: Element) => {
  for (let up = el.parentElement; up && up !== place; up = up.parentElement) if (getComputedStyle(up).textOverflow === "ellipsis") return true;
  return false;
};
const short = (el: Element) => `"${plain(el.textContent ?? "").slice(0, 30) || el.getAttribute("aria-label")}"`;

/** Runs often while a call is played, so each problem is said in the same words every time. */
export function problemsNow(lang: WindowLang): string[] {
  const out: string[] = [];
  const page = document.scrollingElement!;
  if (page.scrollWidth > page.clientWidth) out.push("the page is wider than the window");
  if (page.scrollHeight > page.clientHeight) out.push("the page is higher than the window");

  for (const box of document.querySelectorAll(".mdb-box")) {
    const own = box.getBoundingClientRect();
    // The captions get all the room down to the strip or the bottom bar. In a box that is too low they hang under the top bar.
    const under = [".mdf-strip", ".mdf-bottom"].map((name) => document.querySelector(name)?.getBoundingClientRect()).find((next) => next && next.height > 0 && next.top > own.top)?.top ?? innerHeight;
    if (under - own.bottom > AROUND) out.push(`${Math.round(under - own.bottom)} px under the captions are empty`);
    const lines = [...box.querySelectorAll<HTMLElement>(".mdw-line:not([data-gone])")];
    const newest = lines[lines.length - 1];
    if (newest) {
      const { top, bottom } = newest.getBoundingClientRect();
      if (bottom > own.bottom + NOTHING && !box.querySelector('[style*="translate"]')) out.push(`the newest line leaves its box below: ${idOf(newest)}`);
      if (top >= own.bottom || bottom <= own.top) out.push(`the newest line is out of sight: ${idOf(newest)}`);
      else if (own.bottom - bottom > AROUND) out.push(`the newest line hangs ${Math.round(own.bottom - bottom)} px above the bottom: ${idOf(newest)}`);
    }
    for (const row of box.querySelectorAll<HTMLElement>(".mdw-big, .mdw-small")) {
      if (row.scrollWidth > row.clientWidth + NOTHING) out.push(`words wider than their column in ${idOf(row.closest(".mdw-line")!)}`);
      const wanted = /^(ar|ur)/.test(row.lang) ? "rtl" : "ltr";
      if (row.lang && getComputedStyle(row).direction !== wanted) out.push(`${row.lang} words run from the wrong side in ${idOf(row.closest(".mdw-line")!)}`);
    }
  }
  const frame = document.querySelector(".mdf");
  if (frame && getComputedStyle(frame).direction !== (lang === "en" ? "ltr" : "rtl")) out.push("the window runs from the wrong side");

  for (const bar of document.querySelectorAll(".mdf-top, .mdf-bottom, .mdf-strip-head")) {
    const own = bar.getBoundingClientRect();
    if (own.left < -NOTHING || own.right > innerWidth + NOTHING || own.top < -NOTHING || own.bottom > innerHeight + NOTHING) out.push(`${bar.className} leaves the window`);
    const buttons = [...bar.querySelectorAll("button")].filter(seen).map((el) => [short(el), el.getBoundingClientRect()] as const);
    buttons.forEach(([name, a], i) => {
      if (a.left < own.left - NOTHING || a.right > own.right + NOTHING) out.push(`${name} leaves its bar`);
      for (const [other, b] of buttons.slice(i + 1)) {
        if (Math.min(a.right, b.right) - Math.max(a.left, b.left) > NOTHING && Math.min(a.bottom, b.bottom) - Math.max(a.top, b.top) > NOTHING) out.push(`${name} lies on ${other}`);
      }
    });
  }
  // A card keeps all its words in its place. In the side view the whole strip scrolls.
  for (const place of document.querySelectorAll(".mdf:not([data-side]) .mds-place")) {
    const own = place.getBoundingClientRect();
    const parts = [...place.querySelectorAll("*")].filter((el) => seen(el) && !el.closest(".mdf-tip"));
    const under = parts.find((el) => el.getBoundingClientRect().bottom > own.bottom + NOTHING);
    if (under && !place.querySelector("[data-fit=scroll]")) out.push(`the strip cuts ${short(under)}`);
    // Nobody can scroll to the side, so this counts in a card that scrolls too.
    const beside = parts.find((el) => {
      const { left, right } = el.getBoundingClientRect();
      return (left < own.left - NOTHING || right > own.right + NOTHING) && !endsInDots(el, place);
    });
    if (beside) out.push(`the strip cuts the side of ${short(beside)}`);
  }
  return out;
}
