import { useEffect, useRef, useState, type MouseEvent } from "react";
import { listen } from "@tauri-apps/api/event";
import { announceReady, api, listenTo, subscribeCaptions, type PermissionKind } from "../../lib/ipc";
import { SETTINGS_LABEL, meterLevel } from "../../lib/controls";
import { useEscape } from "../../lib/callChoice";
import { useHitRegions } from "../../lib/hitRegions";
import { dragsFromHeader } from "../../lib/floatingDrag";
import { prettyShortcut } from "../../lib/format";
import { playTone } from "../../lib/sounds";
import { useConcealed } from "../../lib/privacy";
import { CloseIcon } from "../../components/Icons";
import { t, withParts } from "../../i18n";
import { useKeptLanguage } from "../../i18n/language";

/**
 * How long the box stays when a dictation ended while it was still shown (it could not start: not paired, the
 * connection failed): long enough to read why, then it hides, because a box left on screen keeps drawing (C9). When a
 * permission kept it from starting, the box stays until it is closed, with the button that fixes it (D-108).
 */
export const ENDED_MESSAGE_MS = 4000;
/** How long the right-click menu stands in the line's place before the live words come back. */
export const MENU_MS = 4000;

/** The settings button in this computer's words (the window's platform, set at start in main.tsx). */
function settingsLabel(): string {
  const platform = document.documentElement.dataset.platform as keyof typeof SETTINGS_LABEL | undefined;
  return (platform && SETTINGS_LABEL[platform]) || "Open settings";
}

/**
 * The refused capsule's settings button and close. The window takes no clicks but where it says (lib/hitRegions): the
 * capsule, held to drag it, and these two buttons.
 *
 * Keyboard: the dictation window is built unfocusable (`.focusable(false)`, overlay/mod.rs), so the person keeps typing
 * in their own app. The button's focus works only where the page has focus (a plain browser, the tests); Esc closes the
 * box while the pointer is over it (the core reads it, PILL-06), as the × does. From the keyboard the same fix is in the
 * main window, Settings › Microphone & audio › Permissions, as with the after-call card.
 */
function RefusedActions({ permission, onClose }: { permission: PermissionKind; onClose: () => void }) {
  const open = useRef<HTMLButtonElement | null>(null);
  useEscape(true, onClose);
  useEffect(() => {
    open.current?.focus();
    return () => void api.setHitRegions([]).catch(() => undefined);
  }, []);
  return (
    <span className="overlay-tools dictation-actions">
      <button ref={open} type="button" className="overlay-action" data-hit aria-label={t(settingsLabel())} title={t(settingsLabel())} onClick={() => void api.openPrivacySettings(permission).catch(() => undefined)}>{t("Settings")}</button>
      <button type="button" className="icon-btn" data-hit title={t("Close")} aria-label={t("Close")} onClick={onClose}><CloseIcon size={14} /></button>
    </span>
  );
}

/**
 * The × of a dictation that runs (PILL-06): it ends without typing anything, as Esc over the capsule does.
 */
/** The ×; Escape ends the dictation too, unless the capsule's menu is open (`escape` false: Escape closes that first). */
function CancelAction({ escape }: { escape: boolean }) {
  useEscape(escape, cancel);
  useEffect(() => () => void api.setHitRegions([]).catch(() => undefined), []);
  return (
    <span className="overlay-tools dictation-actions">
      <button type="button" className="icon-btn" data-hit title={t("Cancel dictation")} aria-label={t("Cancel dictation")} onClick={cancel}><CloseIcon size={14} /></button>
    </span>
  );
}

function cancel() {
  void api.dictationCancel().catch(() => undefined);
}

/** The longest stretch of heard words the capsule's one line shows: the newest, after an ellipsis. */
export const LAST_WORDS_CHARS = 40;

/** The last words heard, at most [LAST_WORDS_CHARS] long, starting on a whole word after "…". */
export function lastWords(text: string, max = LAST_WORDS_CHARS): string {
  const said = text.trim().replace(/\s+/g, " ");
  if (said.length <= max) return said;
  let tail = said.slice(-(max - 1));
  const space = tail.indexOf(" ");
  if (space >= 0 && space < tail.length - 1) tail = tail.slice(space + 1);
  return `…${tail}`;
}

/** How far a press on the capsule's body moves before it is a drag (the pill's, PILL-02). */
const DRAG_THRESHOLD_PX = 4;
/** The meter's three bars, each a share of the level, so they move a little apart like a voice. */
const BAR_WEIGHTS = [0.6, 1, 0.75];
/** A bar at rest still shows (a fifth of its height), so the meter reads as one. */
const BAR_REST = 0.2;

function barScale(level: number, weight: number): string {
  return `scaleY(${Number((BAR_REST + (1 - BAR_REST) * level * weight).toFixed(2))})`;
}

/**
 * The dictation capsule (B14, redone as the pill's sibling): a live level meter, one line ("Listening · ⇧⌘D to type",
 * then the last words heard) and the ×. Never focused, so the app being typed into keeps the keyboard; dragged like the
 * pill and kept where it was left (overlay/drag.rs). Shown only while a dictation runs, or for a start that failed.
 * Plays the start and stop sounds when they are on.
 */
export default function DictationApp() {
  // The capsule speaks the main window's language (as the Live Assist card does): Urdu right to left.
  useKeptLanguage();
  const [visible, setVisible] = useState(false);
  const [finals, setFinals] = useState<string[]>([]);
  const [partial, setPartial] = useState("");
  const [message, setMessage] = useState<string | null>(null);
  const [level, setLevel] = useState(0);
  const [holding, setHolding] = useState(false);
  const [shortcut, setShortcut] = useState<string | null>(null);
  const [ended, setEnded] = useState(false);
  /** The permission that kept this dictation from starting: the capsule then stays until it is closed. */
  const [refused, setRefused] = useState<PermissionKind | null>(null);
  /**
   * The pointer is over the capsule, by the core's look or by the menu's own events: its right-click menu waits while
   * either says so (one source's "away" never lets go of the other's "here").
   */
  const [pointerByCore, setPointerByCore] = useState(false);
  const [pointerOnMenu, setPointerOnMenu] = useState(false);
  const menuHeld = pointerByCore || pointerOnMenu;
  const concealed = useConcealed();
  const press = useRef<{ x: number; y: number; dragging: boolean } | null>(null);

  useEffect(() => {
    let alive = true;
    const subscribed = subscribeCaptions((e) => {
      if (e.kind === "clear") {
        setFinals([]);
        setPartial("");
        setMessage(null);
      } else if (e.kind === "partial") setPartial(e.text);
      else if (e.kind === "final") {
        setFinals((f) => [...f, e.text]);
        setPartial("");
      } else if (e.kind === "status") setMessage(e.message);
    }).catch(() => undefined);
    const subscriptions = [
      listen<boolean>("overlay:visibility", (e) => {
        setVisible(e.payload);
        // Each showing starts afresh: a reason left from the last press never stands over this one (its own comes after).
        if (e.payload) {
          setEnded(false);
          setRefused(null);
          setMessage(null);
        }
      }),
      listenTo("dictation:level", (l) => setLevel(typeof l === "number" ? l : 0)),
      // The core's look at the pointer over the capsule (a Mac's window never hears the mouse): its menu waits under it.
      listen<boolean>("dictation:pointer", (e) => setPointerByCore(e.payload === true)),
      listenTo("dictation:state", (s) => {
        if (!s) return;
        setHolding(s.mode === "push_to_talk");
        setShortcut(s.shortcut ?? null);
        if (s.sounds) playTone(s.active ? "start" : "stop");
        setEnded(!s.active);
        setRefused(!s.active && s.permission ? s.permission : null);
        if (!s.active) setLevel(0);
      }),
    ];
    announceReady([subscribed, ...subscriptions], () => alive);
    return () => {
      alive = false;
      subscriptions.forEach((p) => p.then((f) => f()).catch(() => undefined));
    };
  }, []);

  // A finished dictation hides the capsule before it ends; one that could not start leaves it shown with the reason,
  // for a few seconds (then the core lets the window go too, so nothing stays on the screen), or until it is closed
  // when a permission kept it from starting.
  useEffect(() => {
    if (!visible || !ended || refused) return;
    const timer = window.setTimeout(() => {
      setVisible(false);
      cancel();
    }, ENDED_MESSAGE_MS);
    return () => window.clearTimeout(timer);
  }, [visible, ended, refused]);

  // A press on the capsule's body that moves 4 px asks the core for the system's drag (as the pill's does); the core
  // keeps where it is let go. The window's position is never set from here.
  const pressBody = (e: MouseEvent<HTMLDivElement>) => {
    if (!dragsFromHeader(e.target, e.button)) return;
    e.preventDefault();
    press.current = { x: e.screenX, y: e.screenY, dragging: false };
  };
  useEffect(() => {
    const move = (e: globalThis.MouseEvent) => {
      const held = press.current;
      if (!held || held.dragging) return;
      if (!(e.buttons & 1)) {
        press.current = null;
        return;
      }
      if (Math.hypot(e.screenX - held.x, e.screenY - held.y) < DRAG_THRESHOLD_PX) return;
      held.dragging = true;
      void api.overlayDrag().catch(() => undefined);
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

  // Right-click: the capsule's one item, Reset position (back beside the pill), in the line's place. Escape, a pick, the
  // capsule going away, a new phrase heard or MENU_MS closes it, so the live words are never hidden for long.
  const [menuOpen, setMenuOpen] = useState(false);
  useEscape(menuOpen, () => setMenuOpen(false));
  useEffect(() => {
    if (!visible) setMenuOpen(false);
  }, [visible]);
  useEffect(() => setMenuOpen(false), [finals.length]);
  // A menu that closed under the pointer hears no leave: the next one starts unheld by the window's events.
  useEffect(() => {
    if (!menuOpen) setPointerOnMenu(false);
  }, [menuOpen]);
  // The pointer over the menu holds it; leaving gives it MENU_MS again.
  useEffect(() => {
    if (!menuOpen || menuHeld) return;
    const timer = window.setTimeout(() => setMenuOpen(false), MENU_MS);
    return () => window.clearTimeout(timer);
  }, [menuOpen, menuHeld]);
  const openMenu = (e: MouseEvent<HTMLDivElement>) => {
    e.preventDefault();
    if (!ended) setMenuOpen(true);
  };
  const resetPlace = () => {
    setMenuOpen(false);
    void api.resetOverlayPlace().catch(() => undefined);
  };

  const shown = visible && !concealed;
  const said = lastWords([...finals, partial].filter(Boolean).join(" "));
  const platform = document.documentElement.dataset.platform ?? "windows";
  // The keys as one compact chip ("Ctrl+Shift+D", "⇧⌘D"): the capsule's line has little room.
  const keysText = shortcut ? prettyShortcut(shortcut, platform).replace(/ \+ /g, "+") : "";
  const keys = keysText && !holding ? <kbd className="dictation-keys" dir="ltr">{keysText}</kbd> : null;
  // Once words show, how to finish stays in the capsule's tooltip.
  const plainHint = holding ? t("Listening · let go to type") : keysText ? t("Listening · :keys to type", { keys: keysText }) : t("Listening");
  const hint = holding ? t("Listening · let go to type") : keys ? withParts(t("Listening · :keys to type"), { keys }) : t("Listening");
  const meter = meterLevel(level);
  const state = refused ? " refused" : ended ? " ended" : "";
  // The window lets clicks through except on the capsule (held to drag it) and its buttons; nothing while hidden.
  useHitRegions([shown, state, Boolean(said), message, menuOpen]);

  return (
    <div className={`overlay-root dictation-root ${shown ? "" : "overlay-hidden"}`}>
      <div className={`dictation-capsule${state}`} data-ptr="grab" data-hit={shown ? "" : undefined} onMouseDown={pressBody} onContextMenu={openMenu} title={ended ? undefined : message ? t(message) : plainHint}>
        {ended ? (
          <>
            <span className="dictation-alert" aria-hidden="true" />
            {/* A status, so a screen reader says why dictation did not start. The core's lines in the capsule's
                language (i18n/runtimeKeys.test.ts lists them), each in its own direction. */}
            {refused ? (
              <span className="dictation-line" role="status" title={message ? t(message) : undefined}>
                <span>{t("Microphone is off")}</span>
                {message && <span className="sr-only" dir="auto">{t(message)}</span>}
              </span>
            ) : (
              <span className="dictation-line" role="status" dir="auto" title={t(message ?? "Dictation did not start")}>{t(message ?? "Dictation did not start")}</span>
            )}
            {visible && refused && <RefusedActions permission={refused} onClose={() => { setVisible(false); cancel(); }} />}
          </>
        ) : (
          <>
            <span className="dictation-meter" role="meter" aria-label={t("Microphone level")} aria-valuemin={0} aria-valuemax={100} aria-valuenow={Math.round(meter * 100)}>
              {BAR_WEIGHTS.map((weight, i) => <span key={i} style={{ transform: barScale(meter, weight) }} />)}
            </span>
            <span className="dictation-line">
              {menuOpen ? (
                <span className="dictation-menu" role="menu" aria-label={t("Dictation")} onPointerEnter={() => setPointerOnMenu(true)} onPointerLeave={() => setPointerOnMenu(false)}>
                  <button type="button" role="menuitem" className="dictation-menu-item" autoFocus onClick={resetPlace}>{t("Reset position")}</button>
                </span>
              ) : message ? (
                <span className="dictation-status" role="status" dir="auto">{t(message)}</span>
              ) : said ? (
                // The newest words stay in view: the line is drawn from its end, so only the oldest are cut.
                <span key={finals.length} className="dictation-words" dir="auto"><span>{said}</span></span>
              ) : (
                <span className="dictation-hint">{hint}</span>
              )}
            </span>
            {visible && <CancelAction escape={!menuOpen} />}
          </>
        )}
      </div>
    </div>
  );
}
