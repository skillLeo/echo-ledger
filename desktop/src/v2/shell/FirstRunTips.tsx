// UX-19: a few first-run tips, from the second time the app opens, one a session, each beside what it points at with
// its ×. Once closed (× or Esc), or once the person uses what it points at, it never shows again; one left open comes
// back the next run, in at most three sessions, and then the next one comes. 1 (PR-H01): Coach, "Interview or big
// meeting? Practice with Coach" (only while Coach is in the rail, Live Assist on). 2: Record, "More ways to
// record: voice note, import" (not for someone who can't record). 3: the avatar, "Your account, theme, zoom and settings
// are here". None while something is recorded: the tip waits. In the window's language.
import { useEffect, useId, useLayoutEffect, useState } from "react";
import { Icon, Icons } from "../components";
import { holdTips } from "../components/Tip";
import { t } from "../../i18n";
import { speak } from "../../lib/speak";
import { overPage } from "../../lib/overPage";

export type TipId = "coach" | "record" | "avatar";
/** The tips in the order they come, one a session: the interview and meeting coach first (PR-H01). */
export const TIPS: readonly TipId[] = ["coach", "record", "avatar"];
const WORDS: Record<TipId, string> = {
  coach: "Interview or big meeting? Practice with Coach",
  record: "More ways to record: voice note, import",
  avatar: "Your account, theme, zoom and settings are here",
};
/** What each points at, in the rail. */
const ANCHOR: Record<TipId, string> = { coach: '.el-rail__item[data-place="coach"]', record: ".el-rail__record", avatar: ".el-rail__me" };
/** What it points at's buttons: the anchor itself when it is one (Coach's rail item), else the ones inside it. */
const buttonsOf = (el: HTMLElement): HTMLElement[] => (el.matches("button") ? [el] : [...el.querySelectorAll<HTMLElement>("button")]);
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
 * skipped; `coach` false: Coach's is (the role and the flags are known after the window opens, so a session that chose
 * a skipped one chooses again).
 */
export function sessionTip({ canRecord = true, coach = false }: { canRecord?: boolean; coach?: boolean } = {}): TipId | null {
  if (!enabled) return null;
  try {
    const kept = read();
    const skip: TipId[] = [...(canRecord ? [] : ["record" as const]), ...(coach ? [] : ["coach" as const])];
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

/** The tip drawn this session: one more session it was shown in (a reload is the same one). True the first time. */
function tipSeen(tip: TipId): boolean {
  try {
    if (window.sessionStorage.getItem(SEEN_KEY) === tip) return false;
    window.sessionStorage.setItem(SEEN_KEY, tip);
  } catch {
    return false;
  }
  const kept = read();
  write({ ...kept, seen: { ...kept.seen, [tip]: (kept.seen[tip] ?? 0) + 1 } });
  return true;
}
/** How long after it is drawn its words are said (the window settled: the person hears the page first). */
const SAY_AFTER_MS = 300;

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
  /** Coach is in the rail (Live Assist is on): its tip comes first. */
  coach?: boolean;
  /** The avatar is in the rail (it is drawn once the account has answered): its tip waits for it. */
  avatar?: boolean;
  /** Something covers the rail's side (a small window's panel flyout): the tip waits until it closes. */
  covered?: boolean;
};

/**
 * This session's tip beside what it points at (the end side: right of the rail, left of it in right to left). It sits
 * right after the rail, so its × is the next Tab stop after it; what it points at and its × are described by its words,
 * and they are said once a session through the window's spoken region (lib/speak). Closed from the keyboard, focus goes
 * to what it pointed at. It waits while a small window's panel flyout covers the rail's side.
 */
export function FirstRunTips({ recording = false, canRecord = true, coach = false, avatar = true, covered = false }: Props) {
  const [tip, setTip] = useState<TipId | null>(null);
  const [at, setAt] = useState<{ el: HTMLElement; box: DOMRect } | null>(null);
  const textId = useId();
  useEffect(() => setTip(sessionTip({ canRecord, coach })), [canRecord, coach]);
  // Done elsewhere (a voice note or an import from the keys or a menu): gone at once.
  useEffect(() => {
    const l = () => setTip((now) => (now && read().done.includes(now) ? null : now));
    doneListeners.add(l);
    return () => {
      doneListeners.delete(l);
    };
  }, []);
  /** Closed for good; from the keyboard, focus goes to what it pointed at (the × it was on is gone). */
  const close = (byKeys: boolean) => {
    if (tip) tipDone(tip);
    if (byKeys && at) buttonsOf(at.el)[0]?.focus();
    setTip(null);
  };
  // Where it points, looked up again when the avatar is drawn and when the window changes size.
  useLayoutEffect(() => {
    if (!tip || recording || covered) {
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
  }, [tip, recording, covered, avatar]);
  const target = at?.el ?? null;
  useEffect(() => {
    if (!tip || !target) return;
    // Said once a session, a moment after it is drawn, through the window's spoken region (always there, so it is read).
    const first = tipSeen(tip);
    const saying = first ? window.setTimeout(() => speak(`${t("Tip")}: ${t(WORDS[tip])}`), SAY_AFTER_MS) : 0;
    // What it points at keeps its own tooltip back, and is described by the tip.
    holdTips(target);
    const described = buttonsOf(target).map((b) => {
      const before = b.getAttribute("aria-describedby");
      b.setAttribute("aria-describedby", [before, textId].filter(Boolean).join(" "));
      return [b, before] as const;
    });
    const finish = (focusTarget = false) => {
      tipDone(tip);
      if (focusTarget) buttonsOf(target)[0]?.focus();
      setTip(null);
    };
    // Using what it points at, by pointer or by key, is as good as closing it.
    const inside = (e: Event) => !!document.querySelector(ANCHOR[tip])?.contains(e.target as Node);
    const pressed = (e: PointerEvent) => {
      if (inside(e)) finish();
    };
    const keys = (e: KeyboardEvent) => {
      if ((e.key === "Enter" || e.key === " ") && inside(e)) finish();
    };
    // Esc is the tip's only once nothing else took it (a menu, a dialog, a flyout, a field: they run first and prevent
    // it); from its ×, focus goes back to what it pointed at.
    const esc = (e: KeyboardEvent) => {
      if (e.key !== "Escape" || e.defaultPrevented || theirs(e.target) || overPage()) return;
      const fromTip = e.target instanceof Element && !!e.target.closest(".el-first-tip");
      finish(fromTip);
    };
    document.addEventListener("pointerdown", pressed, true);
    document.addEventListener("keydown", keys, true);
    document.addEventListener("keydown", esc);
    return () => {
      window.clearTimeout(saying);
      holdTips(null);
      for (const [b, before] of described) {
        if (before) b.setAttribute("aria-describedby", before);
        else b.removeAttribute("aria-describedby");
      }
      document.removeEventListener("pointerdown", pressed, true);
      document.removeEventListener("keydown", keys, true);
      document.removeEventListener("keydown", esc);
    };
  }, [tip, target, textId]);
  if (!tip || !at) return null;
  const rtl = getComputedStyle(at.el).direction === "rtl";
  // Level with its middle; in the window's lower half (the avatar, at the rail's foot) its bottom with the bottom of
  // what it points at, so two lines never run off the window.
  const low = at.box.top + at.box.height / 2 > window.innerHeight / 2;
  const level = low ? { bottom: window.innerHeight - at.box.bottom } : { top: at.box.top + at.box.height / 2 };
  const style = rtl ? { ...level, right: window.innerWidth - at.box.left + GAP } : { ...level, left: at.box.right + GAP };
  const words = t(WORDS[tip]);
  return (
    <div className={`el-first-tip${low ? " el-first-tip--low" : ""}`} role="note" aria-label={t("Tip")} data-tip={tip} style={style}>
      <span className="el-first-tip__text" id={textId}>{words}</span>
      {/* A press by key is a click with no pointer (detail 0). */}
      <button type="button" className="el-first-tip__close" aria-label={t("Close tip")} aria-describedby={textId} title={t("Close tip")}
        onClick={(e) => close(e.detail === 0)}>
        <Icon icon={Icons.CloseIcon} />
      </button>
    </div>
  );
}
