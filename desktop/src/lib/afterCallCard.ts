// The card after a call as something to put away or to move (its window only, `review`): two fingers sideways on a
// trackpad, a horizontal wheel or a finger slide it off, a press that moves drags its window, and its ×, Esc and the
// slide all do one thing: they hide the card (`call_card_hide`). Hiding never answers, confirms, undoes, stops or
// deletes anything; the core lets the call go on as if nobody had touched its card (after_call_card.rs).
import { useCallback, useEffect, useRef, useState, type CSSProperties, type MouseEvent, type PointerEvent, type WheelEvent } from "react";
import { api, errorMessage, type AfterCallState } from "./ipc";
import { MOTION, reducedMotion } from "./motion";
import { SwipeTracker, WHEEL_END_MS, dragOpacity, type SwipeEnd } from "./notice";

/** A press that moves this far drags the card (the pill's distance); less is still a click. */
export const CARD_DRAG_PX = 4;
/** The card's width where the page can't measure it yet (320, .el-mini). */
const CARD_WIDTH = 320;

/** The parts of the after-call state a card is drawn from. */
export type CardPart = "ask" | "done" | "group";

const callsIn = (state: AfterCallState): Record<CardPart, string[]> => ({
  ask: [state.ask, ...(state.held ?? [])].flatMap((call) => (call ? [call.id] : [])),
  done: state.done ? [state.done.id] : [],
  group: (state.group?.calls ?? []).map((call) => call.id),
});

/** The calls on the card that is up. The core hides the card for these only, so a call that ended meanwhile, never
 * seen, still gets one. */
export function shownCalls(state: AfterCallState): string[] {
  const { ask, done, group } = callsIn(state);
  return [...new Set([...ask, ...done, ...group])];
}

/** `state` without the part the person answered, or closed with these `calls` on it: a part another call has come to
 * since stays. */
export function withoutPart(state: AfterCallState, part: CardPart, calls?: string[]): AfterCallState {
  if (calls && !callsIn(state)[part].every((id) => calls.includes(id))) return state;
  return { ...state, [part]: null };
}

/** Closes the card. */
export type CloseCard = () => Promise<void> | void;
/** A part of the card the person answered, or closed with `calls` on it. */
export type PartGone = (part: CardPart, calls?: string[]) => void;

/** Closes the card drawn from `state`: the core takes it off the screen, the page drops it before the core's next
 * state. It never waits for an answer still on its way. When it can't be hidden, the card stays and says why. */
export async function hideCard(state: AfterCallState, onGone: PartGone, onError: (why: string | null) => void): Promise<void> {
  const calls = shownCalls(state);
  onError(null);
  try {
    await api.callCardHide(calls);
    for (const part of ["ask", "group", "done"] as const) onGone(part, calls);
  } catch (e) {
    onError(errorMessage(e));
  }
}

/** What a card's frame takes to be slid away and moved. */
export type CardMoves = {
  style: CSSProperties;
  /** How the card is moving now, for its transitions (controls.css): under the fingers, back to its place, off. */
  "data-slide"?: "follow" | "rest" | "leave";
  onWheel: (e: WheelEvent<HTMLElement>) => void;
  onMouseDown: (e: MouseEvent<HTMLElement>) => void;
  onClickCapture: (e: MouseEvent<HTMLElement>) => void;
  onPointerDown: (e: PointerEvent<HTMLElement>) => void;
  onPointerMove: (e: PointerEvent<HTMLElement>) => void;
  onPointerUp: (e: PointerEvent<HTMLElement>) => void;
  onPointerCancel: (e: PointerEvent<HTMLElement>) => void;
};

type Slide = { at: "follow"; dx: number; width: number } | { at: "rest" } | { at: "leave"; side: -1 | 1 };

function slideStyle(slide: Slide | null): CSSProperties {
  if (slide?.at === "follow") return { transform: `translateX(${slide.dx}px)`, opacity: dragOpacity(slide.dx, slide.width) };
  if (slide?.at === "leave") return { transform: `translateX(${slide.side * 110}%)`, opacity: 0 };
  return {};
}

/** Whether a press here belongs to a button. The card's name (`data-drag`) is a button that also drags. */
function onButton(target: EventTarget): boolean {
  const el = target as Element;
  return !!el.closest("button, a, input, select, textarea") && !el.closest("[data-drag]");
}

/**
 * The card's own movements. Sideways on a trackpad (or a finger) it follows and, past a third of its width or on a
 * flick, leaves that way and closes; short of that it goes back. A mouse press that moves asks the core for the
 * system's drag, once, as the pill does: the window goes with the mouse and the core keeps where it is dropped. A mouse
 * never slides the card, so moving it never closes it.
 */
export function useCardMoves(onClose: CloseCard): CardMoves {
  const [slide, setSlide] = useState<Slide | null>(null);
  /** What the slide closes: the card as it was when the slide began. A call that joins it meanwhile was never seen. */
  const closing = useRef(onClose);
  /** The row made a hit region while the card slides, kept by itself: a card already gone no longer leads to it. */
  const hearing = useRef<HTMLElement | null>(null);
  const wheel = useRef<SwipeTracker | null>(null);
  const finger = useRef<SwipeTracker | null>(null);
  const timer = useRef(0);
  const leaving = useRef(false);
  const press = useRef<{ x: number; y: number; dragging: boolean } | null>(null);
  const dragged = useRef(false);

  /** While it slides, the row it slides in is the window's hit region too: the pointer stays where it was, and a card
   * that slid out from under it would leave the rest of the movement to the app behind. */
  const keepHearing = useCallback((row: HTMLElement | null) => {
    if (hearing.current !== row) hearing.current?.removeAttribute("data-hit");
    hearing.current = row;
    row?.setAttribute("data-hit", "");
  }, []);

  const settle = useCallback(() => {
    leaving.current = false;
    keepHearing(null);
    setSlide({ at: "rest" });
  }, [keepHearing]);

  const follow = useCallback((el: HTMLElement, dx: number, width: number) => {
    if (dx !== 0) keepHearing(el.parentElement);
    setSlide({ at: "follow", dx, width });
  }, [keepHearing]);

  const finish = useCallback((end: SwipeEnd) => {
    if (end !== "leave-left" && end !== "leave-right") {
      settle();
      return;
    }
    leaving.current = true;
    const close = closing.current;
    const gone = () => {
      // Still there after that (it could not be hidden, or a new call is on it): seen again, back in its place.
      void Promise.resolve(close()).then(settle, settle);
    };
    if (reducedMotion()) {
      gone();
      return;
    }
    setSlide({ at: "leave", side: end === "leave-left" ? -1 : 1 });
    timer.current = window.setTimeout(gone, MOTION.base);
  }, [settle]);

  useEffect(() => () => {
    window.clearTimeout(timer.current);
    keepHearing(null);
  }, [keepHearing]);

  useEffect(() => {
    const move = (e: globalThis.MouseEvent) => {
      const held = press.current;
      if (!held || held.dragging) return;
      // The button came up outside the window: that press is over.
      if (!(e.buttons & 1)) {
        press.current = null;
        return;
      }
      if (Math.hypot(e.screenX - held.x, e.screenY - held.y) < CARD_DRAG_PX) return;
      held.dragging = true;
      dragged.current = true;
      void api.pillDrag().catch(() => undefined);
    };
    const release = () => {
      press.current = null;
    };
    window.addEventListener("mousemove", move);
    window.addEventListener("mouseup", release);
    return () => {
      window.removeEventListener("mousemove", move);
      window.removeEventListener("mouseup", release);
    };
  }, []);

  const widthOf = (el: HTMLElement) => el.getBoundingClientRect().width || CARD_WIDTH;

  return {
    style: slideStyle(slide),
    "data-slide": slide?.at,
    onWheel: (e) => {
      // Up and down stays the window's own scroll (a long grouped card), also once a slide has begun.
      if (leaving.current || finger.current || Math.abs(e.deltaX) <= Math.abs(e.deltaY)) return;
      const el = e.currentTarget;
      const width = widthOf(el);
      if (!wheel.current) closing.current = onClose;
      const swipe = (wheel.current ??= new SwipeTracker(width));
      follow(el, swipe.wheel(e.deltaX, e.deltaY, performance.now()), width);
      window.clearTimeout(timer.current);
      timer.current = window.setTimeout(() => {
        wheel.current = null;
        finish(swipe.wheelEnd(performance.now()));
      }, WHEEL_END_MS);
    },
    onMouseDown: (e) => {
      if (e.button !== 0 || leaving.current || finger.current || onButton(e.target)) return;
      e.preventDefault();
      dragged.current = false;
      press.current = { x: e.screenX, y: e.screenY, dragging: false };
    },
    // The click a drag ends in (if the system lets one through) opens nothing. A key's or a screen reader's click is
    // never that one (it counts no presses), and neither is one on a button, where no drag begins: those always count.
    onClickCapture: (e) => {
      if (!dragged.current) return;
      dragged.current = false;
      if (e.detail === 0 || onButton(e.target)) return;
      e.preventDefault();
      e.stopPropagation();
    },
    onPointerDown: (e) => {
      // Any new press ends the drag before it: its first click counts again.
      dragged.current = false;
      if (e.pointerType !== "touch" || leaving.current || wheel.current || onButton(e.target)) return;
      closing.current = onClose;
      finger.current = new SwipeTracker(widthOf(e.currentTarget));
      finger.current.down(e.clientX, e.clientY, performance.now());
    },
    onPointerMove: (e) => {
      const swipe = finger.current;
      if (!swipe) return;
      const dx = swipe.move(e.clientX, e.clientY, performance.now());
      if (swipe.isDrag) follow(e.currentTarget, dx, widthOf(e.currentTarget));
    },
    onPointerUp: () => {
      const swipe = finger.current;
      if (!swipe) return;
      finger.current = null;
      const end = swipe.up(performance.now());
      if (end === "tap") return;
      // A finger that slid the card off its name did not press the name.
      dragged.current = true;
      finish(end);
    },
    onPointerCancel: () => {
      if (!finger.current) return;
      finger.current = null;
      settle();
    },
  };
}
