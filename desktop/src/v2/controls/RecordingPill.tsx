// The recording pill, one layout for every recording (a voice note, a WhatsApp call, a Meet call): collapsed it reads
// "● 1:40  Muneeb · WhatsApp"; a hover of 300 ms or a press opens its controls, Pause, Stop and save, Captions, Capture
// screen now (calls and meetings) and More; a voice note has Pause, Stop and More only. It closes 1.5 s after the
// pointer leaves and at once on a click outside or Esc, never while its menu is open or the keyboard is inside it. More holds the call's choice (Transcribe this call or
// Save audio only), Show captions, Capture screen now, Capture slides automatically, Hide from screen shares › and, last
// and red, Stop and delete. Every button says its name and shortcut. Paused: an amber dot and "Paused". With "At the
// start of the call", "Recording this call · Don't record" shows under the pill for 5 s. Media controls never mirror.
// The window never takes focus, so everything works on click; [data-hit] marks what the core keeps clickable.
import { useEffect, useRef, useState } from "react";
import { listen } from "@tauri-apps/api/event";
import { CLOSED, expansion, prefersReducedMotion, shrinkDelay, timerFor, type Expansion, type ExpansionEvent } from "../../views/pill/expansion";
import { api, type CallChoice, type PillAnchor } from "../../lib/ipc";
import { sourceLabel } from "../../lib/controls";
import { CALL_WORDS, PILL_MENU } from "../../lib/callChoice";
import { Button, Icons } from "../components";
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
  /** Screen moments: null while they are off for this recording. */
  screens: { on: boolean; count: number } | null;
  /** A failed action's sentence, shown in place of the name for a moment. */
  error?: string | null;
  /** A word from the core in place of the name for a moment ("Voice note saved"). */
  notice?: string | null;
  /** A call (the menu offers Transcribe this call and Save audio only); false for a voice note. */
  call?: boolean;
  /** Chosen on the menu during this call. */
  choice?: CallChoice | null;
  /** "Recording this call · Don't record" (its first 5 s, "At the start of the call"). */
  banner?: boolean;
  /** Stop and save was pressed: "Saving…" until the recording is kept, nothing to press. */
  saving?: boolean;
  /** The keys of Stop and save, Capture screen now and Captions as this computer writes them ("⌘⌥S"); none when unset. */
  shortcuts?: { stop?: string; capture?: string; captions?: string };
  /** What the system keeps out of this recording (2.0.6): the short line, its full sentence, and whether the other side
   * isn't being recorded (Open System Settings and Try again, never dismissed) or only not heard (dismissable). */
  warning?: { text: string; sentence: string; notRecorded: boolean } | null;
};

export type PillActions = {
  onCaptions: () => void;
  onPause: () => void;
  onStop: () => void;
  onScreens: () => void;
  onCapture: () => void;
  onLanguage: () => void;
  /** The menu's choice; `delete` is Stop and delete (also the banner's Don't record). */
  onChoice: (choice: CallChoice) => void;
  /** The warning row's actions. */
  onOpenSettings?: () => void;
  onRetrySystem?: () => void;
  onDismissWarning?: () => void;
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

/** A control's tooltip: its name, and its key when it has one. */
const withKey = (name: string, key?: string) => (key ? `${name} (${key})` : name);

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
  /** The controls, and More's menu. */
  const { open, menu: more } = ex;
  /** More's "Hide from screen shares" choices, in place of its list. */
  const [shares, setShares] = useState(false);
  const reportMenu = useRef(onMenu);
  reportMenu.current = onMenu;
  const onPrepareRef = useRef(onPrepare);
  onPrepareRef.current = onPrepare;
  // The hover before it opens, or the time away before it closes.
  useEffect(() => {
    const wait = timerFor(ex);
    if (!wait) return;
    const timer = window.setTimeout(() => setEx((state) => expansion(state, wait.event)), wait.after);
    return () => window.clearTimeout(timer);
  }, [ex]);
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
      // Esc, read by the core while the pill is open (its window never has the keyboard).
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
  // Stop and save was pressed: nothing to press while it saves, and the window gives back the menu's room.
  useEffect(() => {
    if (model.saving) dispatch({ type: "escape" });
  }, [model.saving]);
  const enter = () => {
    void onPrepareRef.current?.();
    dispatch({ type: "enter" });
  };
  const stackClass = `el-pill-stack${anchor?.up ? " el-pill-stack--up" : ""}${anchor && anchor.side !== "centre" ? ` el-pill-stack--${anchor.side}` : ""}`;
  /** What a click on the pill does now: closes controls a click opened (or its menu), else opens or keeps them. */
  const hides = open && (ex.clicked || more);
  const clickSays = hides ? "Hide the controls" : open ? "Keep the controls open" : "Show the controls";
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
  const status = model.paused ? `Paused ${model.elapsed}` : `Recording ${model.elapsed}`;
  const call = model.call !== false;
  const keys = model.shortcuts ?? {};
  /** A menu item runs and the pill closes. */
  const pick = (run: () => void) => () => {
    close();
    run();
  };
  const choose = (choice: CallChoice) => pick(() => actions.onChoice(choice))();
  /** More: the window grows for the menu first, so it is never clipped for a frame. */
  const toggleMore = () => {
    if (more) dispatch({ type: "menu", open: false });
    else if (beforeOpen) void beforeOpen().catch(() => undefined).finally(() => dispatch({ type: "menu", open: true }));
    else dispatch({ type: "menu", open: true });
  };
  const choices = PILL_MENU.filter((m) => m.choice !== "delete");

  // More's list, or its "Hide from screen shares" choices: drawn while it shows, and once more as it leaves.
  const menuBody = (
    <>
      {shares ? (
        // Its own choices in place of the menu's (no taller than it), and the way back.
        <>
          <button type="button" role="menuitem" className="el-pill-menu__item" onClick={() => setShares(false)}>
            <span className="el-pill-menu__mark el-pill-menu__back" aria-hidden="true">‹</span>Hide from screen shares
          </button>
          <div className="el-pill-menu__sub" role="menu" aria-label="Hide from screen shares">
            <button type="button" role="menuitem" className="el-pill-menu__item" onClick={pick(() => void api.privacyHideAll().catch(() => undefined))}>Hide EchoLedger windows</button>
            <button type="button" role="menuitem" className="el-pill-menu__item" onClick={pick(() => void api.privacyMoveToOtherDisplay().catch(() => undefined))}>Move to the other display</button>
            <button type="button" role="menuitem" className="el-pill-menu__item" onClick={pick(() => void api.privacyOpenCheck().catch(() => undefined))}>Check what a share shows…</button>
          </div>
        </>
      ) : (
        <>
          {choices.map((m) => (
            <button key={m.choice} type="button" role="menuitemradio" aria-checked={model.choice === m.choice} className="el-pill-menu__item" onClick={() => choose(m.choice)}>
              <span className="el-pill-menu__mark" aria-hidden="true">{model.choice === m.choice ? <Icons.CheckIcon /> : null}</span>
              {m.choice === "transcribe" && !call ? "Transcribe" : m.label}
            </button>
          ))}
          <span className="el-pill-menu__sep" role="separator" />
          {call && (
            <>
              <button type="button" role="menuitemcheckbox" aria-checked={model.captions} className="el-pill-menu__item" onClick={pick(actions.onCaptions)}>
                <span className="el-pill-menu__mark" aria-hidden="true">{model.captions ? <Icons.CheckIcon /> : null}</span>Show captions
              </button>
              <button type="button" role="menuitem" className="el-pill-menu__item" onClick={pick(actions.onCapture)}>
                <span className="el-pill-menu__mark" aria-hidden="true" />Capture screen now{keys.capture ? <> <kbd className="el-pill-menu__key">{keys.capture}</kbd></> : null}
              </button>
              {model.screens && (
                <button type="button" role="menuitemcheckbox" aria-checked={model.screens.on} className="el-pill-menu__item" onClick={pick(actions.onScreens)}>
                  <span className="el-pill-menu__mark" aria-hidden="true">{model.screens.on ? <Icons.CheckIcon /> : null}</span>Capture slides automatically
                </button>
              )}
              <span className="el-pill-menu__sep" role="separator" />
              <button type="button" role="menuitem" aria-haspopup="menu" aria-expanded={shares} className="el-pill-menu__item" onClick={() => setShares(true)}>
                <span className="el-pill-menu__mark" aria-hidden="true" />Hide from screen shares<span className="el-pill-menu__more" aria-hidden="true"> ›</span>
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
      <div className={`el-pill${marked ? " el-pill--captured" : ""}`} data-hit role="toolbar" aria-label="Recording controls" data-testid="recording-pill-v2">
        <span className="el-visually-hidden" role="status">
          {captured ? `Screen kept. ${captured.count} ${captured.count === 1 ? "screen" : "screens"} in this recording.` : model.notice ?? ""}
        </span>
        <button type="button" className="el-pill__summary" data-drag aria-expanded={open} aria-controls="el-pill-controls"
          aria-label={`${status}, ${model.name}. ${clickSays}`} onClick={press}>
          {model.notice && !model.error && !model.saving ? (
            // Said alone, for a moment: the time and the dot come back with the recording's name.
            <span className="el-pill__name el-pill__notice" dir="auto" data-testid="pill-notice"><Icons.CheckIcon aria-hidden="true" />{model.notice}</span>
          ) : (
            <>
              <span className={`el-pill__dot${model.paused ? " el-pill__dot--paused" : ""}`} aria-hidden="true" />
              {model.paused && <span className="el-pill__paused">Paused</span>}
              <span className="el-pill__time">{model.elapsed}</span>
              <span className="el-pill__sep" aria-hidden="true">·</span>
              <span className={`el-pill__name${model.error ? " el-pill__name--error" : ""}`} dir="auto">{model.saving ? "Saving…" : model.error ?? model.name}</span>
            </>
          )}
        </button>
        {open && !model.saving && (
          <div className="el-pill__controls" id="el-pill-controls">
            <Button size="sm" variant="quiet" icon={model.paused ? PlayIcon : PauseIcon} aria-label={model.paused ? "Resume recording" : "Pause recording"}
              title={model.paused ? "Resume recording" : "Pause recording"} onClick={actions.onPause} />
            <Button size="sm" variant="quiet" icon={StopIcon} aria-label="Stop and save" title={withKey("Stop and save", keys.stop)} onClick={actions.onStop} />
            {call && (
              <>
                <Button size="sm" variant="quiet" icon={Icons.CaptionsIcon} aria-label={model.captions ? "Turn captions off" : "Turn captions on"} aria-pressed={model.captions}
                  title={withKey(model.captions ? "Turn captions off" : "Turn captions on", keys.captions)} onClick={actions.onCaptions} />
                <Button size="sm" variant="quiet" icon={Icons.CameraIcon} aria-label="Capture screen now" title={withKey("Capture screen now", keys.capture)} onClick={actions.onCapture} />
              </>
            )}
            <Button size="sm" variant="quiet" icon={MoreIcon} aria-label="More" title="More" aria-haspopup="menu" aria-expanded={more} aria-controls="el-pill-more" onClick={toggleMore} />
          </div>
        )}
      </div>
      {model.warning && (
        <div className={`el-pill-warning${model.warning.notRecorded ? " el-pill-warning--stacked" : ""}`} lang="en" data-hit role="alert" data-testid="missing-permission" title={model.warning.sentence}>
          <span className="el-pill-warning__line">
            <Icons.WarningIcon />
            <span className="el-pill-warning__text" dir="auto">{model.warning.text}</span>
          </span>
          {model.warning.notRecorded ? (
            // The sentence keeps its own line, whole; the two buttons go under it.
            <span className="el-pill-warning__buttons">
              <Button size="sm" variant="quiet" title={model.warning.sentence} onClick={actions.onOpenSettings}>Open System Settings</Button>
              <Button size="sm" variant="quiet" onClick={actions.onRetrySystem}>Try again</Button>
            </span>
          ) : (
            <Button size="sm" variant="quiet" icon={Icons.CloseIcon} aria-label="Dismiss warning" title="Dismiss" onClick={actions.onDismissWarning} />
          )}
        </div>
      )}
      {more && !model.saving ? (
        <div className="el-pill-menu" id="el-pill-more" lang="en" role="menu" aria-label="More" data-hit data-testid="pill-menu">{menuBody}</div>
      ) : closingMenu ? (
        // On its way out: drawn for the collapse animation only, never clickable.
        <div className="el-pill-menu el-pill-menu--closing" lang="en" aria-hidden="true" inert>{menuBody}</div>
      ) : model.banner ? (
        <div className="el-pill-banner" lang="en" data-hit role="status" data-testid="start-banner">
          <span dir="auto">{CALL_WORDS.start_banner}</span>
          <Button size="sm" variant="quiet" onClick={() => actions.onChoice("delete")}>{CALL_WORDS.dont_record}</Button>
        </div>
      ) : null}
    </div>
  );
}
