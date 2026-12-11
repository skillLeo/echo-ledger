// UX-19: at most three first-run tips in the whole app, two of them here (the phone has the third, its centre button):
// from the second time the app opens, one a session, each beside what it points at with its ×. Once closed, or once the
// person uses what it points at, it never shows again; one left open comes back the next run. 1: Record, "More ways to
// record: voice note, import". 2: the avatar, "Your account, theme, zoom and settings are here". In the window's language.
import { useEffect, useLayoutEffect, useState } from "react";
import { Icon, Icons } from "../components";
import { Layer } from "../components/Menu";
import { t } from "../../i18n";

export type TipId = "record" | "avatar";
/** The tips in the order they come, one a session. */
export const TIPS: readonly TipId[] = ["record", "avatar"];
const WORDS: Record<TipId, string> = {
  record: "More ways to record: voice note, import",
  avatar: "Your account, theme, zoom and settings are here",
};
/** What each points at, in the rail. */
const ANCHOR: Record<TipId, string> = { record: ".el-rail__record", avatar: ".el-rail__me" };
/** The app's opens and the tips done, on this computer. */
const KEY = "echoledger-first-run-tips";
/** This session's tip ("" for none): a reload is the same session, so it is counted once. */
const SESSION_KEY = "echoledger-first-run-tip";
/** The gap between a tip and what it points at. */
const GAP = 8;

type Kept = { opens: number; done: TipId[] };

/** The tip for a session (pure): none on the first open; then the first not done yet. */
export function nextTip(opens: number, done: readonly TipId[]): TipId | null {
  if (opens < 2) return null;
  return TIPS.find((tip) => !done.includes(tip)) ?? null;
}

const read = (): Kept => {
  try {
    const kept = JSON.parse(window.localStorage.getItem(KEY) ?? "null") as Partial<Kept> | null;
    return { opens: Number(kept?.opens) || 0, done: Array.isArray(kept?.done) ? kept.done.filter((d): d is TipId => TIPS.includes(d)) : [] };
  } catch {
    return { opens: 0, done: [] };
  }
};
const write = (kept: Kept) => {
  try {
    window.localStorage.setItem(KEY, JSON.stringify(kept));
  } catch {
    // Nowhere to keep it: no tip is counted or closed for good.
  }
};

let enabled = true;
/** Tests: no tip unless a test turns them on (vitest.setup.ts turns them off before each), so no other test meets one. */
export function firstRunTipsForTests(on: boolean) {
  enabled = on;
}

/** This session's tip: the open is counted once a session, and the tip chosen then. */
export function sessionTip(): TipId | null {
  if (!enabled) return null;
  try {
    const chosen = window.sessionStorage.getItem(SESSION_KEY);
    if (chosen !== null) return chosen && TIPS.includes(chosen as TipId) && !read().done.includes(chosen as TipId) ? chosen as TipId : null;
    const kept = read();
    const opened = { ...kept, opens: kept.opens + 1 };
    write(opened);
    const tip = nextTip(opened.opens, opened.done);
    window.sessionStorage.setItem(SESSION_KEY, tip ?? "");
    return tip;
  } catch {
    return null;
  }
}

/** A tip closed, or what it points at used: never shown again. */
export function tipDone(tip: TipId) {
  const kept = read();
  if (!kept.done.includes(tip)) write({ ...kept, done: [...kept.done, tip] });
}

/** This session's tip beside what it points at (the end side: right of the rail, left of it in right to left). */
export function FirstRunTips() {
  const [tip, setTip] = useState<TipId | null>(null);
  const [at, setAt] = useState<{ el: Element; box: DOMRect } | null>(null);
  useEffect(() => setTip(sessionTip()), []);
  const close = () => {
    if (tip) tipDone(tip);
    setTip(null);
  };
  useLayoutEffect(() => {
    if (!tip) return;
    const place = () => {
      const el = document.querySelector(ANCHOR[tip]);
      setAt(el ? { el, box: el.getBoundingClientRect() } : null);
    };
    place();
    window.addEventListener("resize", place);
    // Using what it points at is as good as closing it.
    const used = (e: PointerEvent) => {
      if (document.querySelector(ANCHOR[tip])?.contains(e.target as Node)) {
        tipDone(tip);
        setTip(null);
      }
    };
    document.addEventListener("pointerdown", used, true);
    return () => {
      window.removeEventListener("resize", place);
      document.removeEventListener("pointerdown", used, true);
    };
  }, [tip]);
  if (!tip || !at) return null;
  const rtl = getComputedStyle(at.el).direction === "rtl";
  // Level with its middle; in the window's lower half (the avatar, at the rail's foot) its bottom with the bottom of
  // what it points at, so two lines never run off the window.
  const low = at.box.top + at.box.height / 2 > window.innerHeight / 2;
  const level = low ? { bottom: window.innerHeight - at.box.bottom } : { top: at.box.top + at.box.height / 2 };
  const style = rtl ? { ...level, right: window.innerWidth - at.box.left + GAP } : { ...level, left: at.box.right + GAP };
  const words = t(WORDS[tip]);
  return (
    <Layer from={at.el}>
      <div className={`el-first-tip${low ? " el-first-tip--low" : ""}`} role="status" aria-label={`${t("Tip")}: ${words}`} data-tip={tip} style={style}>
        <span className="el-first-tip__text">{words}</span>
        <button type="button" className="el-first-tip__close" aria-label={t("Close tip")} title={t("Close tip")} onClick={close}>
          <Icon icon={Icons.CloseIcon} />
        </button>
      </div>
    </Layer>
  );
}
