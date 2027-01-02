// The sign of the mouse for as long as the hand pulls something: one sign for the whole window (html[data-pull], pointers.css), so it
// stays the same over whatever the mouse passes. Everything that is pulled in a page holds its sign here, and nowhere else, because a
// sign that is forgotten stays for ever. So it ends by itself when the press ends in any way: let go, cancelled, the pointer's capture
// lost, the window left, another press, or a move that comes with no button down (it was let go where the page did not hear it).

/** What can be shown while something is pulled: the names of pointers.css. */
export type PullSign = "grabbing" | "col" | "row" | "ew" | "ns" | "nwse" | "nesw" | "e" | "w" | "no";

/** A sign that is held now. */
export interface Held {
  /** Shows another one (over a place that can't take it, at the smallest size). Nothing once it ended. */
  show: (sign: PullSign) => void;
  /** Ends it. Once it ended by itself this does nothing. */
  end: () => void;
}

const ENDS = ["pointerup", "pointercancel", "lostpointercapture", "blur", "pointerdown"] as const;
let now: Held | null = null;

/**
 * Holds `sign` until the press ends. `press`: the event that began it, which is not its end; `take`: the element that takes the pointer
 * (setPointerCapture), so the moves and the release are heard outside of the window too. `onEnd` is told once when it ends.
 */
export function holdSign(sign: PullSign, { press, take, onEnd, doc = document }: {
  press?: Event | null; take?: Element | null; onEnd?: () => void; doc?: Document;
} = {}): Held {
  // Two pulls at the same time can't be: the one before ends.
  now?.end();
  const root = doc.documentElement;
  const view = doc.defaultView ?? window;
  let over = false;
  const id = (press as PointerEvent | undefined)?.pointerId;
  if (take && id !== undefined) {
    try {
      (take as HTMLElement).setPointerCapture?.(id);
    } catch {
      // A pointer that is gone already can't be taken.
    }
  }
  const heard = (e: Event) => {
    // Not the press that began it, and not a field inside that lost the focus: only the window's own.
    if (e === press || (e.type === "blur" && e.target instanceof Node)) return;
    held.end();
  };
  const moved = (e: Event) => {
    if ((e as PointerEvent).buttons === 0) held.end();
  };
  const held: Held = {
    show: (next) => {
      if (!over) root.dataset.pull = next;
    },
    end: () => {
      if (over) return;
      over = true;
      for (const name of ENDS) view.removeEventListener(name, heard, true);
      view.removeEventListener("pointermove", moved, true);
      if (now === held) {
        now = null;
        delete root.dataset.pull;
      }
      onEnd?.();
    },
  };
  now = held;
  root.dataset.pull = sign;
  for (const name of ENDS) view.addEventListener(name, heard, true);
  view.addEventListener("pointermove", moved, true);
  return held;
}

/**
 * The sign of the line between two areas (pure): both ways, or at the smallest and the biggest width only the way that still works.
 * `outward`: 1 when the area gets wider to the right, -1 to the left. `closes`: pulled further in at its smallest it closes, so that
 * way works too.
 */
export function lineSign(width: number, min: number, max: number, outward: 1 | -1, closes = false): "col" | "e" | "w" {
  const [wider, narrower] = outward === 1 ? (["e", "w"] as const) : (["w", "e"] as const);
  if (min >= max) return "col";
  if (width <= min && !closes) return wider;
  if (width >= max) return narrower;
  return "col";
}
