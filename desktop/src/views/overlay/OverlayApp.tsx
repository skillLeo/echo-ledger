import { useEffect, useLayoutEffect, useReducer, useRef, useState, type CSSProperties } from "react";
import { useUiFlags } from "../../v2/flags";
import { setNewNames } from "../../i18n/names";
import { announceReady, api, errorMessage, listenTo, subscribeCaptions, type CaptionEvent, type CaptionPlanOffer, type CaptionSize, type CaptionStyle, type ResizeEdge, type TranscriptionLanguage } from "../../lib/ipc";
import { LANGUAGE_OPTIONS, languageLabel, menuLabel, normalizeLanguage } from "../../lib/languages";
import { useHitRegions } from "../../lib/hitRegions";
import { useEscape } from "../../lib/callChoice";
import { useConcealed } from "../../lib/privacy";
import { ShareLine, WindowShareBadge, frameOf, useShareToggle } from "../../components/ShareVisibility";
import { CloseIcon, CopyIcon, GripIcon, LucideHeadsetIcon as HeadsetIcon } from "../../components/Icons";
import { assistButtonFailure } from "../../lib/assistButton";
import { MoreIcon } from "../../components/ControlIcons";
import { ResizeHandles } from "../../components/ResizeHandles";
import { dragsFromHeader } from "../../lib/floatingDrag";
import { devanagariToUrdu } from "../../lib/devanagari";
import { missingShort } from "../../lib/controls";
import { useT } from "../../i18n";
import { useKeptLanguage } from "../../i18n/language";
import { CompactCaptions, planLine, retryCaptions, seePlans } from "./CompactCaptions";
import type { FloatSize } from "../../v2/floating/compactFloating";
import { floatingPlatform, sizeKeysOf } from "../../v2/floating/coreBridge";

/** Urdu words in the header get the Urdu face (`lang="ur"`); the rest none. */
const urdu = (words: string) => (/[\u0600-\u06FF]/.test(words) ? "ur" : undefined);

/** Final lines kept for scrolling back; older ones are dropped. */
export const MAX_CAPTION_LINES = 200;
/** How close to the end (CSS px) still counts as "at the live end", so auto-scroll keeps following. */
export const FOLLOW_THRESHOLD_PX = 8;
/** Scroll distance (CSS px) per hit-region re-measure bucket; about one caption line. */
const SCROLL_BUCKET_PX = 24;

export interface CaptionLine {
  id: number;
  channel: number;
  speaker: string;
  text: string;
  /** When it was said, in milliseconds from the recording's start (the captions small by default show it at L). */
  at?: number;
}

export interface CaptionState {
  lines: CaptionLine[];
  partial: Record<number, string>;
  live: boolean;
  message: string | null;
  /** Captions are reconnecting or unavailable: the window offers Retry (the recording goes on either way). */
  retry: boolean;
  /** Refused for the plan (API 2.0.0-ch): the plan that has live captions, offered with See plans in place of Retry. */
  plan: CaptionPlanOffer | null;
  /** Id for the next final line (stable React keys while old lines are dropped). */
  nextId: number;
}

export const initialCaptions: CaptionState = { lines: [], partial: {}, live: false, message: null, retry: false, plan: null, nextId: 0 };

/** Pure reducer (unit-tested): keeps the last MAX_CAPTION_LINES final lines plus the current partial per speaker. */
export function captionsReducer(state: CaptionState, event: CaptionEvent): CaptionState {
  switch (event.kind) {
    case "partial": {
      // Interim words show as they arrive and the final replaces them. An empty interim (a turn that has no words yet)
      // clears the channel's line instead of drawing an empty one. Display only: Hindi letters from an engine that
      // guessed Hindi are shown in Urdu script.
      const partial = { ...state.partial };
      if (event.text.trim()) partial[event.channel] = devanagariToUrdu(event.text);
      else delete partial[event.channel];
      return { ...state, partial };
    }
    case "final": {
      const line = { id: state.nextId, channel: event.channel, speaker: event.speaker, text: devanagariToUrdu(event.text), at: event.startMs };
      const lines = [...state.lines, line].slice(-MAX_CAPTION_LINES);
      const partial = { ...state.partial };
      delete partial[event.channel];
      return { ...state, lines, partial, nextId: state.nextId + 1 };
    }
    case "retract": {
      // An echo shown before the sentence where it was said arrived: its line goes, every other stays.
      const text = devanagariToUrdu(event.text);
      let at = state.lines.length - 1;
      while (at >= 0 && !(state.lines[at].channel === event.channel && state.lines[at].text === text)) at--;
      if (at < 0) return state;
      return { ...state, lines: [...state.lines.slice(0, at), ...state.lines.slice(at + 1)] };
    }
    case "status":
      return { ...state, live: event.live, message: event.message, retry: !!event.retry, plan: event.plan ?? null };
    case "clear":
      return initialCaptions;
    case "probe":
      return state;
  }
}

/** The latency probe (development only): once the caption that carried word `id` has been painted, say so. A frame,
 * then a task: the task runs after the browser painted that frame. */
export function reportPainted(id: number, frame: (cb: () => void) => void = (cb) => requestAnimationFrame(() => cb())): void {
  frame(() => setTimeout(() => void api.captionProbePainted(id).catch(() => undefined), 0));
}

/** The "Caption lines" setting: 2, 3 or 5 visible lines; anything else shows 3. */
export function visibleLines(value: unknown): 2 | 3 | 5 {
  return value === 2 || value === 3 || value === 5 ? value : 3;
}

/** Caption text size in CSS px for the "Text size" setting (the overlay window scales with it). */
export function captionFontPx(size: CaptionSize | undefined): number {
  return size === "small" ? 13 : size === "large" ? 19 : 15;
}

/** The overlay's style variables: text size, card opacity (over the theme's glass colour) and speaker colours (theme colours when unset). */
export function captionStyleVars(style: CaptionStyle | null): CSSProperties {
  const opacity = Math.min(100, Math.max(40, style?.opacity ?? 85)) / 100;
  const vars: Record<string, string> = {
    "--caption-font": `${captionFontPx(style?.size)}px`,
    "--caption-alpha": `${opacity}`,
  };
  if (style?.meColor) vars["--caption-me"] = style.meColor;
  if (style?.clientColor) vars["--caption-client"] = style.clientColor;
  return vars as CSSProperties;
}

/** True when the captions should hide: auto-hide is on and nothing new arrived for that many seconds. */
export function isIdle(autoHideSeconds: number, lastActivity: number, now: number): boolean {
  return autoHideSeconds > 0 && now - lastActivity >= autoHideSeconds * 1000;
}

/** True when a scroll area shows its last pixels (within the follow threshold). */
export function isAtEnd(el: Pick<HTMLElement, "scrollTop" | "scrollHeight" | "clientHeight">): boolean {
  return el.scrollHeight - el.scrollTop - el.clientHeight <= FOLLOW_THRESHOLD_PX;
}

/**
 * Translucent caption overlay: never focused. The header (drag, language, copy, close, More) never scrolls away; the
 * caption body shows 2, 3 or 5 lines and scrolls, or as many as fit once the person resized the window from its edges.
 * Click-through except the header, the scroll area, the edges and "Jump to live". Dragged or resized, the core keeps
 * the window where it was left (overlay/place.rs); More › Reset position gives it back its own place and size.
 */
/** How long after a resize is let go the card stops filling the window unless the core kept the size. */
export const RESIZE_SETTLE_MS = 300;

/** How long "the language could not be set" stays in the captions window. */
export const LANGUAGE_ERROR_MS = 6000;

export default function OverlayApp() {
  // Where the stream stands, in the main window's language; the window keeps its own layout for the captions.
  useKeptLanguage({ root: false });
  const { t } = useT();
  /** Who speaks, in the window's words: the core names the two channels in English ("Me", "Client"; audio/types.rs). */
  const whoSays = (channel: number | string) => (Number(channel) === 2 ? t("Client") : t("Me"));
  // V23-02: the Call Assistant's names on the captions while `ca_names` is on.
  const [ui] = useUiFlags(true, "captions", false);
  setNewNames(!!ui.flags.ca_names);
  const [state, dispatch] = useReducer(captionsReducer, initialCaptions);
  const [visible, setVisible] = useState(false);
  const [lines, setLines] = useState<2 | 3 | 5>(3);
  const [style, setStyle] = useState<CaptionStyle | null>(null);
  const [lastActivity, setLastActivity] = useState(() => Date.now());
  const [idle, setIdle] = useState(false);
  const [following, setFollowing] = useState(true);
  const [scrollBucket, setScrollBucket] = useState(0);
  /** What the running recording misses because the system does not allow it (one short line). */
  const [missing, setMissing] = useState<string | null>(null);
  /** The running recording's language (null: automatic), while one runs; undefined while nothing records. */
  const [language, setLanguage] = useState<TranscriptionLanguage | null | undefined>(undefined);
  /** "Captions language ›" opened: its choices in place of the lines. */
  const [choosing, setChoosing] = useState(false);
  const [languageError, setLanguageError] = useState<string | null>(null);
  /** The Live Assist button, during a call while Live Assist is on for the person (`running`: a session runs). */
  const [assist, setAssist] = useState<{ running: boolean; starting: boolean; streamStarting?: boolean } | null>(null);
  /** This window's click on Live Assist is on its way. */
  const [assistPending, setAssistPending] = useState(false);
  /** What a click on Live Assist that started nothing says, for a few seconds (the plan's own sentence, or that it
   * didn't start). */
  const [assistError, setAssistError] = useState<string | null>(null);
  /** The More menu (Reset position) is open, in the lines' place as the language choices are. */
  const [menuOpen, setMenuOpen] = useState(false);
  /** The person sized the window (kept by the core), or is resizing it now: the card fills it. */
  const [placed, setPlaced] = useState(false);
  const [resizing, setResizing] = useState(false);
  /** Small by default (RD-1): the size keys as the person has them, for the S, M and L buttons' tips. */
  const [sizeKeys, setSizeKeys] = useState<Partial<Record<FloatSize, string>>>({});
  const bodyRef = useRef<HTMLDivElement>(null);
  const followingRef = useRef(true);
  const choosingRef = useRef(false);
  choosingRef.current = choosing;

  useEffect(() => {
    let alive = true;
    const subscribed = subscribeCaptions((e) => {
      if (e.kind === "probe") return reportPainted(e.id);
      dispatch(e);
      if (e.kind === "status" && e.live) setVisible(true);
      if (e.kind === "partial" || e.kind === "final" || (e.kind === "status" && e.live)) setLastActivity(Date.now());
    }).catch(() => undefined);
    const un = listenTo("overlay:visibility", (shown) => setVisible(shown));
    announceReady([subscribed, un], () => alive);
    return () => {
      alive = false;
      un.then((f) => f()).catch(() => undefined);
    };
  }, []);

  // A Mac's panel may never hear the press on an edge: the core starts the resize itself, says so, and says when the
  // button is let go (the pointerup never comes to the page then).
  useEffect(() => {
    let timer = 0;
    const un = listenTo("overlay:resize", (edge) => {
      window.clearTimeout(timer);
      if (edge) setResizing(true);
      else timer = window.setTimeout(() => setResizing(false), RESIZE_SETTLE_MS);
    });
    return () => {
      window.clearTimeout(timer);
      un.then((f) => f()).catch(() => undefined);
    };
  }, []);

  useEffect(() => {
    let changedMeanwhile = false;
    let alive = true;
    api
      .settings()
      .then((s) => {
        if (alive && !changedMeanwhile) {
          setLines(visibleLines(s.captionLines));
          setStyle(s.captionStyle ?? null);
          setPlaced(!!s.captionPlace);
          setSizeKeys(sizeKeysOf(s.shortcuts));
        }
      })
      .catch(() => undefined);
    const un = listenTo("settings:changed", (s) => {
      changedMeanwhile = true;
      setLines(visibleLines(s.captionLines));
      setStyle(s.captionStyle ?? null);
      setPlaced(!!s.captionPlace);
      setSizeKeys(sizeKeysOf(s.shortcuts));
      setResizing(false);
    });
    return () => {
      alive = false;
      un.then((f) => f()).catch(() => undefined);
    };
  }, []);

  // Captions of one side alone would look like the other side said nothing: the line says why.
  useEffect(() => {
    const un = listenTo("recording:state", (state) => {
      setMissing(state.active ? missingShort(state.missing, state.mode) : null);
      setLanguage(state.active ? normalizeLanguage(state.language) : undefined);
      const offered = !!state.active && state.mode === "call" && !!state.assistButton;
      setAssist((was) => (!offered ? null
        : was?.running === !!state.assistRunning && was.starting === !!state.assistStarting && was.streamStarting === !!state.assistStreamStarting ? was
          : { running: !!state.assistRunning, starting: !!state.assistStarting, streamStarting: !!state.assistStreamStarting }));
      if (!state.active) {
        setChoosing(false);
        setLanguageError(null);
        setAssistError(null);
      }
    });
    return () => {
      un.then((f) => f()).catch(() => undefined);
    };
  }, []);

  // A language that could not be set is said for a few seconds, not for the rest of the recording.
  useEffect(() => {
    if (!languageError) return;
    const timer = window.setTimeout(() => setLanguageError(null), LANGUAGE_ERROR_MS);
    return () => window.clearTimeout(timer);
  }, [languageError]);
  // So is a click on Live Assist that started nothing.
  useEffect(() => {
    if (!assistError) return;
    const timer = window.setTimeout(() => setAssistError(null), LANGUAGE_ERROR_MS);
    return () => window.clearTimeout(timer);
  }, [assistError]);

  /** Live Assist is starting (this click, or the pill's): the button says so and a click does nothing. */
  const assistBusy = assistPending || !!assist?.starting;
  /** Live Assist in one click: the running session's card, or Live Assist started on this call (its card opens). */
  const openAssist = () => {
    if (assistBusy) return;
    setAssistError(null);
    setAssistPending(true);
    api.assistOpen().catch((e) => {
      const failed = assistButtonFailure(e);
      // The plan's sentence comes in the window's language from the core; "didn't start" is the app's own.
      setAssistError(failed ? (failed.retry ? t(failed.line) : failed.line) : null);
    }).finally(() => setAssistPending(false));
  };

  // Auto-hide: the card fades after the chosen quiet time and comes back with the next caption.
  const autoHide = style?.autoHideSeconds ?? 0;
  useEffect(() => {
    setIdle(false);
    if (!autoHide || !visible) return;
    const timer = window.setTimeout(() => setIdle(isIdle(autoHide, lastActivity, Date.now())), autoHide * 1000);
    return () => window.clearTimeout(timer);
  }, [autoHide, lastActivity, visible]);

  const scrollToEnd = () => {
    const body = bodyRef.current;
    if (body) body.scrollTop = body.scrollHeight;
  };

  const follow = (value: boolean) => {
    followingRef.current = value;
    setFollowing(value);
  };

  // New text, a different line count or showing the card: stay on the live end unless the user scrolled up. While the
  // language choices show in their place the captions wait, and come back at the live end.
  useLayoutEffect(() => {
    if (followingRef.current && !choosing) scrollToEnd();
  }, [state, lines, visible, choosing]);

  // Showing the captions again always starts at the live end.
  useLayoutEffect(() => {
    if (!visible) return;
    follow(true);
    scrollToEnd();
  }, [visible]);

  // The body can also shrink when the window does; keep the live end in view while following.
  useEffect(() => {
    const body = bodyRef.current;
    if (!body) return;
    const keepEnd = () => {
      if (followingRef.current && !choosingRef.current) scrollToEnd();
    };
    const resize = new ResizeObserver(keepEnd);
    resize.observe(body);
    window.addEventListener("resize", keepEnd);
    return () => {
      resize.disconnect();
      window.removeEventListener("resize", keepEnd);
    };
  }, []);

  const onScroll = () => {
    const body = bodyRef.current;
    if (!body) return;
    const atEnd = isAtEnd(body);
    if (atEnd !== followingRef.current) follow(atEnd);
    setScrollBucket(Math.round(body.scrollTop / SCROLL_BUCKET_PX));
  };

  const jumpToLive = () => {
    follow(true);
    scrollToEnd();
  };

  const concealed = useConcealed();
  useHitRegions([visible, idle, state.lines.length, lines, scrollBucket, following, concealed, choosing, language === undefined, menuOpen, placed, resizing, !!assist, assistError]);
  // Esc over the captions hides them, as their × does (PILL-06).
  useEscape(visible, () => void api.hideCaptions().catch(() => undefined));

  /** The recording's language, chosen here: its captions and its transcript follow it. */
  const chooseLanguage = (value: TranscriptionLanguage | null) => {
    setChoosing(false);
    api.setRecordingLanguage(value).then(() => {
      setLanguageError(null);
      setLanguage(value);
    }).catch((e) => setLanguageError(errorMessage(e)));
  };

  /** A press on the grip or the header: the core starts the system's drag while it is held (as the pill's). */
  const drag = () => void api.overlayDrag().catch(() => undefined);
  const resize = (edge: ResizeEdge) => {
    setResizing(true);
    api.overlayResize(edge).catch(() => undefined);
  };
  // Let go (or the press cancelled): no longer resizing. A moment later, so the size the core keeps (settings:changed,
  // `placed`) is in first and the card never jumps back to its lines for a frame; a press that moved nothing keeps none.
  useEffect(() => {
    if (!resizing) return;
    let timer = 0;
    const done = () => {
      window.clearTimeout(timer);
      timer = window.setTimeout(() => setResizing(false), RESIZE_SETTLE_MS);
    };
    window.addEventListener("pointerup", done);
    window.addEventListener("pointercancel", done);
    return () => {
      window.removeEventListener("pointerup", done);
      window.removeEventListener("pointercancel", done);
      window.clearTimeout(timer);
    };
  }, [resizing]);
  const resetPlace = () => {
    setMenuOpen(false);
    setResizing(false);
    api.resetOverlayPlace().catch(() => undefined);
  };

  const partials = Object.entries(state.partial);
  // The header in the main window's language (the captions themselves and who said them stay as the core sends them).
  const assistTip = assistBusy || assist?.streamStarting ? t("Starting…") : assist?.running ? t("Show Live Assist card") : t("Get help on this call");
  const chipWords = language === undefined ? "" : `${t("Captions language")}: ${languageLabel(language)}`;
  const picking = choosing && language !== undefined;
  const compact = !!style?.compact;
  const shown = visible && !idle && !concealed;
  const sized = placed || resizing;
  const menu = menuOpen && shown;
  const hit = (!idle && !concealed) || undefined;
  // The captions' own screen-share toggle (in their header), their line (at their foot) and their frame.
  const share = useShareToggle(null);
  // Small by default (RD-1, ui_compact_floating): the tab and the body in place of the header and the card. Esc, the
  // pill's Show captions and its More keep hiding them, choosing the language and opening Live Assist.
  if (ui.flags.ui_compact_floating) {
    const captions = [
      ...state.lines.map((line) => ({ key: `l${line.id}`, channel: line.channel === 2 ? 2 : 1, text: line.text, at: line.at })),
      ...partials.map(([channel, text]) => ({ key: `p${channel}`, channel: channel === "2" ? 2 : 1, text, partial: true })),
    ];
    const notes = [languageError, assistError, missing && t(missing)].filter((note): note is string => !!note);
    // Auto-hide fades it out as it does the full window, and its clicks go through meanwhile.
    return (
      <div className={`el-fcap-root${visible && !concealed ? "" : " overlay-hidden"}${idle ? " el-fcap-root--idle" : ""}`} data-faded={idle || undefined} data-testid="caption-card">
        <CompactCaptions captions={captions} notes={notes} warning={share.problem} stream={state.message} retry={state.retry} onRetry={retryCaptions} offer={state.plan} whoSays={whoSays}
          shown={shown} share={share.view} onShare={share.toggle} keys={sizeKeys} platform={floatingPlatform()} onDrag={drag} onResize={resize} />
      </div>
    );
  }
  return (
    <div className={`overlay-root ${visible && !concealed ? "" : "overlay-hidden"}${idle ? " overlay-idle" : ""}${compact ? " compact" : ""}${sized ? " sized" : ""}`} data-faded={idle || undefined} style={captionStyleVars(style)}>
      <div className={`overlay-card${share.view?.v2 ? ` el-share-frame el-share-frame--${frameOf(share.view)}` : ""}`} data-testid="caption-card">
        {/* The header drags the window from anywhere but its buttons. */}
        <div className="overlay-head" data-ptr="grab" data-testid="caption-header" data-hit={hit} onPointerDown={(e) => { if (dragsFromHeader(e.target, e.button)) drag(); }}>
          <span className={`status-dot ${state.live ? "live" : ""}`} />
          <span lang={urdu(t("Captions"))}>{state.live ? t("Live") : t("Captions")}</span>
          {/* Next to "Live": the captions' own screen-share switch (with ca_privacy_v2, its line at their foot), or the
              badge and its menu as before. */}
          <WindowShareBadge />
          {language !== undefined && (
            <button type="button" className="overlay-lang" data-hit={hit} aria-label={chipWords}
              aria-haspopup="menu" aria-expanded={choosing} onClick={() => { setMenuOpen(false); setChoosing((open) => !open); }}>
              <span lang={urdu(chipWords)} dir="auto">{chipWords}</span><span aria-hidden="true"> ›</span>
            </button>
          )}
          {/* Live Assist in one click during a call: the same words for the whole call; its tip says what a click does. */}
          {assist && (
            <button type="button" className={`overlay-assist${assistBusy ? " overlay-assist--busy" : ""}`} data-hit={hit} title={assistTip} aria-description={assistTip}
              aria-busy={assistBusy || undefined} aria-disabled={assistBusy || undefined} onClick={openAssist}>
              <HeadsetIcon size={16} />
              <span lang={urdu(t("Live Assist"))}>{t("Live Assist")}</span>
            </button>
          )}
          <div className="overlay-tools" data-hit={hit}>
            <button className="icon-btn grip" title={t("Drag")} onPointerDown={(e) => { if (e.button === 0) drag(); }}><GripIcon size={14} /></button>
            <button className="icon-btn" title={t("Copy last 2 minutes")} onClick={() => api.copyLastMinutes(2).catch(() => undefined)}><CopyIcon size={13} /></button>
            <button className="icon-btn" title={t("More")} aria-label={t("More")} aria-haspopup="menu" aria-expanded={menu}
              onClick={() => { setChoosing(false); setMenuOpen((open) => !open); }}><MoreIcon size={14} /></button>
            <button className="icon-btn" title={t("Hide captions")} aria-label={t("Hide captions")} onClick={() => api.hideCaptions().catch(() => undefined)}><CloseIcon size={14} /></button>
          </div>
        </div>
        {/* More: in the captions' place, as the language choices (never over the lines, which would scroll it away). */}
        {menu && (
          <div className="overlay-languages overlay-menu" role="menu" aria-label={t("Captions")} data-hit>
            <button type="button" role="menuitem" className="overlay-language" onClick={resetPlace}>{t("Reset position")}</button>
          </div>
        )}
        {/* The language choices take the captions' place (never inside them, where new lines would scroll them away);
            the captions wait meanwhile. As tall as the lines at most, so they fit a 2-line window; past that they scroll. */}
        {picking && !menu && (
          <div className="overlay-languages" role="menu" aria-label={t("Captions language")} data-hit={hit}
            style={{ maxHeight: `calc(${lines} * var(--caption-line-height))` }}>
            {LANGUAGE_OPTIONS.map((o) => (
              <button key={o.value ?? "auto"} type="button" role="menuitemradio" aria-checked={o.value === language} className="overlay-language" onClick={() => chooseLanguage(o.value)}>
                {menuLabel(o)}
              </button>
            ))}
          </div>
        )}
        <div
          className="overlay-body"
          data-testid="caption-body"
          data-hit={(shown && !picking && !menu) || undefined}
          hidden={picking || menu}
          ref={bodyRef}
          onScroll={onScroll}
          data-follows={following && !sized ? lines : undefined}
          style={sized ? undefined : { maxHeight: `calc(${lines} * var(--caption-line-height))` }}
        >
          {languageError && <div className="caption-line small caption-message">{languageError}</div>}
          {assistError && <div className="caption-line small caption-message" role="alert" data-testid="caption-assist" dir="auto">{assistError}</div>}
          {missing && <div className="caption-line small caption-message" data-testid="caption-missing">{t(missing)}</div>}
          {state.lines.length === 0 && partials.length === 0 && !state.message && <div className="caption-line partial">{t("Listening…")}</div>}
          {/* The words in their own direction (dir="auto"): an English line in an Urdu window ends with its own "?", on the
              right, and an Urdu line in an English one reads right to left; the speaker stays where the window puts it. */}
          {state.lines.map((line) => (
            <div className={`caption-line ch-${line.channel === 2 ? 2 : 1}`} key={line.id}><span className={`who spk-${line.channel === 2 ? 2 : 1}`}>{whoSays(line.channel)}</span><span className="caption-words" dir="auto">{line.text}</span></div>
          ))}
          {partials.map(([channel, text]) => (
            <div className={`caption-line partial ch-${channel === "2" ? 2 : 1}`} key={`p${channel}`}><span className={`who spk-${channel === "2" ? 2 : 1}`}>{whoSays(channel)}</span><span className="caption-words" dir="auto">{text}</span></div>
          ))}
          {/* Where the live stream stands, below the newest words: the window follows them, so it is always in view. */}
          {state.message && (
            <div className="caption-line small caption-message caption-calm" data-testid="caption-stream" dir="auto">
              {state.plan ? planLine(t, state.plan) : t(state.message)}
              {state.plan
                ? <button type="button" className="caption-retry" onClick={() => state.plan && seePlans(state.plan)}>{t("See plans")}</button>
                : state.retry && <button type="button" className="caption-retry" onClick={() => api.retryCaptions().catch(() => undefined)}>{t("Try again")}</button>}
            </div>
          )}
        </div>
        {shown && !following && !picking && !menu && (
          <button className="overlay-jump" data-hit onClick={jumpToLive}>{t("Jump to live")}</button>
        )}
        {share.view?.v2 && <ShareLine view={share.view} className="overlay-share" />}
        {/* Its edges and corners resize the window (the core follows the pointer), from tiny to the whole display. */}
        {shown && <ResizeHandles onResize={resize} />}
      </div>
    </div>
  );
}
