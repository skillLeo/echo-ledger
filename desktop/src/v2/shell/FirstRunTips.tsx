// UX-19: at most three first-run tips in the whole app, two of them here (the phone has the third, its centre button):
// from the second time the app opens, one a session, each beside what it points at with its ×. Once closed (× or Esc),
// or once the person uses what it points at, it never shows again; one left open comes back the next run, in at most
// three sessions, and then the next one comes. 1: Record, "More ways to record: voice note, import" (not for someone who
// can't record: the avatar's comes first). 2: the avatar, "Your account, theme, zoom and settings are here". None while
// something is recorded: the tip waits. In the window's language.
import { useEffect, useId, useLayoutEffect, useState } from "react";
import { Icon, Icons } from "../components";
import { holdTips } from "../components/Tip";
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
/** The app's opens, the tips done and how many sessions each was shown in, on this computer. */
const KEY = "echoledger-first-run-tips";
/** This session's tip ("" for none): a reload is the same session, so it is counted once. */
const SESSION_KEY = "echoledger-first-run-tip";
/** The tip this session has shown, so a session counts once however often it is drawn. */
const SEEN_KEY = "echoledger-first-run-tip-seen";
/** A tip neither closed nor used is shown in this many sessions, then the next one comes (the phone's tip 3 too). */
export const SHOWINGS = 3;
/** The gap between a tip and what it points at. */
const GAP = 8;

type Kept = { opens: number; done: TipId[]; seen: Partial<Record<TipId, number>> };

/** The tip for a session (pure): none on the first open; then the first not over yet. */
export function nextTip(opens: number, over: readonly TipId[]): TipId | null {
  if (opens < 2) return null;
  return TIPS.find((tip) => !over.includes(tip)) ?? null;
}

const isTip = (value: unknown): value is TipId => TIPS.includes(value as TipId);
const read = (): Kept => {
  try {
    const kept = JSON.parse(window.localStorage.getItem(KEY) ?? "null") as Partial<Kept> | null;
    const seen: Kept["seen"] = {};
    for (const tip of TIPS) {
      const n = Number(kept?.seen?.[tip]);
      if (n > 0) seen[tip] = n;
    }
    return { opens: Number(kept?.opens) || 0, done: Array.isArray(kept?.done) ? kept.done.filter(isTip) : [], seen };
  } catch {
    return { opens: 0, done: [], seen: {} };
  }
};
const write = (kept: Kept) => {
  try {
    window.localStorage.setItem(KEY, JSON.stringify(kept));
  } catch {
    // Nowhere to keep it: no tip is counted or closed for good.
  }
};
/** The tips over for good: closed, used, or shown in SHOWINGS sessions. */
const over = (kept: Kept): TipId[] => TIPS.filter((tip) => kept.done.includes(tip) || (kept.seen[tip] ?? 0) >= SHOWINGS);

let enabled = true;
/** Tests: no tip unless a test turns them on (vitest.setup.ts turns them off before each), so no other test meets one. */
export function firstRunTipsForTests(on: boolean) {
  enabled = on;
}

/**
 * This session's tip: the open is counted once a session, and the tip chosen then. `canRecord` false: Record's tip is
 * skipped (the role is known after the window opens, so a session that chose Record's chooses again).
 */
export function sessionTip({ canRecord = true }: { canRecord?: boolean } = {}): TipId | null {
  if (!enabled) return null;
  try {
    const kept = read();
    const skip: TipId[] = canRecord ? [] : ["record"];
    const chosen = window.sessionStorage.getItem(SESSION_KEY);
    if (chosen !== null) {
      if (!isTip(chosen) || kept.done.includes(chosen)) return null;
      if (!skip.includes(chosen)) return chosen;
      const again = nextTip(kept.opens, [...over(kept), ...skip]);
      window.sessionStorage.setItem(SESSION_KEY, again ?? "");
      return again;
    }
    const opened = { ...kept, opens: kept.opens + 1 };
    write(opened);
    const tip = nextTip(opened.opens, [...over(opened), ...skip]);
    window.sessionStorage.setItem(SESSION_KEY, tip ?? "");
    return tip;
  } catch {
    return null;
  }
}

/** The tip drawn this session: one more session it was shown in (a reload is the same one). */
function tipSeen(tip: TipId) {
  try {
    if (window.sessionStorage.getItem(SEEN_KEY) === tip) return;
    window.sessionStorage.setItem(SEEN_KEY, tip);
  } catch {
    return;
  }
  const kept = read();
  write({ ...kept, seen: { ...kept.seen, [tip]: (kept.seen[tip] ?? 0) + 1 } });
}

const doneListeners = new Set<() => void>();
/** A tip closed, or what it points at used (here, or by its keys or a menu): never shown again. */
export function tipDone(tip: TipId) {
  if (!enabled) return;
  const kept = read();
  if (!kept.done.includes(tip)) write({ ...kept, done: [...kept.done, tip] });
  doneListeners.forEach((l) => l());
}

/** A key that belongs to what has the focus: a field, a dialog, a menu or a list (Esc closes those, not the tip). */
const theirs = (target: EventTarget | null) =>
  target instanceof HTMLElement && (target.isContentEditable || ["INPUT", "TEXTAREA", "SELECT"].includes(target.tagName)
    || !!target.closest('[role="dialog"], [role="alertdialog"], [role="menu"], [role="listbox"]'));

type Props = {
  /** Something is recorded: no tip now; it comes back when the recording ends. */
  recording?: boolean;
  /** The person can record; if not, the avatar's tip comes instead of Record's. */
  canRecord?: boolean;
  /** The avatar is in the rail (it is drawn once the account has answered): its tip waits for it. */
  avatar?: boolean;
};

/**
 * This session's tip beside what it points at (the end side: right of the rail, left of it in right to left). It sits
 * right after the rail, so its × is the next Tab stop after it; what it points at is described by its words, and they
 * are said once, through a polite region already there.
 */
export function FirstRunTips({ recording = false, canRecord = true, avatar = true }: Props) {
  const [tip, setTip] = useState<TipId | null>(null);
  const [at, setAt] = useState<{ el: HTMLElement; box: DOMRect } | null>(null);
  const [said, setSaid] = useState("");
  const textId = useId();
  useEffect(() => setTip(sessionTip({ canRecord })), [canRecord]);
  // Done elsewhere (a voice note or an import from the keys or a menu): gone at once.
  useEffect(() => {
    const l = () => setTip((now) => (now && read().done.includes(now) ? null : now));
    doneListeners.add(l);
    return () => {
      doneListeners.delete(l);
    };
  }, []);
  const close = () => {
    if (tip) tipDone(tip);
    setTip(null);
  };
  // Where it points, looked up again when the avatar is drawn and when the window changes size.
  useLayoutEffect(() => {
    if (!tip || recording) {
      setAt(null);
      return;
    }
    const place = () => {
      const el = document.querySelector<HTMLElement>(ANCHOR[tip]);
      setAt(el ? { el, box: el.getBoundingClientRect() } : null);
    };
    place();
    window.addEventListener("resize", place);
    return () => window.removeEventListener("resize", place);
  }, [tip, recording, avatar]);
  const target = at?.el ?? null;
  useEffect(() => {
    if (!tip || !target) return;
    tipSeen(tip);
    // What it points at keeps its own tooltip back, and is described by the tip.
    holdTips(target);
    const described = [...target.querySelectorAll("button")].map((b) => {
      const before = b.getAttribute("aria-describedby");
      b.setAttribute("aria-describedby", [before, textId].filter(Boolean).join(" "));
      return [b, before] as const;
    });
    // Said after it is drawn, into the region already there (a region drawn with its words in is often not read).
    const frame = requestAnimationFrame(() => setSaid(`${t("Tip")}: ${t(WORDS[tip])}`));
    const finish = () => {
      tipDone(tip);
      setTip(null);
    };
    // Using what it points at, by pointer or by key, is as good as closing it.
    const inside = (e: Event) => !!document.querySelector(ANCHOR[tip])?.contains(e.target as Node);
    const pressed = (e: PointerEvent) => {
      if (inside(e)) finish();
    };
    const keys = (e: KeyboardEvent) => {
      if ((e.key === "Enter" || e.key === " ") && inside(e)) finish();
      else if (e.key === "Escape" && !theirs(e.target)) finish();
    };
    document.addEventListener("pointerdown", pressed, true);
    document.addEventListener("keydown", keys, true);
    return () => {
      cancelAnimationFrame(frame);
      holdTips(null);
      for (const [b, before] of described) {
        if (before) b.setAttribute("aria-describedby", before);
        else b.removeAttribute("aria-describedby");
      }
      document.removeEventListener("pointerdown", pressed, true);
      document.removeEventListener("keydown", keys, true);
      setSaid("");
    };
  }, [tip, target, textId]);
  // The region is there from the start of a session with a tip, so its words, added later, are read.
  const region = tip ? <span className="el-visually-hidden" aria-live="polite" data-testid="first-tip-said">{said}</span> : null;
  if (!tip || !at) return region;
  const rtl = getComputedStyle(at.el).direction === "rtl";
  // Level with its middle; in the window's lower half (the avatar, at the rail's foot) its bottom with the bottom of
  // what it points at, so two lines never run off the window.
  const low = at.box.top + at.box.height / 2 > window.innerHeight / 2;
  const level = low ? { bottom: window.innerHeight - at.box.bottom } : { top: at.box.top + at.box.height / 2 };
  const style = rtl ? { ...level, right: window.innerWidth - at.box.left + GAP } : { ...level, left: at.box.right + GAP };
  const words = t(WORDS[tip]);
  return (
    <>
      {region}
      <div className={`el-first-tip${low ? " el-first-tip--low" : ""}`} role="note" aria-label={t("Tip")} data-tip={tip} style={style}>
        <span className="el-first-tip__text" id={textId}>{words}</span>
        <button type="button" className="el-first-tip__close" aria-label={t("Close tip")} title={t("Close tip")} onClick={close}>
          <Icon icon={Icons.CloseIcon} />
        </button>
      </div>
    </>
  );
}
