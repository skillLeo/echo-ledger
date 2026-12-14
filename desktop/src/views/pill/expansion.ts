// When the recording pill opens and closes: calmly, like the system's own recording controls. A hover opens its
// controls after 300 ms (a pointer only passing by does nothing) and so does a click; its menu opens from More. It
// closes 1.5 s after the pointer leaves, and at once on a click outside or Esc; it stays open while its menu is open or
// the keyboard is inside it. Pure (tested in expansion.test.ts); RecordingPill runs the timers.

/** How long the pointer rests on the pill before its controls open. */
export const HOVER_OPEN_MS = 300;
/** How long after the pointer leaves the pill it closes. */
export const LEAVE_CLOSE_MS = 1500;
/** The collapse animation; the window gives the screen back after it. */
export const COLLAPSE_MS = 120;

export type Expansion = {
  /** The controls show. */
  open: boolean;
  /** The menu shows under (or over) the pill. */
  menu: boolean;
  /** A click opened the controls (a second click closes them; a click on controls a hover opened keeps them). */
  clicked: boolean;
  /** The pointer is over the pill. */
  inside: boolean;
  /** The keyboard is inside the pill. */
  focus: boolean;
};

export type ExpansionEvent =
  | { type: "enter" }
  | { type: "leave" }
  /** The pointer rested on it for [HOVER_OPEN_MS]. */
  | { type: "hovered" }
  /** The pointer has been away for [LEAVE_CLOSE_MS]. */
  | { type: "left" }
  /** The pill itself was clicked: opens its controls (keeps them when a hover opened them), or closes them and the menu. */
  | { type: "click" }
  | { type: "outside" }
  | { type: "escape" }
  | { type: "menu"; open: boolean }
  | { type: "focus"; inside: boolean };

export const CLOSED: Expansion = { open: false, menu: false, clicked: false, inside: false, focus: false };

/** Whether something holds the pill open whatever the pointer does. */
const held = (s: Expansion) => s.menu || s.focus;

/** The next state; the same one when nothing changed (the page then draws nothing again and no timer starts over). */
export function expansion(state: Expansion, event: ExpansionEvent): Expansion {
  const next = step(state, event);
  return same(state, next) ? state : next;
}

const same = (a: Expansion, b: Expansion) => a.open === b.open && a.menu === b.menu && a.clicked === b.clicked && a.inside === b.inside && a.focus === b.focus;

function step(state: Expansion, event: ExpansionEvent): Expansion {
  switch (event.type) {
    case "enter":
      return { ...state, inside: true };
    case "leave":
      return { ...state, inside: false };
    case "hovered":
      return state.inside ? { ...state, open: true } : state;
    case "left":
      return state.inside || held(state) ? state : { ...state, open: false, clicked: false };
    case "click":
      return state.open && (state.clicked || state.menu) ? { ...state, open: false, menu: false, clicked: false } : { ...state, open: true, clicked: true };
    case "outside":
    case "escape":
      return { ...state, open: false, menu: false, clicked: false };
    case "menu":
      return { ...state, menu: event.open, open: event.open || state.open };
    case "focus":
      return { ...state, focus: event.inside };
  }
}

/** The timer the state waits on (pure): the hover before it opens, or the time away before it closes; none else. */
export function timerFor(state: Expansion): { after: number; event: ExpansionEvent } | null {
  if (!state.open && state.inside) return { after: HOVER_OPEN_MS, event: { type: "hovered" } };
  if (state.open && !state.inside && !held(state)) return { after: LEAVE_CLOSE_MS, event: { type: "left" } };
  return null;
}

/** How long the window keeps its room after the pill closes: the collapse animation, none under Reduce motion. */
export function shrinkDelay(reducedMotion: boolean): number {
  return reducedMotion ? 0 : COLLAPSE_MS;
}

/** Whether the person asked for less motion (Reduce motion on a Mac, animations off on Windows). */
export function prefersReducedMotion(): boolean {
  return typeof window !== "undefined" && typeof window.matchMedia === "function" && window.matchMedia("(prefers-reduced-motion: reduce)").matches;
}
