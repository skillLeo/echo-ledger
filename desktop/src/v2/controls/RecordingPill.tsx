// The recording pill, one layout for every recording (a voice note, a WhatsApp call, a Meet call): collapsed it reads
// "● 1:40  Muneeb · WhatsApp"; a hover of 300 ms or a press opens its controls, Pause, Stop and save, Captions, Capture
// screen now (calls and meetings) and More; a voice note has Pause, Stop and More only. It closes 1.5 s after the
// pointer leaves and at once on a click outside or Esc, never while its menu is open or the keyboard is inside it. More holds the call's choice (Transcribe this call or
// Save audio only), Show captions, Capture screen now, Capture slides automatically, Hide from screen shares › and, last
// and red, Stop and delete. Every button says its name and shortcut. Paused: an amber dot and "Paused". With "At the
// start of the call", "Recording this call · Don't record" shows under the pill for 5 s. Media controls never mirror.
// The window never takes focus, so everything works on click; [data-hit] marks what the core keeps clickable.
import { useEffect, useLayoutEffect, useRef, useState, type CSSProperties, type FocusEvent, type PointerEvent } from "react";
import { PILL_STORAGE } from "../../lib/storage";
import { listen } from "@tauri-apps/api/event";
import { CLOSED, expansion, prefersReducedMotion, shrinkDelay, timerFor, type Expansion, type ExpansionEvent } from "../../views/pill/expansion";
import { api, type CallChoice, type HideFor, type PillAnchor, type PinnedWindow, type ScreenHoldReason, type ShareWindows, type WindowShareView } from "../../lib/ipc";
import { ShareLine, ShareToggle } from "../../components/ShareVisibility";
import { CutName } from "../../components/CutName";

/** How long the line stays under the pill after its lock is pressed (CA-A4: the pill is too small for one). */
export const SHARE_LINE_MS = 2000;
import { aroundName, sourceLabel } from "../../lib/controls";
import { CALL_WORDS, PILL_MENU, REMINDER_WORDS } from "../../lib/callChoice";
import { assistantName } from "../../lib/assistantName";
import { t, tc, useLanguage } from "../../i18n";
import { Button, Icons } from "../components";
import { TIP_DELAY_MS } from "../components/Tip";
import { MoreIcon, PauseIcon, PlayIcon } from "../components/icons";
import { StopIcon } from "../../components/ControlIcons";

export type PillModel = {
  /** "02:14" */
  elapsed: string;
  /** Who or what the call is with ("Omar", "WhatsApp"). */
  name: string;
  paused: boolean;
  captions: boolean;
  /** The language chip ("Auto", "UR+EN"). */
  language: string;
  /** Screen moments: null while they are off for this recording; `reason` says why they wait ("permission": macOS
   * has not allowed Screen Recording, so Capture screen now asks for it). */
  screens: { on: boolean; count: number; reason?: ScreenHoldReason | null } | null;
  /** A problem, as one calm line in place of the name and never the system's own words: a control that failed
   * ("Couldn't pause", Retry beside it), or what the recording is missing right now, which the app deals with on its
   * own (a lost device it keeps reopening, the other side not heard). */
  /** `detail`: the whole line when `text` is its few words for the closed pill (on hover and for screen readers). */
  /** `click`: a control the person pressed failed (not what the recording misses): with the Live Assist button it is a
   * short row under the pill rather than in the face. */
  /** `kind`: what the recording misses, said as a short status with its icon beside a call's Live Assist button
   * (`no_sound`: no sound from the other side, this computer or any device; `mic`: the microphone). */
  problem?: { text: string; retry: boolean; detail?: string; click?: boolean; kind?: "no_sound" | "mic" } | null;
  /** A word from the core in place of the name for a moment ("Voice note saved"). */
  notice?: string | null;
  /** A passing line under the closed pill while nothing else is there, never a warning and nothing to press: their voice
   * moved to the device the call app plays on (Windows 10; the core's line in the window's language and the device's name
   * as it says it, for its 3 s), or, with `mic`, a microphone that changed or a Bluetooth one (beside the microphone).
   * Too long for the row, the name is cut, never the sentence. */
  news?: { text: string; name?: string | null; mic?: boolean } | null;
  /** A call (the menu offers Transcribe this call and Save audio only); false for a voice note. */
  call?: boolean;
  /** Chosen on the menu during this call. */
  choice?: CallChoice | null;
  /** What happens when nothing is chosen (the person's "After a call"; a voice note is transcribed): its radio dot. */
  defaultChoice?: CallChoice | null;
  /** Which of Hide from screen shares' times is in force ("other": a time only Settings offers); null while not hiding. */
  shareHide?: "minutes15" | "hour1" | "until_quit" | "until_off" | "other" | null;
  /** The pill's own screen-share state (CA-A4, with `ca_privacy_v2`): its lock, a dashed outline while private. */
  share?: WindowShareView | null;
  /** With `ca_privacy_v2` (V23-11): the four windows in screen shares, for More's Show in screen shares ›. */
  shareWindows?: ShareWindows | null;
  /** "Recording this call · Don't record" (its first 5 s, "At the start of the call"). */
  banner?: boolean;
  /** "Let them know you're recording" with OK (PR-H07), after the banner. */
  reminder?: boolean;
  /** "Capture slides automatically" for this meeting's app (MOM-01); on unless turned off. */
  screensAuto?: boolean;
  /** Stop and save was pressed: "Saving…" until the recording is kept, nothing to press. */
  saving?: boolean;
  /** The keys of Stop and save, Capture screen now and Captions as this computer writes them ("⌃⌥⌘M"); none when unset. */
  shortcuts?: { stop?: string; capture?: string; captions?: string };
  /** A Live Assist session runs and its card is hidden: More offers "Show Live Assist card" (PILL-06). */
  assistHidden?: boolean;
  /** A call records and no Live Assist runs (Live Assist on): More offers "Get help on this call", with no prep. */
  assistHelp?: boolean;
  /** A call records and Live Assist is on for the person: the Live Assist button shows after the face for the whole call
   * (its sparkle and its name), one click to the card. */
  assistButton?: boolean;
  /** A Live Assist session runs: the button shows its card (else it starts Live Assist on this call). Only its tip changes. */
  assistRunning?: boolean;
  /** Live Assist is starting (this click, or the captions' button): the button says it is busy and a click does nothing. */
  assistBusy?: boolean;
  /** The session runs and its words of the call are on their way (CA-A9): the tip says "Starting…"; a click works. */
  assistStreamStarting?: boolean;
  /** What the system keeps out of this recording (2.0.6): the short line, its full sentence, and whether the other side
   * isn't being recorded (Open System Settings and Try again, never dismissed) or only not heard (dismissable). */
  /** `waits`: the other side joins by itself, so there is nothing to press. */
  warning?: { text: string; sentence: string; notRecorded: boolean; waits?: boolean } | null;
  /** The account's storage while recording (STO-C): "Storage almost full" or "Storage full" beside the name. */
  storage?: "urgent" | "full" | null;
};

export type PillActions = {
  onCaptions: () => void;
  onPause: () => void;
  onStop: () => void;
  onScreens: () => void;
  onCapture: () => void;
  /** The menu's "Capture slides automatically", switched for this meeting's app. */
  onAutoSlides?: (on: boolean) => void;
  /** macOS without Screen Recording: "Allow screen capture" opens its System Settings page. */
  onAllowScreens?: () => void;
  onLanguage: () => void;
  /** The menu's choice; `delete` is Stop and delete (also the banner's Don't record). */
  onChoice: (choice: CallChoice) => void;
  /** Hide from screen shares ›: one of the menus' times; null: Stop hiding. */
  onHideFromShares?: (choice: HideFor | null) => void;
  /** The pill's own lock: private or visible in screen shares (CA-A4). */
  onShareToggle?: () => void;
  /** Show in screen shares › one of the four windows (V23-11): its own switch. */
  onShareWindow?: (which: PinnedWindow, shown: boolean) => void;
  /** Retry, beside a failed control's line: that control again. */
  onRetry?: () => void;
  /** The warning row's actions. */
  onOpenSettings?: () => void;
  onRetrySystem?: () => void;
  onDismissWarning?: () => void;
  /** More › Show Live Assist card. */
  onShowAssist?: () => void;
  /** More › Get help on this call: Live Assist on this recording, no prep. */
  onAssistNow?: () => void;
  /** The Live Assist button: the running session's card, or Live Assist started on this call. */
  onAssist?: () => void;
  /** The reminder's OK. */
  onReminderDone?: () => void;
};

/** Who and where, as the pill names a recording: the person, then the app ("Muneeb · WhatsApp"); the app alone; "Voice
 * note" for a note, "Recording" when the app is not known. */
export function pillLabel(r: { callerName?: string | null; sourceApp?: string | null; mode?: string | null }): string {
  if (r.mode === "voice_note" || r.mode === "mic_note" || r.sourceApp === "voice_note") return "Voice note";
  const app = !r.sourceApp || r.sourceApp === "other" ? null : sourceLabel(r.sourceApp);
  const caller = r.callerName?.trim();
  if (caller) return app ? `${caller} · ${app}` : caller;
  return app ?? "Recording";
}

/** Why screens wait while they are on, after the screens button's name (the core's hold reasons), short enough for one
 * line of the pill's 352 px window. */
function screensWait(reason: Exclude<ScreenHoldReason, "you">): string {
  switch (reason) {
    case "recording_paused": return t("Paused with the recording");
    case "minimised": return t("Paused: meeting window hidden");
    case "no_window": return t("Waiting for the meeting window");
    case "excluded_app": return t("Paused: an excluded app is showing");
    case "permission": return t("Paused: allow Screen Recording");
    case "starting": return t("Starting…");
  }
}

/**
 * The pill's screens button (SCR-01): on unless turned off for this recording (by its default, or in the pill: the
 * core's "you"). Its name says what a press does; its tip adds how many screens this recording kept, or, while screens
 * wait, why (an excluded app, the permission…), on one line of the pill's window.
 */
export function screensButton(screens: NonNullable<PillModel["screens"]>): { on: boolean; name: string; tip: string } {
  const reason = screens.reason ?? null;
  const on = reason !== "you";
  const name = on ? t("Turn screens off") : t("Turn screens on");
  const why = reason && reason !== "you" && !screens.on ? screensWait(reason) : null;
  return { on, name, tip: `${name} · ${why ?? tc(":count screen kept|:count screens kept", screens.count)}` };
}

/** Urdu words in a tooltip get the Urdu face and size (the pill's own words stay as they are). */
const urduText = (text: string) => /[\u0600-\u06FF]/.test(text);

/** A control's tooltip: its name, and its key when it has one. */
const withKey = (name: string, key?: string) => (key ? `${name} (${key})` : name);

/** Show in screen shares' windows, named as the tray and the menu bar name them (V23-11). */
const SHARE_WINDOW_WORDS: Record<PinnedWindow, string> = { main: "Main window", pill: "Recording controls", captions: "Captions", card: "Assistant card" };

/** Hide from screen shares' times, as the menu bar's and the tray's. */
const HIDE_TIMES: { kind: "minutes15" | "hour1" | "until_quit" | "until_off"; label: string }[] = [
  { kind: "minutes15", label: "For 15 minutes" },
  { kind: "hour1", label: "For 1 hour" },
  { kind: "until_quit", label: "Until I quit" },
  { kind: "until_off", label: "Until I turn it off" },
];

/**
 * The pill's own tooltips (the look and the 500 ms of the app's tooltips): a window that never takes focus may never
 * show a `title`. Under the control, or over it when the pill opens upwards; held to the window's side the control is on.
 */
function useTooltip() {
  const [tip, setTip] = useState<{ text: string; box: DOMRect; el?: HTMLElement } | null>(null);
  // The button under it can change its name meanwhile (Pause becomes Resume): the tooltip says the name it has now.
  useLayoutEffect(() => {
    const now = tip?.el?.getAttribute("data-tip");
    if (tip && now && now !== tip.text) setTip({ ...tip, text: now });
  });
  const timer = useRef(0);
  /** A press focuses its button as well: the tooltip shows at once for the keyboard's focus, never for a click. */
  const pressed = useRef(false);
  useEffect(() => () => window.clearTimeout(timer.current), []);
  const hide = () => {
    window.clearTimeout(timer.current);
    setTip(null);
  };
  const tipFor = (text: string) => ({
    "data-tip": text,
    onPointerEnter: (e: PointerEvent<HTMLElement>) => {
      const el = e.currentTarget;
      window.clearTimeout(timer.current);
      timer.current = window.setTimeout(() => setTip({ text, box: el.getBoundingClientRect(), el }), TIP_DELAY_MS);
    },
    onPointerLeave: hide,
    onPointerDown: () => {
      pressed.current = true;
      hide();
    },
    onFocus: (e: FocusEvent<HTMLElement>) => {
      if (!pressed.current) setTip({ text, box: e.currentTarget.getBoundingClientRect(), el: e.currentTarget });
    },
    onBlur: () => {
      pressed.current = false;
      hide();
    },
    "aria-describedby": tip?.text === text || tip?.el?.getAttribute("data-tip") === text ? "el-pill-tip" : undefined,
  });
  return { tip, tipFor, hide };
}

/** Where the pill's tooltip goes (pure): under its control (over it when the pill opens upwards), from the control's
 * start in the window's left half and to its end in the right half, so it is never cut by the window's side. */
export function tipPlace(box: { left: number; right: number; top: number; bottom: number; width: number }, up: boolean, windowWidth: number): CSSProperties {
  const gap = 4;
  const side = box.left + box.width / 2 < windowWidth / 2 ? { left: box.left } : { right: windowWidth - box.right };
  return up ? { ...side, top: box.top - gap, translate: "0 -100%" } : { ...side, top: box.bottom + gap, translate: "0 0" };
}

/** How long the pill marks a kept screen (the flash, or the still highlight under Reduce motion). */
export const CAPTURE_MARK_MS = 1200;

/**
 * `screens:captured {count}` from the core: the latest kept screen, for the pill's mark. The mark is one short flash
 * (never a loop); under Reduce motion it is a still highlight instead (CSS), for the same time.
 */
export function useScreenCaptured(): { count: number; seq: number } | null {
  const [captured, setCaptured] = useState<{ count: number; seq: number } | null>(null);
  useEffect(() => {
    let live = true;
    const un = listen<{ count: number }>("screens:captured", (e) => {
      if (live) setCaptured((c) => ({ count: e.payload?.count ?? 0, seq: (c?.seq ?? 0) + 1 }));
    });
    return () => {
      live = false;
      void un.then((f) => f()).catch(() => undefined);
    };
  }, []);
  return captured;
}

export function RecordingPill({ model, actions, defaultOpen = false, onMenu, beforeOpen, onPrepare, anchor }: {
  model: PillModel;
  actions: PillActions;
  defaultOpen?: boolean;
  /** The menu opened or closed (the window grows only while it shows; it shrinks after the collapse animation). */
  onMenu?: (open: boolean) => void;
  /** Grows the window before the menu is drawn, so it is never clipped for a frame. */
  beforeOpen?: () => Promise<unknown>;
  /** The pointer came onto the pill, or it is about to open: where it opens towards is asked for now. */
  onPrepare?: () => Promise<unknown> | void;
  anchor?: PillAnchor | null;
}) {
  const [ex, setEx] = useState<Expansion>(() => (defaultOpen ? { ...CLOSED, open: true, menu: true, clicked: true } : CLOSED));
  const dispatch = (event: ExpansionEvent) => setEx((state) => expansion(state, event));
  /** A call's Live Assist button shows: the controls open on a click only, never on a hover, since they take its place
   * (a pointer crossing the face to reach it would otherwise find Stop there). */
  const assistShown = model.call !== false && !!model.assistButton && !model.saving;
  const clickOnly = useRef(assistShown);
  clickOnly.current = assistShown;
  /** The controls, and More's menu. */
  const { open, menu: more } = ex;
  /** More's "Hide from screen shares" choices, in place of its list. */
  const [shares, setShares] = useState(false);
  /** The line under the pill for a moment after its lock was pressed. */
  const [shareSaid, setShareSaid] = useState(false);
  useEffect(() => {
    if (!shareSaid) return;
    const timer = window.setTimeout(() => setShareSaid(false), SHARE_LINE_MS);
    return () => window.clearTimeout(timer);
  }, [shareSaid, model.share?.shown]);
  const reportMenu = useRef(onMenu);
  reportMenu.current = onMenu;
  const onPrepareRef = useRef(onPrepare);
  onPrepareRef.current = onPrepare;
  // The hover before it opens, or the time away before it closes.
  useEffect(() => {
    const wait = timerFor(ex);
    if (!wait || (wait.event.type === "hovered" && clickOnly.current)) return;
    const timer = window.setTimeout(() => setEx((state) => expansion(state, wait.event)), wait.after);
    return () => window.clearTimeout(timer);
  }, [ex]);
  // Esc is read by the core while the controls show, however they opened (a hover, a click, the menu); never while closed.
  // Said on mount too: a page opened again starts closed, whatever an earlier one last said.
  const toldOpen = useRef<boolean | null>(null);
  useEffect(() => {
    if (open === toldOpen.current) return;
    toldOpen.current = open;
    void api.pillControls(open).catch(() => undefined);
  }, [open]);
  useEffect(() => () => {
    if (toldOpen.current) void api.pillControls(false).catch(() => undefined);
  }, []);
  // The page sees the pointer only while the window takes it: the core says when it comes and goes, and when a press
  // lands anywhere outside the pill (the window never takes focus, so it hears of no other click).
  useEffect(() => {
    let live = true;
    const subscriptions = [
      listen<boolean>("pill:pointer", (e) => {
        if (!live) return;
        if (e.payload) void onPrepareRef.current?.();
        setEx((state) => expansion(state, { type: e.payload ? "enter" : "leave" }));
      }),
      listen("pill:outside", () => {
        if (live) setEx((state) => expansion(state, { type: "outside" }));
      }),
      // Esc, read by the core while the controls or the menu show (its window never has the keyboard).
      listen("pill:escape", () => {
        if (live) setEx((state) => expansion(state, { type: "escape" }));
      }),
    ];
    return () => {
      live = false;
      subscriptions.forEach((un) => void un.then((f) => f()).catch(() => undefined));
    };
  }, []);
  // The menu leaves with a short animation, then the window gives the room back (at once under Reduce motion).
  const [closingMenu, setClosingMenu] = useState(false);
  const shownMenu = useRef(more);
  useEffect(() => {
    if (more) {
      shownMenu.current = true;
      setClosingMenu(false);
      reportMenu.current?.(true);
      return;
    }
    if (!shownMenu.current) {
      reportMenu.current?.(false);
      return;
    }
    shownMenu.current = false;
    const delay = shrinkDelay(prefersReducedMotion());
    if (delay === 0) {
      setShares(false);
      reportMenu.current?.(false);
      return;
    }
    setClosingMenu(true);
    const timer = window.setTimeout(() => {
      setClosingMenu(false);
      setShares(false);
      reportMenu.current?.(false);
    }, delay);
    return () => window.clearTimeout(timer);
  }, [more]);
  const captured = useScreenCaptured();
  // The screens button's words follow the main window's language.
  useLanguage();
  const { tip, tipFor, hide: hideTip } = useTooltip();
  // A tooltip longer than the room on its side (the screens button's reason, SCR-01) is moved back inside the window.
  const tipEl = useRef<HTMLSpanElement>(null);
  useLayoutEffect(() => {
    const el = tipEl.current;
    if (!el) return;
    const keepInside = () => {
      el.style.transform = "";
      const box = el.getBoundingClientRect();
      const edge = 4;
      const shift = box.left < edge ? edge - box.left : box.right > window.innerWidth - edge ? window.innerWidth - edge - box.right : 0;
      if (shift) el.style.transform = `translateX(${shift}px)`;
    };
    keepInside();
    // Measured again when its width changes (the Urdu face arriving after the first frame).
    if (typeof ResizeObserver === "undefined") return;
    const watch = new ResizeObserver(keepInside);
    watch.observe(el);
    return () => watch.disconnect();
  }, [tip]);
  // A tooltip goes with its control: when the controls close, or "Saving…" takes their place (no pointer leaves a
  // button that is gone).
  const controlsShown = open && !model.saving;
  // The controls open with the pill's face where it was (its start kept, so a click that opened them lands on no button):
  // they grow towards its end, or towards the middle where the window has no room. While they show, the pill keeps its
  // buttons' end and its face at least as wide as it opened: a line that comes in the name's place (a lost microphone,
  // Paused, a failed control) makes it grow away from both, and Retry comes before the face, never where it was. At the
  // window's edge the line gives way with an ellipsis instead. Closed, it is placed as before.
  const pillRef = useRef<HTMLDivElement>(null);
  const faceRef = useRef<HTMLButtonElement>(null);
  const closedAt = useRef<DOMRect | null>(null);
  // Held from the controls' opening until they close, "Saving…" included: a Stop that fails brings them back where they
  // were, with Retry before the face, so nothing has moved under the pointer.
  const [pinned, setPinned] = useState<{ end: number; face: number; width: number } | null>(null);
  useLayoutEffect(() => {
    if (!open && pillRef.current) closedAt.current = pillRef.current.getBoundingClientRect();
  });
  useLayoutEffect(() => {
    const pill = pillRef.current;
    const room = pill?.parentElement?.parentElement;
    const box = pill?.getBoundingClientRect();
    setPinned(open && box && room
      ? { end: heldEnd(closedAt.current, box, room), face: faceRef.current?.getBoundingClientRect().width ?? 0, width: box.width }
      : null);
  }, [open]);
  useEffect(() => {
    if (!controlsShown) hideTip();
  }, [controlsShown]);
  const [marked, setMarked] = useState(false);
  useEffect(() => {
    if (!captured) return;
    setMarked(true);
    const timer = window.setTimeout(() => setMarked(false), CAPTURE_MARK_MS);
    return () => window.clearTimeout(timer);
  }, [captured]);
  // Escape closes the menu and the controls at once (when the window has the keyboard, as in a browser).
  useEffect(() => {
    if (!open && !more) return;
    const onKey = (e: KeyboardEvent) => {
      if (e.key === "Escape") close();
    };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [open, more]);
  const close = () => dispatch({ type: "escape" });
  // Stop and save was pressed: nothing to press while it saves, and the window gives back the menu's room. The controls
  // stay open behind "Saving…": a Stop that fails brings them back where they were.
  useEffect(() => {
    if (model.saving) dispatch({ type: "menu", open: false });
  }, [model.saving]);
  const enter = () => {
    void onPrepareRef.current?.();
    dispatch({ type: "enter" });
  };
  const stackClass = `el-pill-stack${anchor?.up ? " el-pill-stack--up" : ""}${anchor && anchor.side !== "centre" ? ` el-pill-stack--${anchor.side}` : ""}${pinned ? " el-pill-stack--held" : ""}`;
  /** What a click on the pill does now: closes controls a click opened (or its menu), else opens or keeps them. */
  const hides = open && (ex.clicked || more);
  const clickSays = hides ? t("Hide the controls") : open ? t("Keep the controls open") : t("Show the controls");
  const press = () => {
    if (open || !onPrepareRef.current) {
      dispatch({ type: "click" });
      return;
    }
    // Where it opens towards first, then it is drawn: it grows towards the middle of the screen from the first frame.
    void Promise.resolve(onPrepareRef.current())
      .catch(() => undefined)
      .finally(() => dispatch({ type: "click" }));
  };
  const status = model.paused ? t("Paused :time", { time: model.elapsed }) : t("Recording :time", { time: model.elapsed });
  // A problem's line in the window's language (the pill's own lines from the catalogue; the core's come translated).
  // With the Live Assist button the face keeps one width whatever it says, so the button never leaves the pointer: what
  // the recording misses is a short status with its icon in the name's place ("No sound", "Check mic"), never a sentence
  // cut short; the sentence is its tooltip and its name for a screen reader. A control that failed is a short row under
  // the pill with Retry, inside the closed window (the window never grows for a line that lasts seconds); with a warning
  // under the pill it is a status in the face too ("Didn't work"), the warning keeping the one row.
  // The row only when nothing else is under the pill (a warning, More's menu, the start banner, the reminder): the window
  // has room for one thing there.
  const problemBelow = assistShown && !!model.problem?.click && !model.warning && !model.saving && !more && !closingMenu && !model.banner && !model.reminder;
  const problemText = model.problem && !problemBelow ? t(model.problem.text) : null;
  const problemWhole = model.problem && !problemBelow ? t(model.problem.detail ?? model.problem.text) : null;
  const belowText = problemBelow && model.problem ? t(model.problem.text) : null;
  const belowWhole = problemBelow && model.problem ? t(model.problem.detail ?? model.problem.text) : null;
  /** The short status in the name's place beside the Live Assist button: its words and its icon. */
  type Said = { word: string; Icon: typeof Icons.CheckIcon };
  const statusOf = (kind: "no_sound" | "mic" | "failed"): Said => kind === "no_sound" ? { word: t("No sound"), Icon: Icons.SoundOffIcon }
    : kind === "mic" ? { word: t("Check mic"), Icon: Icons.MicOffIcon } : { word: t("Didn't work"), Icon: Icons.WarningIcon };
  // The storage words are the same on both apps (STO-C, i18n/overrides.ts): PILL_STORAGE's, in the window's language.
  const storageOf = (level: "urgent" | "full"): Said => ({ word: t(PILL_STORAGE[level]), Icon: Icons.StorageIcon });
  const noticeOf = (words: string): Said => ({ word: words, Icon: Icons.CheckIcon });
  const faceStatus = assistShown && problemText && !model.saving ? statusOf(model.problem?.kind ?? (model.problem?.click ? "failed" : "mic")) : null;
  /** Everything the face can say beside the Live Assist button, whole: the widest sets the face's one width. */
  const slotWords: Said[] = [statusOf("no_sound"), statusOf("mic"), statusOf("failed"), storageOf("urgent"), storageOf("full"), noticeOf(t("Voice note saved")), noticeOf(t("Recording saved"))];
  const said = ({ word, Icon }: Said) => <><Icon aria-hidden="true" /><span lang={urduText(word) ? "ur" : undefined}>{word}</span></>;
  const retryWord = t("Try again");
  const screens = model.screens ? screensButton(model.screens) : null;
  const call = model.call !== false;
  const keys = model.shortcuts ?? {};
  // The Live Assist button: the same words for the whole call, so it never changes width; its tip says what a click does.
  const assistWord = t("Live Assist");
  const assistTip = model.assistBusy || model.assistStreamStarting ? t("Starting…") : model.assistRunning ? t("Show Live Assist card") : t("Get help on this call");
  const assistTipProps = tipFor(assistTip);
  /** A menu item runs and the pill closes. */
  const pick = (run: () => void) => () => {
    close();
    run();
  };
  const choose = (choice: CallChoice) => pick(() => actions.onChoice(choice))();
  /** More: the window grows for the menu first, so it is never clipped for a frame. It always opens on its own list. */
  const toggleMore = () => {
    const openMore = () => {
      setShares(false);
      dispatch({ type: "menu", open: true });
    };
    if (more) dispatch({ type: "menu", open: false });
    else if (beforeOpen) void beforeOpen().catch(() => undefined).finally(openMore);
    else openMore();
  };
  const choices = PILL_MENU.filter((m) => m.choice !== "delete");
  /** The choice that will happen: the person's, else their setting's (a voice note: Transcribe). */
  const chosen = model.choice ?? model.defaultChoice ?? null;
  const hiding = model.shareHide ?? null;
  const hideFor = (choice: HideFor | null) => pick(() => actions.onHideFromShares?.(choice));
  /** "Capture slides automatically": on unless turned off for this meeting's app. */
  const auto = model.screensAuto !== false;

  // More's list, or its "Hide from screen shares" choices: drawn while it shows, and once more as it leaves.
  const menuBody = (
    <>
      {shares && model.shareWindows ? (
        // V23-11, with ca_privacy_v2: the four windows' own switches, as the tray's and the menu bar's.
        <>
          <button type="button" role="menuitem" aria-label={t(":menu: back to More", { menu: t("Show in screen shares") })} className="el-pill-menu__item el-pill-menu__heading" onClick={() => setShares(false)}>
            <span className="el-pill-menu__mark el-pill-menu__back" aria-hidden="true">‹</span>{t("Show in screen shares")}
          </button>
          {model.shareWindows.windows.map((w) => (
            <button key={w.which} type="button" role="menuitemcheckbox" aria-checked={w.shown} aria-disabled={!w.open || undefined} className="el-pill-menu__item"
              onClick={w.open ? pick(() => actions.onShareWindow?.(w.which, !w.shown)) : undefined} data-testid={`pill-share-${w.which}`}>
              <span className="el-pill-menu__mark" aria-hidden="true">{w.shown ? <Icons.CheckIcon /> : null}</span>{t(assistantName(SHARE_WINDOW_WORDS[w.which], !!model.shareWindows?.names))}
            </button>
          ))}
          <span className="el-pill-menu__note" role="none">{model.shareWindows.line}</span>
          <span className="el-pill-menu__sep" role="separator" />
          <button type="button" role="menuitem" className="el-pill-menu__item" onClick={pick(() => void api.privacyOpenCheck().catch(() => undefined))}>
            <span className="el-pill-menu__mark" aria-hidden="true" />{t("Check what a share shows…")}
          </button>
        </>
      ) : shares ? (
        // Its own choices in place of the menu's (no taller than it), and the way back.
        <>
          {/* The sub-menu's heading, and the way back to More's list. */}
          <button type="button" role="menuitem" aria-label={t(":menu: back to More", { menu: t("Hide from screen shares") })} className="el-pill-menu__item el-pill-menu__heading" onClick={() => setShares(false)}>
            <span className="el-pill-menu__mark el-pill-menu__back" aria-hidden="true">‹</span>{t("Hide from screen shares")}
          </button>
          {/* What it hides: the pill itself always shows in a share (it is the recording's own controls). */}
          <span className="el-pill-menu__note" id="el-pill-share-note" role="none">{t("The main window. These controls always show.")}</span>
          {HIDE_TIMES.map((time) => (
            <button key={time.kind} type="button" role="menuitemradio" aria-checked={hiding === time.kind} className="el-pill-menu__item" onClick={hideFor({ kind: time.kind })}>
              <span className="el-pill-menu__mark" aria-hidden="true">{hiding === time.kind ? <Icons.CheckIcon /> : null}</span>{t(time.label)}
            </button>
          ))}
          {hiding && (
            <button type="button" role="menuitem" className="el-pill-menu__item" onClick={hideFor(null)}>
              <span className="el-pill-menu__mark" aria-hidden="true" />{t("Stop hiding")}
            </button>
          )}
          <span className="el-pill-menu__sep" role="separator" />
          <button type="button" role="menuitem" className="el-pill-menu__item" onClick={pick(() => void api.privacyOpenCheck().catch(() => undefined))}>
            <span className="el-pill-menu__mark" aria-hidden="true" />{t("Check what a share shows…")}
          </button>
        </>
      ) : (
        <>
          {choices.map((m) => (
            <button key={m.choice} type="button" role="menuitemradio" aria-checked={chosen === m.choice} className="el-pill-menu__item" onClick={() => choose(m.choice)}>
              {/* ◉ / ○: which one will happen, never by colour alone. */}
              <span className="el-pill-menu__mark" aria-hidden="true"><span className={`el-pill-menu__radio${chosen === m.choice ? " el-pill-menu__radio--on" : ""}`} /></span>
              {m.choice === "transcribe" && !call ? t("Transcribe") : m.label}
            </button>
          ))}
          <span className="el-pill-menu__sep" role="separator" />
          {call && (
            <>
              <button type="button" role="menuitemcheckbox" aria-checked={model.captions} className="el-pill-menu__item" onClick={pick(actions.onCaptions)}>
                <span className="el-pill-menu__mark" aria-hidden="true">{model.captions ? <Icons.CheckIcon /> : null}</span>{t("Show captions")}
              </button>
              {/* Each floating window opens from the pill (PILL-06): the running session's card, once hidden. */}
              {model.assistHelp && actions.onAssistNow && (
                <button type="button" role="menuitem" className="el-pill-menu__item" onClick={pick(actions.onAssistNow)}>
                  <span className="el-pill-menu__mark" aria-hidden="true" />{t("Get help on this call")}
                </button>
              )}
              {model.assistHidden && (
                <button type="button" role="menuitem" className="el-pill-menu__item" onClick={pick(() => actions.onShowAssist?.())}>
                  <span className="el-pill-menu__mark" aria-hidden="true" />{t("Show Live Assist card")}
                </button>
              )}
              <button type="button" role="menuitem" className="el-pill-menu__item" onClick={pick(actions.onCapture)}>
                <span className="el-pill-menu__mark" aria-hidden="true" />{t("Capture screen now")}{keys.capture ? <> <kbd className="el-pill-menu__key">{keys.capture}</kbd></> : null}
              </button>
              {/* For this meeting's app, remembered for its next calls (MOM-01b); a tick its only mark. */}
              {model.screens && (
                <button type="button" role="menuitemcheckbox" aria-checked={auto} className="el-pill-menu__item" onClick={pick(() => actions.onAutoSlides?.(!auto))}>
                  <span className="el-pill-menu__mark" aria-hidden="true">{auto ? <Icons.CheckIcon /> : null}</span>{t("Capture slides automatically")}
                </button>
              )}
              <span className="el-pill-menu__sep" role="separator" />
              <button type="button" role="menuitem" aria-haspopup="menu" aria-expanded={shares} className="el-pill-menu__item" onClick={() => setShares(true)}>
                <span className="el-pill-menu__mark" aria-hidden="true" />{model.shareWindows ? t("Show in screen shares") : t("Hide from screen shares")}<span className="el-pill-menu__more" aria-hidden="true"> ›</span>
              </button>
              <span className="el-pill-menu__sep" role="separator" />
            </>
          )}
          <button type="button" role="menuitem" className="el-pill-menu__item el-pill-menu__item--danger" onClick={() => choose("delete")}>
            <span className="el-pill-menu__mark" aria-hidden="true"><Icons.TrashIcon /></span>
            {CALL_WORDS.pill_stop_delete}
          </button>
        </>
      )}
    </>
  );

  return (
    <div className={stackClass} onPointerEnter={enter} onPointerLeave={() => dispatch({ type: "leave" })}
      onFocus={() => dispatch({ type: "focus", inside: true })}
      onBlur={(e) => {
        if (!e.currentTarget.contains(e.relatedTarget as Node | null)) dispatch({ type: "focus", inside: false });
      }}>
      <div ref={pillRef} className={`el-pill${marked ? " el-pill--captured" : ""}${model.share?.toggle ? ` el-share-frame el-share-frame--${model.share.shown ? "shown" : "hidden"}` : ""}`} style={pinned ? { alignSelf: "flex-end", marginInlineEnd: `${pinned.end}px`, maxInlineSize: `calc(100% - ${pinned.end}px)`, minInlineSize: `${pinned.width}px` } : undefined} data-hit data-material role="toolbar" aria-label={t("Recording controls")} data-testid="recording-pill-v2">
        <span className="el-visually-hidden" role="status">
          {captured ? tc("Screen kept. :count screen in this recording.|Screen kept. :count screens in this recording.", captured.count) : model.notice ?? ""}
        </span>
        {model.problem?.retry && !model.saving && !assistShown && (
          // Beside the line, never inside the pill's own button, and before it: the pill grows away from its face, so
          // Retry never comes where a click on the face would land. A round button (its name on its tooltip, in the
          // window's language), so it fits beside a call's controls in Urdu too.
          <Button size="sm" variant="quiet" icon={Icons.RefreshIcon} className="el-pill__retry" aria-label={retryWord} {...tipFor(retryWord)} onClick={actions.onRetry} />
        )}
        <button ref={faceRef} type="button" className="el-pill__summary"
          style={pinned?.face ? { minInlineSize: `${pinned.face}px` } : undefined} {...(problemWhole && !model.saving ? tipFor(problemWhole) : {})} data-drag aria-expanded={open} aria-controls="el-pill-controls"
          aria-label={model.saving ? t("Saving…") : `${status}, ${problemWhole ?? model.name}. ${clickSays}`} onClick={press}>
          {assistShown ? (
            // Beside the Live Assist button the face keeps one width whatever it says: its time, then one place for the
            // name, a short status, the storage, a kept screen or a word from the core, the widest of them setting it,
            // so the button stays where it is. Each is said whole with its icon; the whole sentence in the tooltip.
            <>
              <span className={`el-pill__dot${model.paused ? " el-pill__dot--paused" : ""}`} aria-hidden="true" />
              {model.paused && <span className="el-pill__paused">{t("Paused")}</span>}
              <span className="el-pill__time">{model.elapsed}</span>
              <span className="el-pill__slot">
                {!open && slotWords.map((words, i) => <span key={i} className="el-pill__sizer el-pill__status" aria-hidden="true">{said(words)}</span>)}
                {model.notice && !problemText ? (
                  <span className="el-pill__status el-pill__notice" dir="auto" data-testid="pill-notice">{said(noticeOf(model.notice))}</span>
                ) : marked && captured ? (
                  <span className="el-pill__status el-pill__shot" data-testid="pill-shot" aria-hidden="true"><Icons.CameraIcon /><span className="el-num">{captured.count}</span></span>
                ) : faceStatus ? (
                  <span className="el-pill__status el-pill__name--problem" title={problemWhole ?? undefined}>{said(faceStatus)}</span>
                ) : model.storage ? (
                  <span className={`el-pill__status el-pill__storage el-pill__storage--${model.storage}`} data-testid="pill-storage" title={t(PILL_STORAGE[model.storage])}>{said(storageOf(model.storage))}</span>
                ) : <span className="el-pill__name" dir="auto">{model.name}</span>}
              </span>
            </>
          ) : model.notice && !problemText && !model.saving ? (
            // Said alone, for a moment: the time and the dot come back with the recording's name.
            <span className="el-pill__name el-pill__notice" dir="auto" data-testid="pill-notice"><Icons.CheckIcon aria-hidden="true" />{model.notice}</span>
          ) : (
            <>
              <span className={`el-pill__dot${model.paused ? " el-pill__dot--paused" : ""}`} aria-hidden="true" />
              {model.paused && <span className="el-pill__paused">{t("Paused")}</span>}
              {/* Beside Retry, the failed control's line has the time's room, so it is read whole. */}
              {!(model.problem?.retry && !model.saving) && <span className="el-pill__time">{model.elapsed}</span>}
              <span className={`el-pill__name${problemText && !model.saving ? " el-pill__name--problem" : ""}`} dir="auto" lang={!model.saving && problemText && urduText(problemText) ? "ur" : undefined} title={problemWhole && !model.saving ? problemWhole : undefined}>{model.saving ? "Saving…" : problemText ?? model.name}</span>
              {model.storage && !problemText && !model.saving && (
                <span className={`el-pill__storage el-pill__storage--${model.storage}`} data-testid="pill-storage">{PILL_STORAGE[model.storage]}</span>
              )}
              {/* A kept screen: a camera and the recording's count beside the name for a moment, with the flash (no sound). */}
              {marked && captured && (
                <span className="el-pill__shot" data-testid="pill-shot" aria-hidden="true"><Icons.CameraIcon /><span className="el-num">{captured.count}</span></span>
              )}
            </>
          )}
        </button>
        {/* The pill's own lock (CA-A4): private or visible in screen shares; its line shows under the pill for a moment. */}
        {model.share?.toggle && !model.saving && (
          <ShareToggle view={model.share} compact testId="pill-share" onToggle={() => { actions.onShareToggle?.(); setShareSaid(true); }} />
        )}
        {/* After the face while the pill is closed, for the whole call: one click, the card or Live Assist on this call.
            Resting on it never opens the controls; opened from the face, they take its place (the face where it was, as
            wide as before, so nothing moves under the pointer), and More offers Live Assist meanwhile. A warning goes
            under the pill, never beside it. */}
        {assistShown && !open && (
          <button type="button" className={`el-pill__assist${model.assistBusy ? " el-pill__assist--busy" : ""}`} data-testid="pill-assist" {...assistTipProps}
            aria-description={assistTip} aria-busy={model.assistBusy || undefined} aria-disabled={model.assistBusy || undefined}
            onClick={() => { if (!model.assistBusy) actions.onAssist?.(); }}>
            <Icons.HeadsetIcon aria-hidden="true" />
            <span lang={urduText(assistWord) ? "ur" : undefined}>{assistWord}</span>
          </button>
        )}
        {open && !model.saving && (
          <div className="el-pill__controls" id="el-pill-controls">
            <Button size="sm" variant="quiet" icon={model.paused ? PlayIcon : PauseIcon} aria-label={model.paused ? t("Resume recording") : t("Pause recording")}
              {...tipFor(model.paused ? t("Resume recording") : t("Pause recording"))} onClick={actions.onPause} />
            <Button size="sm" variant="quiet" icon={StopIcon} aria-label={t("Stop and save")} {...tipFor(withKey(t("Stop and save"), keys.stop))} onClick={actions.onStop} />
            {call && (
              <>
                <Button size="sm" variant="quiet" icon={Icons.CaptionsIcon} aria-label={model.captions ? t("Turn captions off") : t("Turn captions on")} aria-pressed={model.captions}
                  {...tipFor(withKey(model.captions ? t("Turn captions off") : t("Turn captions on"), keys.captions))} onClick={actions.onCaptions} />
                {/* Screens on or off for this recording (SCR-01): a monitor, slashed and muted while off; on, an accent dot. */}
                {screens && (
                  <Button size="sm" variant="quiet" icon={screens.on ? Icons.ScreenIcon : Icons.ScreenOffIcon} data-testid="pill-screens-v2"
                    className={`el-pill__screens${screens.on ? " el-pill__screens--on" : ""}`} aria-label={screens.name} {...tipFor(screens.tip)} onClick={actions.onScreens} />
                )}
                {/* Without the macOS permission the camera, with a warning mark, asks for it instead (MOM-01a). */}
                {model.screens?.reason === "permission" ? (
                  <Button size="sm" variant="quiet" icon={Icons.CameraWarningIcon} aria-label={t("Allow screen capture")} {...tipFor(t("Allow screen capture"))} onClick={actions.onAllowScreens} />
                ) : (
                  <Button size="sm" variant="quiet" icon={Icons.CameraIcon} aria-label={t("Capture screen now")} {...tipFor(withKey(t("Capture screen now"), keys.capture))} onClick={actions.onCapture} />
                )}
              </>
            )}
            <Button size="sm" variant="quiet" icon={MoreIcon} aria-label={t("More")} {...tipFor(t("More"))} aria-haspopup="menu" aria-expanded={more} aria-controls="el-pill-more" onClick={toggleMore} />
          </div>
        )}
        {/* The controls' tooltips while they show; the Live Assist button's while the pill is closed. */}
        {tip && !more && (controlsShown || (!open && !!tip.el?.closest(".el-pill__assist, .el-pill__summary, .el-pill-problem"))) && (
          <span ref={tipEl} className="el-tip el-pill-tip" id="el-pill-tip" role="tooltip" dir="auto" lang={urduText(tip.text) ? "ur" : undefined}
            style={tipPlace(tip.box, !!anchor?.up, window.innerWidth)}>{tip.text}</span>
        )}
      </div>
      {belowText && (
        // A control that failed, with the Live Assist button on the pill: one short row with Retry, inside the closed
        // window (its line cut with an ellipsis, whole in its tooltip).
        <div className="el-pill-warning el-pill-problem" data-hit data-material role="alert" data-testid="pill-problem">
          <span className="el-pill-warning__line">
            <Icons.WarningIcon />
            <span className="el-pill-warning__text" dir="auto" lang={urduText(belowText) ? "ur" : undefined} title={belowWhole ?? undefined} {...tipFor(belowWhole ?? belowText)}>{belowText}</span>
          </span>
          {model.problem?.retry && <Button size="sm" variant="quiet" lang={urduText(retryWord) ? "ur" : undefined} onClick={actions.onRetry}>{retryWord}</Button>}
        </div>
      )}
      {model.warning && (
        <div className={`el-pill-warning${model.warning.notRecorded ? " el-pill-warning--stacked" : ""}`} lang={urduText(t(model.warning.text)) ? "ur" : "en"} data-hit data-material role="alert" data-testid="missing-permission">
          <span className="el-pill-warning__line">
            <Icons.WarningIcon />
            <span className="el-pill-warning__text" dir="auto" {...tipFor(t(model.warning.sentence))}>{t(model.warning.text)}</span>
          </span>
          {model.warning.waits ? null : model.warning.notRecorded ? (
            // The sentence keeps its own line, whole; the two buttons go under it.
            <span className="el-pill-warning__buttons">
              <Button size="sm" variant="quiet" {...tipFor(t(model.warning.sentence))} onClick={actions.onOpenSettings}>{t("Open System Settings")}</Button>
              <Button size="sm" variant="quiet" onClick={actions.onRetrySystem}>{t("Try again")}</Button>
            </span>
          ) : (
            <Button size="sm" variant="quiet" icon={Icons.CloseIcon} aria-label={t("Dismiss warning")} {...tipFor(t("Dismiss"))} onClick={actions.onDismissWarning} />
          )}
        </div>
      )}
      {more && !model.saving ? (
        <div className="el-pill-menu" id="el-pill-more" role="menu" aria-label={shares ? (model.shareWindows ? t("Show in screen shares") : t("Hide from screen shares")) : t("More")}
          aria-describedby={shares ? "el-pill-share-note" : undefined} data-hit data-material data-testid="pill-menu">{menuBody}</div>
      ) : closingMenu ? (
        // On its way out: drawn for the collapse animation only, never clickable.
        <div className="el-pill-menu el-pill-menu--closing" aria-hidden="true" inert>{menuBody}</div>
      ) : model.banner ? (
        <div className="el-pill-banner" lang="en" data-hit data-material role="status" data-testid="start-banner">
          <span dir="auto">{CALL_WORDS.start_banner}</span>
          <Button size="sm" variant="quiet" onClick={() => actions.onChoice("delete")}>{CALL_WORDS.dont_record}</Button>
        </div>
      ) : model.reminder ? (
        <div className="el-pill-banner" data-hit data-material role="status" data-testid="consent-reminder">
          <span dir="auto">{REMINDER_WORDS.line}</span>
          <Button size="sm" variant="quiet" onClick={actions.onReminderDone}>{REMINDER_WORDS.ok}</Button>
        </div>
      ) : shareSaid && model.share && !model.warning ? (
        <ShareLine view={model.share} className="el-pill-share" />
      ) : model.news && !model.warning && !model.problem ? (
        // One quiet row inside the closed window (it never grows for a line that lasts seconds), passed through by the
        // pointer: the window behind it stays where a click lands.
        <div className="el-pill-news" dir={urduText(model.news.text) ? "rtl" : undefined} lang={urduText(model.news.text) ? "ur" : undefined}
          data-material role="status" data-testid="pill-news">
          {model.news.mic ? <Icons.MicIcon aria-hidden="true" /> : <Icons.WaveIcon aria-hidden="true" />}
          <NewsLine text={model.news.text} name={model.news.name} />
        </div>
      ) : null}
    </div>
  );
}

/**
 * The follow's line under the pill: the sentence in its own direction (Urdu right to left, its row too), the device's
 * name isolated in it and cut with an ellipsis when the row is too short (CutName), so the words round it stay whole.
 * A line without the name in it is shown whole, cut at its end.
 */
function NewsLine({ text, name }: { text: string; name?: string | null }) {
  const urdu = urduText(text);
  const parts = aroundName(text, name);
  // An Urdu line reads right to left even when it starts with a Latin word ("Bluetooth …"), which "auto" would take for
  // a left-to-right line.
  if (!parts) return <span className="el-pill-news__text" dir={urdu ? "rtl" : "auto"} lang={urdu ? "ur" : undefined}>{text}</span>;
  const [before, device, after] = parts;
  return (
    <span className="el-pill-news__text el-pill-news__text--named" dir={urdu ? "rtl" : "ltr"} lang={urdu ? "ur" : undefined}>
      {before && <span className="el-pill-news__words">{before}</span>}
      <CutName name={device} className="el-pill-news__name" hidden="el-visually-hidden" />
      {after && <span className="el-pill-news__words">{after}</span>}
    </span>
  );
}

/** How far from the end of the room its stack is placed in (CSS px) the pill's end is held while its controls show
 * (pure but for reading styles): its start where the closed pill's was (`closed`), as far as the open pill (`open`, as
 * drawn unheld) fits, else as near it as the room allows; no closed box known, where it is drawn. */
export function heldEnd(closed: DOMRect | null, open: DOMRect, room: HTMLElement): number {
  const style = getComputedStyle(room);
  const px = (value: string) => parseFloat(value) || 0;
  const box = room.getBoundingClientRect();
  const rtl = style.direction === "rtl";
  const from = box.left + px(style.borderLeftWidth) + px(style.paddingLeft);
  const to = box.right - px(style.borderRightWidth) - px(style.paddingRight);
  const width = to - from;
  const at = closed ?? open;
  const wanted = rtl ? to - at.right : at.left - from;
  const start = Math.max(0, Math.min(wanted, width - open.width));
  return Math.max(0, width - start - open.width);
}
