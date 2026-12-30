// One press of a key belongs to what lies uppermost. A page's own keys (Esc back to the list, J, K, X, F, Space…) ask
// here first whether something lies over it, instead of each naming the classes of one design.
import { useEffect, useRef, type RefObject } from "react";

/**
 * What can lie over a page, in either design: a window, a question, the search, a menu, an open list of choices.
 * (The results in Settings are a listbox too, but a part of the page.)
 */
const OVER = '[aria-modal="true"], [role="alertdialog"], .sheet-backdrop, .palette-backdrop, [role="menu"], .el-select__list, .el-fpill-editor';

/** Whether something lies over the page, wherever the keyboard stands. `own`: windows that are the page itself. */
export function overPage(own?: string): boolean {
  return [...document.querySelectorAll(OVER)].some((el) => !own || !el.matches(own));
}

type Box = { el: () => Element | null; close: () => void };
/** The open windows and menus that hear Esc only with the keyboard in them, the uppermost last. */
const boxes: Box[] = [];

function esc(e: KeyboardEvent) {
  if (e.key !== "Escape" || e.defaultPrevented) return;
  // The keyboard is on something: that, or what it is in, answers.
  if (e.target instanceof Element && e.target !== document.body && e.target !== document.documentElement) return;
  const top = boxes[boxes.length - 1];
  const el = top?.el();
  if (!top || !el) return;
  // A window of the classic design opened over it hears the key itself, wherever the keyboard stands.
  const classic = [...document.querySelectorAll(".sheet-backdrop")].pop();
  if (classic && el.compareDocumentPosition(classic) & Node.DOCUMENT_POSITION_FOLLOWING) return;
  e.preventDefault();
  e.stopImmediatePropagation();
  top.close();
}

/**
 * Esc closes a window or a menu also when the keyboard is on nothing: the button that had it went away or can't be
 * pressed any more, so the page's body gets the key and the window never hears it. Only the uppermost closes.
 */
export function useEscFromNothing(box: RefObject<Element | null>, close: () => void, open = true) {
  const latest = useRef(close);
  latest.current = close;
  useEffect(() => {
    if (!open) return;
    const me: Box = { el: () => box.current, close: () => latest.current() };
    if (boxes.push(me) === 1) document.addEventListener("keydown", esc, true);
    return () => {
      boxes.splice(boxes.indexOf(me), 1);
      if (!boxes.length) document.removeEventListener("keydown", esc, true);
    };
  }, [box, open]);
}
