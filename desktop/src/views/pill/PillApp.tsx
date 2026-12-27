import { lazy, Suspense, useCallback, useEffect, useLayoutEffect, useRef, useState, type MouseEvent, type ReactNode } from "react";
import { setNewNames } from "../../i18n/names";
import { PILL_NOT_RECORDED, PILL_STORAGE } from "../../lib/storage";
import { announceReady, api, errorMessage, listenTo, type CallChoice, type DeviceNote, type FarSidePayload, type MarkPayload, type MainShareHide, type PillAnchor, type RecordingState, type Settings } from "../../lib/ipc";
import { prettyShortcut } from "../../lib/format";
import { SHARE_LINE_MS, pillLabel, screensButton, type PillModel } from "../../v2/controls/RecordingPill";
import { CALL_WORDS, PILL_MENU, REMINDER_WORDS } from "../../lib/callChoice";
import { useHitRegions } from "../../lib/hitRegions";
import { usePillMaterial } from "./material";
import { useConcealed } from "../../lib/privacy";
import { PrivacyBadge } from "../../components/PrivacyBadge";
import { CutName } from "../../components/CutName";
import { ShareLine, ShareToggle, useShareToggle, useShareWindows } from "../../components/ShareVisibility";
import { fillHeight } from "../../lib/motion";
import { languageChip, languageLabel, nextLanguage } from "../../lib/languages";
import { aroundName, elapsedAt, formatTimer, isTwoChannel, meterLevel, micChanged, micChangedLine, missingShort, nextAnchor, otherSideNotRecorded, sourceLabel, type TimerAnchor } from "../../lib/controls";
import { BLUETOOTH_NOTE } from "../../lib/microphone";
import { CaptionsIcon, LucideAudioLinesIcon, LucideMonitorOffIcon, MicIcon, MonitorIcon, SourceAppIcon, TrashIcon } from "../../components/Icons";
import { t } from "../../i18n";
import { useKeptLanguage } from "../../i18n/language";
import { BookmarkIcon, CheckIcon, MinimizeIcon, PauseIcon, PlayIcon, StopIcon, WarningIcon } from "../../components/ControlIcons";
import "../controls.css";
import { useRisingCount, useUiFlags } from "../../v2/flags";
import { ASSIST_DIDNT_START, assistButtonFailure } from "../../lib/assistButton";

// The pill in the new look (ui_v2.recording_controls), loaded only when its flag is on.
const RecordingPillV2 = lazy(() => import("../../v2/controls/RecordingPill").then((m) => ({ default: m.RecordingPill })));
const captureNowV2 = () => import("../../v2/controls/commands").then((m) => m.captureNow());

/** How long a failed action's message replaces the source label. */
const ERROR_MS = 4000;
/** The core says Reduce transparency changed: the pill sends its material's shapes again (PILL-07). */
const materialChanged = (cb: () => void) => listenTo("pill:material", () => cb());
/** A press on the pill's body becomes the system's drag once it has moved this far (CSS px); less is a click. */
export const DRAG_THRESHOLD_PX = 4;
/** How long the bookmark tray stays after the last bookmark or tag. */
export const MARK_TRAY_MS = 6000;
/** How long "Accuracy is lower with Bluetooth mics" stays under the pill when a recording starts (v1.5). */
export const BLUETOOTH_NOTICE_MS = 8000;
/** How long the new look's passing line under the closed pill says a Bluetooth microphone or a changed one: one line,
 * never over an error (the pill's warning and problem lines come first). */
export const PASSING_LINE_MS = 6000;
/** How long "Screens on" stays under the pill the first time screens are kept in a recording (v1.5). */
export const SCREENS_NOTICE_MS = 6000;

/** With no word from the recorder for this long while the pill shows it running, the pill asks the core (watchdog). */
export const WATCHDOG_MS = 3000;
/** How long "Recording stopped · saved 0:12" stays before the pill closes. */
export const STOPPED_MS = 5000;
/** How long "Nothing was recorded: no sound came in. Check the microphone." stays: a whole sentence to read. */
export const NOTHING_MS = 8000;
/** The height a line under no pill has in the closed pill window: overlay::PILL_SIZE's 84 px less its 4 px padding top and
 * bottom (CSS px; a larger text size grows the window with it). */
export const CLOSED_ROOM = 76;
/** Urdu letters: a line in them is set in the Urdu face (the pill's window keeps its English layout). */
const URDU = /[\u0600-\u06FF]/;
/** How long a word from the core stays on the pill ("Voice note saved"). */
export const NOTICE_MS = 2000;
/** How long "Let them know you're recording" stays (PR-H07). */
export const REMINDER_MS = 8000;

/** Which of the share menu's times is in force (pure): the one the main window's hide was chosen with, "other" for a
 * time only Settings offers; null while it is not hidden. */
export function shareHideOf(hide: MainShareHide | null | undefined): PillModel["shareHide"] {
  if (!hide) return null;
  const until = hide.until;
  if (until.kind === "until_off" || until.kind === "until_quit") return until.kind;
  if (until.kind !== "at") return "other";
  const minutes = Math.round((until.at_ms - hide.sinceMs) / 60_000);
  return minutes === 15 ? "minutes15" : minutes === 60 ? "hour1" : "other";
}

/** "Recording stopped · saved 0:12": a recording that stopped by itself, and how much of it was kept. */
export function stoppedLine(elapsedMs: number): string {
  return `Recording stopped · saved ${formatTimer(elapsedMs)}`;
}

/** What the pill last heard of the recorder: which recording, its time, and when that time last moved. */
type Heard = { id: string | null | undefined; elapsedMs: number; at: number };
const NOT_HEARD: Heard = { id: undefined, elapsedMs: -1, at: 0 };

type Action = "pause" | "stop" | "cancel" | "choice" | "captions" | "hide" | "mark" | "language" | "screens" | "slides" | "shares" | "assist";

/** A control that failed, as the new look says it: one calm line with Retry, never the core's own words. */
const FAILED: Record<Action, string> = {
  pause: "Couldn't pause", stop: "Couldn't stop", cancel: "Couldn't delete", choice: "Couldn't keep your choice",
  captions: "Captions didn't change", hide: "Couldn't hide the pill", mark: "Couldn't bookmark", language: "Couldn't change the language",
  screens: "Couldn't capture the screen", slides: "Couldn't change automatic slides", shares: "Couldn't hide from screen shares",
  assist: ASSIST_DIDNT_START,
};
/**
 * Why a press of Capture screen now kept nothing, in the core's own words (actions.rs, screens/mod.rs): the new look says
 * these as they are, since each tells the person what to do; any other failure is FAILED.screens.
 */
export const SCREEN_PRESS_WORDS = [
  "Start a recording to capture its screen.",
  "Screen moments are off for this recording.",
  "Allow screen capture for EchoLedger in System Settings.",
  "Screens are paused. Turn them on to capture this screen.",
  "Resume the recording to capture the screen.",
  "An app you keep out of screens is showing, so nothing was captured.",
  "Screens are still starting. Try again in a moment.",
  "Couldn't capture the screen. Try again.",
];
/** The new look's line for a failed press of Capture screen now: the core's sentence when it is one of its own. */
const screenLine = (e: unknown) => {
  const said = errorMessage(e);
  return SCREEN_PRESS_WORDS.includes(said) ? said : FAILED.screens;
};
/** Stop hiding, or a window to show (from the share menus), that failed: it is still hidden. */
const FAILED_SHOW = "Couldn't show in screen shares";
/** How long a failed control's line stays when Retry isn't pressed. */
const FAILED_MS = 8000;

/**
 * Loom-style recording controls in the 352 x 148 `pill` window: REC + timer, source, Me/Client levels, Pause/Resume,
 * Stop ("After each call" decides what follows), Mark, the language chip, Captions on/off and Hide. A press on REC and
 * the timer opens the call choice's menu under the pill: Transcribe this call, Save audio only (a call only) and Stop
 * and delete; a choice made there means no card after the call. With "At the start of the call", "Recording this call ·
 * Don't record" shows under the pill for 5 s. Under the pill, a
 * bookmark (from here or the shortcut) shows its tag presets and Undo for a few seconds, a call that has not heard
 * the other side for 30 s shows a warning, and a recording from a Bluetooth microphone says once that accuracy is lower
 * with it. While screen moments can be kept (v1.5) the Screens chip says whether they are on and pauses them in one
 * click; the first time they are on in a recording, "Screens on" shows under the pill for a few seconds. The window
 * never takes focus: every control works on click, and only the pill itself is reported as a hit region.
 *
 * One pill, one recording: it belongs to the recording that runs (`recordingId`). A call that starts during a voice
 * note takes the same pill, which says "Voice note saved" for a moment. With no word from the recorder for 3 s while
 * it shows a running recording, the pill asks the core (`pill_check`); a recording that stopped by itself, or that the
 * core ended because its writer stopped (`pill:stopped`), leaves "Recording stopped · saved 0:12" for 5 s, then nothing.
 */
export default function PillApp() {
  const [rec, setRec] = useState<RecordingState | null>(null);
  // The words given to t() (the screens button's, SCR-01) follow the main window's language; the pill keeps its own
  // left-to-right layout, as media controls never mirror.
  useKeptLanguage({ root: false });
  // The interface flags are read again at each recording's start, before the pill shows, and never in the middle of one
  // (v2/flags.ts): a flag turned on or off, or "Switch back to classic", reaches the next recording. `ui:flags` is
  // left alone, even the core's first answer, so the pill never changes its look during a recording.
  const runKey = `run-${useRisingCount(!!rec?.active)}`;
  const [ui, , flagsFor] = useUiFlags(true, runKey, false, { atOnce: false });
  // V23-02: the Call Assistant's names on the pill while `ca_names` is on.
  setNewNames(!!ui.flags.ca_names);
  // PILL-07: the Mac's HUD material under the new look's shapes (data-material); the classic pill marks none.
  usePillMaterial(api.pillMaterial, materialChanged);
  const [visible, setVisible] = useState(false);
  const [anchor, setAnchor] = useState<TimerAnchor | null>(null);
  const [now, setNow] = useState(() => Date.now());
  const [menu, setMenu] = useState(false);
  /** The new look's menu is open (the pill owns it). */
  const [menuV2, setMenuV2] = useState(false);
  const [error, setError] = useState<string | null>(null);
  /** The new look's failed control: its line, and Retry (none when the line says what to do instead). */
  const [failed, setFailed] = useState<{ line: string; again: () => void; retry?: boolean } | null>(null);
  /** The Live Assist button's click is on its way: the button says it is busy until the core answers. */
  const [assistPending, setAssistPending] = useState(false);
  const [mark, setMark] = useState<MarkPayload | null>(null);
  const [markAt, setMarkAt] = useState(0);
  const [tags, setTags] = useState<string[]>([]);
  const [farSide, setFarSide] = useState<FarSidePayload | null>(null);
  const [bluetooth, setBluetooth] = useState(false);
  /** The Bluetooth notice was shown for this recording (once each). */
  const bluetoothShown = useRef(false);
  /** The new look's line for a microphone that changed during the recording, for PASSING_LINE_MS of the core's 8 s. */
  const [micLine, setMicLine] = useState<{ name: string | null } | null>(null);
  /** The core's changed-microphone line last seen: said once while the core keeps it, again for the next change. */
  const micSeen = useRef<string | null>(null);
  /** "Let them know you're recording" (PR-H07): a call with the Recording reminder on, once each, after the start banner. */
  const [reminding, setReminding] = useState(false);
  const reminded = useRef(false);
  const [screensNotice, setScreensNotice] = useState(false);
  /** "Screens on" was shown for this recording (once each). */
  const screensShown = useRef(false);
  /** The person dismissed what a missing permission means for this recording. */
  const [missingDismissed, setMissingDismissed] = useState(false);
  /** The keys of Stop and save, Capture screen now and Captions, as this computer writes them, for the tooltips. */
  const [keys, setKeys] = useState<PillModel["shortcuts"]>({});
  /** How long the main window is hidden from screen shares (the share menu ticks it); null while it is not. */
  const [shareHide, setShareHide] = useState<PillModel["shareHide"]>(null);
  /** The pill's own lock (CA-A4, with ca_privacy_v2), and its line for a moment after a press (the classic look). */
  const share = useShareToggle(null);
  // V23-11: More's Show in screen shares › (the four windows, with ca_privacy_v2).
  const shareWindows = useShareWindows();
  const [shareSaid, setShareSaid] = useState(false);
  useEffect(() => {
    if (!shareSaid) return;
    const timer = window.setTimeout(() => setShareSaid(false), SHARE_LINE_MS);
    return () => window.clearTimeout(timer);
  }, [shareSaid]);
  useEffect(() => {
    let alive = true;
    // The platform from the core itself: the page's own mark may come after this window opened.
    const platform = api.windowAppearance().then((a) => a.platform).catch(() => document.documentElement.dataset.platform ?? "windows");
    const learn = (settings: Pick<Settings, "shortcuts" | "mainShareHide"> | null | undefined) => {
      const bound = settings?.shortcuts ?? {};
      setShareHide(shareHideOf(settings?.mainShareHide));
      void platform.then((on) => {
        if (!alive) return;
        // The menu form, as every other menu and tooltip writes keys ("Ctrl+Alt+Shift+M", not Settings' "Ctrl + Alt + …").
        const label = (key?: string) => (key ? prettyShortcut(key, on, "en").replace(/ \+ /g, "+") : undefined);
        setKeys({ stop: label(bound.toggle_saving), capture: label(bound.capture_screen), captions: label(bound.toggle_captions) });
      });
    };
    api.settings().then(learn).catch(() => undefined);
    const un = listenTo("settings:changed", learn);
    return () => {
      alive = false;
      void un.then((f) => f()).catch(() => undefined);
    };
  }, []);
  const busy = useRef<Action | null>(null);
  /** Set while Stop, Cancel or Hide runs, so a late once-a-second event cannot bring the pill back. */
  const closing = useRef(false);
  /** A word from the core on the pill for a moment ("Voice note saved"). */
  const [notice, setNotice] = useState<string | null>(null);
  // A call the core didn't record because the storage is full and the plan keeps nothing here (STO-C): the pill says so
  // for a few seconds, with Free up space; the core shows and hides the window.
  const [blocked, setBlocked] = useState(false);
  /** The recording stopped by itself: what was saved (ms), said for a few seconds before the pill closes. */
  const [stopped, setStopped] = useState<number | null>(null);
  /** Stop on a recording that heard nothing: the core's plain line (in the window's language), said as the pill closes. */
  // With a count, so the same line said again within its time is said for its whole time again.
  const [said, setSaid] = useState<{ line: string; seq: number } | null>(null);
  const nothing = said?.line ?? null;
  const heard = useRef<Heard>(NOT_HEARD);
  const checking = useRef(false);
  /** Where a press on the pill's body began, and whether it has become the system's drag. */
  const press = useRef<{ x: number; y: number; dragging: boolean } | null>(null);
  /** The last press became a drag: the click it ends in is not a click on what it started on. */
  const dragged = useRef(false);

  const apply = useCallback((state: RecordingState) => {
    // A call taking over from a voice note: nothing records for this moment, and the call comes next in this pill.
    if (!state.active && state.switching) return;
    const t = Date.now();
    const id = state.recordingId ?? null;
    const before = heard.current;
    setRec(state);
    // A recording runs: a call refused for full storage before it is no longer news.
    if (state.active) setBlocked(false);
    setAnchor((prev) => nextAnchor(prev, state, t));
    setNow(t);
    const show = state.active && !state.hidden;
    const keep = closing.current;
    setVisible((was) => (show && keep ? was : show));
    // What is said once per recording is said again for the next: when nothing records any more, and when another
    // recording takes the pill (a call that started during a voice note).
    const forget = !state.active || (!!id && !!before.id && id !== before.id);
    if (forget) {
      setMenu(false);
      setMark(null);
      setFarSide(null);
      bluetoothShown.current = false;
      setBluetooth(false);
      micSeen.current = null;
      setMicLine(null);
      reminded.current = false;
      setReminding(false);
      screensShown.current = false;
      setScreensNotice(false);
      setMissingDismissed(false);
    }
    if (!state.active) {
      heard.current = NOT_HEARD;
      return;
    }
    // The recorder is heard: a new recording, a time that moved, or a pause (whose time stands still).
    if (before.id !== id || state.paused || state.elapsedMs > before.elapsedMs) heard.current = { id, elapsedMs: state.elapsedMs, at: t };
    setStopped(null);
    if (state.bluetoothMic && !bluetoothShown.current) {
      // The core checks the microphone just after the start; said once per recording.
      bluetoothShown.current = true;
      setBluetooth(true);
    }
    if (state.consentReminder && !reminded.current) {
      reminded.current = true;
      setReminding(true);
    }
    if (state.screens?.on && !screensShown.current) {
      screensShown.current = true;
      setScreensNotice(true);
    }
  }, []);

  const refresh = useCallback(() => api.recordingState().then(apply).catch(() => undefined), [apply]);

  useEffect(() => {
    let alive = true;
    let heardEvent = false;
    api.recordingState().then((state) => {
      if (alive && !heardEvent) apply(state);
    }).catch(() => undefined);
    const subscriptions = [
      listenTo("recording:state", (state) => {
        heardEvent = true;
        apply(state);
      }),
      listenTo("recording:marked", (payload) => {
        setMark(payload);
        setMarkAt(Date.now());
        api.markerTags().then(setTags).catch(() => undefined);
      }),
      listenTo("capture:far_side", (payload) => setFarSide(payload.silent ? payload : null)),
      // A press of Capture screen now that came to nothing after all (the screen could not be read): said, never silent.
      listenTo("screens:missed", (payload) => {
        setError(payload.text);
        setFailed({ line: payload.text, again: () => void run("screens", captureNowV2, screenLine) });
      }),
      listenTo("pill:visibility", (show) => {
        setVisible(show);
        if (show) void refresh();
        else {
          setMenu(false);
          setBlocked(false);
        }
      }),
      listenTo("pill:blocked", () => setBlocked(true)),
      listenTo("pill:notice", (text) => setNotice(text)),
      listenTo("pill:stopped", (payload) => setStopped(payload.elapsedMs)),
      listenTo("pill:nothing", (line) => setSaid((was) => ({ line, seq: (was?.seq ?? 0) + 1 }))),
      // Esc, read by the core while the pill is open (its window never has the keyboard): the menu closes.
      listenTo("pill:escape", () => setMenu(false)),
    ];
    announceReady(subscriptions, () => alive);
    return () => {
      alive = false;
      subscriptions.forEach((p) => p.then((unlisten) => unlisten()).catch(() => undefined));
    };
  }, [apply, refresh]);

  const live = rec?.active ? rec : null;
  const shown = visible && live !== null;
  const running = shown && !live.paused;

  // Interpolates the timer between the core's 1 s events; a paused timer shows the frozen value.
  useEffect(() => {
    if (!running) return;
    const timer = window.setInterval(() => setNow(Date.now()), 250);
    return () => window.clearInterval(timer);
  }, [running]);

  // The watchdog: no word from the recorder for 3 s while the pill shows it running, so the pill asks the core. A
  // recording that stopped says what was saved for a few seconds and the core closes the pill; one still running
  // carries on (asked again only after another quiet 3 s).
  useEffect(() => {
    if (!running) return;
    const timer = window.setInterval(() => {
      const last = heard.current;
      if (checking.current || Date.now() - last.at < WATCHDOG_MS) return;
      checking.current = true;
      const quiet = () => {
        if (heard.current === last) heard.current = { ...last, at: Date.now() };
      };
      api.pillCheck()
        .then((state) => {
          if (!state.active && state.switching) return quiet();
          if (!state.active && !closing.current) setStopped(last.elapsedMs);
          if (state.active) quiet();
          apply(state);
        })
        .catch(quiet)
        .finally(() => {
          checking.current = false;
        });
    }, 1000);
    return () => window.clearInterval(timer);
  }, [running, apply]);

  useEffect(() => {
    if (stopped === null) return;
    const timer = window.setTimeout(() => setStopped(null), STOPPED_MS);
    return () => window.clearTimeout(timer);
  }, [stopped]);
  useEffect(() => {
    if (said === null) return;
    const timer = window.setTimeout(() => setSaid(null), NOTHING_MS);
    return () => window.clearTimeout(timer);
  }, [said]);
  // The next recording takes the pill at once.
  useEffect(() => {
    if (shown) setSaid(null);
  }, [shown]);
  // A line taller than the closed window (the longer one in Urdu: three lines) asks for the warning's room, and gives it
  // back when it goes. Its height is measured again as it changes (the Urdu face arriving after the first frame); the
  // window's own growth never changes it.
  const [tall, setTall] = useState(false);
  useLayoutEffect(() => {
    const line = said ? document.querySelector<HTMLElement>("[data-testid=pill-nothing]") : null;
    const measure = () => setTall(!!line && line.getBoundingClientRect().height > CLOSED_ROOM);
    measure();
    if (!line || typeof ResizeObserver === "undefined") return;
    const watch = new ResizeObserver(measure);
    watch.observe(line);
    return () => watch.disconnect();
  }, [said]);


  useEffect(() => {
    if (!failed) return;
    const timer = window.setTimeout(() => setFailed(null), FAILED_MS);
    return () => window.clearTimeout(timer);
  }, [failed]);
  useEffect(() => {
    if (!error) return;
    const timer = window.setTimeout(() => setError(null), ERROR_MS);
    return () => window.clearTimeout(timer);
  }, [error]);

  // The window cannot take focus, so Escape only reaches it in a plain browser; it closes the menu.
  useEffect(() => {
    if (!menu) return;
    const onKey = (e: KeyboardEvent) => {
      if (e.key === "Escape") setMenu(false);
    };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [menu]);

  // The bookmark tray closes by itself; tagging keeps it open a little longer.
  useEffect(() => {
    if (!mark) return;
    const timer = window.setTimeout(() => setMark(null), MARK_TRAY_MS);
    return () => window.clearTimeout(timer);
  }, [mark, markAt]);

  const newLook = !!ui.flags["ui_v2.recording_controls"];
  useEffect(() => {
    if (!bluetooth) return;
    const timer = window.setTimeout(() => setBluetooth(false), newLook ? PASSING_LINE_MS : BLUETOOTH_NOTICE_MS);
    return () => window.clearTimeout(timer);
  }, [bluetooth, newLook]);

  useEffect(() => {
    if (!screensNotice) return;
    const timer = window.setTimeout(() => setScreensNotice(false), SCREENS_NOTICE_MS);
    return () => window.clearTimeout(timer);
  }, [screensNotice]);


  // Dismissed is for what was on the line: something new going missing during the recording is said again.
  const missingKinds = (live?.missing ?? []).map((m) => `${m.kind}:${m.sentence}`).join();
  useEffect(() => setMissingDismissed(false), [missingKinds]);
  // The other side not being recorded (2.0.6) stays until it is heard: no dismiss.
  const notRecorded = shown ? otherSideNotRecorded(live?.missing) : null;
  const missing = shown && (!missingDismissed || notRecorded) ? missingShort(live?.missing, live?.mode) : null;
  const deviceNote = shown ? live?.deviceNote ?? null : null;
  // A microphone that changed during the recording: said once in the new look's passing line, in the window's language.
  const micNote = deviceNote && !deviceNote.warning && !deviceNote.followed && micChanged(deviceNote.text) ? deviceNote.text : null;
  useEffect(() => {
    if (micNote === micSeen.current) return;
    micSeen.current = micNote;
    if (micNote) setMicLine(micChanged(micNote));
  }, [micNote]);
  useEffect(() => {
    if (!micLine) return;
    const timer = window.setTimeout(() => setMicLine(null), PASSING_LINE_MS);
    return () => window.clearTimeout(timer);
  }, [micLine]);
  const banner = shown && !!live?.startBanner;
  // The reminder waits for the start banner (Don't record is never hidden for it), then shows for its own few seconds.
  const reminder = shown && reminding && !banner;
  useEffect(() => {
    if (!reminder) return;
    const timer = window.setTimeout(() => setReminding(false), REMINDER_MS);
    return () => window.clearTimeout(timer);
  }, [reminder]);
  // A word from the core ("Voice note saved") waits for the start banner's 5 s, so "Don't record" is never hidden for
  // it; then it shows for its own 2 s.
  useEffect(() => {
    if (!notice || banner) return;
    const timer = window.setTimeout(() => setNotice(null), NOTICE_MS);
    return () => window.clearTimeout(timer);
  }, [notice, banner]);
  // The window takes no more of the screen than it shows: it grows while the menu or the start banner shows, and gives
  // the screen back when they close. Said only when it changes (the first state is the closed one).
  // A warning (the other side not being recorded) stays under the pill with the menu or the banner open: the window
  // grows for whichever shows, or both, so neither is clipped.
  // The start banner's one line fits the closed window (with a warning, its row is made too, below).
  const expanded = shown && (menu || menuV2 || ((banner || reminder) && !!missing));
  // Closed, "not recorded" needs more room (its sentence on a line and its two buttons under it: 132 px); in the classic
  // look a one-row line that can be dismissed fits the closed pill's 84 px. The new look's pill is 40 px in Urdu and has
  // a shadow, so any row under it, a warning or the start banner, gets the warning's room (PILL-07). With the menu
  // open, any warning keeps its row above it, so the window makes room for it too (newLook: the new pill, above).
  const concealed = useConcealed();
  // "Nothing was recorded: …" as the pill closes: two lines fit the closed window; a taller one gets the warning's room
  // (never while EchoLedger is hidden from a screen share).
  // With a call's Live Assist button a failed control's short row fits the closed window: the window never grows (and
  // the windows around the pill never move) for a line that lasts seconds.
  const warning = (shown && ((!!missing && (!!notRecorded || expanded || newLook)) || (newLook && (banner || reminder) && !expanded))) || (!shown && !concealed && nothing !== null && tall);
  const sent = useRef("false:false");
  /** Where the pill is drawn in its window and opens towards (the core says, from where it placed the window): against
   * the side of the display it is near, at the window's bottom when it is low on the display. */
  const [opensTo, setOpensTo] = useState<PillAnchor | null>(null);
  const learnAnchor = useCallback((answer: PillAnchor | null | undefined) => {
    if (answer) setOpensTo((was) => (was && was.up === answer.up && was.side === answer.side ? was : answer));
  }, []);
  useEffect(() => {
    if (!shown) return;
    void api.pillAnchor().then(learnAnchor).catch(() => undefined);
    const un = listenTo("pill:anchor", learnAnchor);
    return () => void un.then((f) => f()).catch(() => undefined);
  }, [shown, learnAnchor]);
  const prepare = useCallback(() => api.pillAnchor().then(learnAnchor).catch(() => undefined), [learnAnchor]);
  /** Grows the window first (towards the middle of the screen) and then lets the menu be drawn, never clipped. */
  const growFirst = useCallback(async () => {
    const withWarning = shown && !!missing;
    sent.current = `true:${withWarning}`;
    learnAnchor(await api.pillExpanded(true, withWarning).catch(() => null));
  }, [shown, missing, learnAnchor]);
  useEffect(() => {
    const key = `${expanded}:${warning}`;
    if (sent.current === key) return;
    sent.current = key;
    api.pillExpanded(expanded, warning).then(learnAnchor).catch(() => undefined);
  }, [expanded, warning, learnAnchor]);
  // A pill low on the screen sits at its window's bottom and what it opens goes over it, so the window grows upwards
  // around it and it never moves; near a side it is drawn against that side and opens towards the middle.
  const up = !!opensTo?.up;
  const placed = `${up ? " pill-root--up" : ""}${opensTo && opensTo.side !== "centre" ? ` pill-root--${opensTo.side}` : ""}`;
  // The account's storage while recording (STO-C): urgent or full, quieter than what the recording itself is missing.
  const storage = shown ? live?.storage ?? null : null;
  const tray = menu && shown ? "menu" : banner ? "start" : reminder ? "reminder" : notice && shown ? "notice" : mark ? "mark" : deviceNote?.warning ? "device" : missing ? "missing" : farSide && running ? "warn" : deviceNote ? "device" : storage ? "storage" : bluetooth && shown ? "bluetooth" : screensNotice && shown && live?.screens?.on ? "screens" : null;
  // With the menu or the banner open, the warning keeps its row above them.
  const warningWithOpen = (menu || banner || reminder) && !!missing;
  useHitRegions([shown, menu, tray, warningWithOpen, concealed, blocked, !!failed]);

  /** Live Assist from the pill (its button, More › Get help on this call): the card, or Live Assist on this call. The card
   * asking about a running session, or another click's start, is no failure; the plan's refusal says its own words. */
  const openAssist = () => {
    setAssistPending(true);
    void run("assist", () => api.assistOpen().catch((e) => {
      if (assistButtonFailure(e)) throw e;
    }), (e) => assistButtonFailure(e)?.line ?? FAILED.assist).finally(() => setAssistPending(false));
  };
  /** Runs one command at a time; on failure shows the message (the new look: its own line, and Retry runs `again`, else
   * the command once more) and resyncs with the core. */
  const run = async (action: Action, command: () => Promise<unknown>, line: string | ((e: unknown) => string) = FAILED[action], again?: () => void) => {
    if (busy.current) return;
    busy.current = action;
    setFailed(null);
    try {
      await command();
    } catch (e) {
      setError(errorMessage(e));
      const said = typeof line === "string" ? line : line(e);
      // A sentence that says what to do (resume, turn screens on, allow capture, the plan that has Live Assist) has no
      // Retry: a press again won't help.
      const retry = action === "assist" ? said === FAILED.assist
        : action !== "screens" || said === FAILED.screens || said === SCREEN_PRESS_WORDS[SCREEN_PRESS_WORDS.length - 1];
      setFailed({ line: said, retry, again: again ?? (() => void run(action, command, line)) });
    } finally {
      busy.current = null;
      closing.current = false;
      await refresh();
    }
  };

  /** Optimistic local change, so the click answers at once; the core's state follows. */
  const patch = (change: Partial<RecordingState>) => {
    if (!rec) return;
    apply({ ...rec, elapsedMs: elapsedAt(anchor, Date.now()), ...change });
  };

  const togglePause = () => {
    if (!rec || busy.current) return;
    const paused = rec.paused;
    patch({ paused: !paused });
    void run("pause", paused ? api.resumeRecording : api.pauseRecording, paused ? "Couldn't resume" : "Couldn't pause");
  };

  /** The new look says "Saving…" while Stop and save keeps the recording; classic's pill goes at once. */
  const [saving, setSaving] = useState(false);
  const stop = () => {
    if (busy.current) return;
    closing.current = true;
    if (ui.flags["ui_v2.recording_controls"]) setSaving(true);
    else setVisible(false);
    void run("stop", api.stopRecording, FAILED.stop, stop).finally(() => setSaving(false));
  };

  /** The menu's choice (and the banner's Don't record): Stop and delete ends the recording now, with Undo after it;
   * Transcribe this call and Save audio only are what happens when the call ends (no card then). */
  const choose = (choice: CallChoice) => {
    if (busy.current) return;
    setMenu(false);
    if (choice === "delete") {
      closing.current = true;
      setVisible(false);
      void run("cancel", () => api.callChoice("delete"));
      return;
    }
    patch({ callChoice: choice });
    void run("choice", () => api.callChoice(choice));
  };

  const toggleCaptions = () => {
    if (!rec || busy.current) return;
    patch({ captions: !rec.captions });
    void run("captions", api.toggleCaptions);
  };

  // The window cannot open a menu, so the chip steps through the languages; captions reconnect in the new one.
  const cycleLanguage = () => {
    if (!rec || busy.current) return;
    const next = nextLanguage(rec.language);
    patch({ language: next });
    void run("language", () => api.setRecordingLanguage(next));
  };

  const markNow = () => void run("mark", api.markMoment);

  // One click turns screens off for this recording (the recording goes on), and on again the same way (SCR-01).
  const toggleScreens = () => {
    if (!rec?.screens || busy.current) return;
    const resume = rec.screens.reason === "you";
    setScreensNotice(false);
    patch({ screens: resume ? { ...rec.screens, on: true, reason: null } : { ...rec.screens, on: false, reason: "you" } });
    void run("screens", () => api.screensPause(!resume));
  };

  const tagMark = (tag: string) => {
    if (!mark) return;
    const next = mark.tag === tag ? null : tag;
    setMark({ ...mark, tag: next });
    setMarkAt(Date.now());
    api.tagLastMark(next, mark.note).catch((e) => setError(errorMessage(e)));
  };

  const undoMark = () => {
    setMark(null);
    api.undoMark().catch((e) => setError(errorMessage(e)));
  };

  const hide = () => {
    if (busy.current) return;
    closing.current = true;
    setVisible(false);
    void run("hide", () => api.setPillHidden(true));
  };

  // A press on the body or on the pill's face (its summary, `data-drag`; other buttons stay buttons) that moves 4 px asks
  // the core for the system's drag, once: the system moves the window from there and the core keeps where it is
  // dropped. The window's position is never set from here. A press that did not move is the face's click.
  const pressBody = (e: MouseEvent<HTMLDivElement>) => {
    const target = e.target as Element;
    if (e.button !== 0 || (target.closest("button") && !target.closest("[data-drag]"))) return;
    e.preventDefault();
    dragged.current = false;
    press.current = { x: e.screenX, y: e.screenY, dragging: false };
  };
  /** The click a drag ends in (if the system lets one through) does not open or close anything. */
  const swallowDragClick = (e: MouseEvent<HTMLDivElement>) => {
    if (!dragged.current) return;
    dragged.current = false;
    e.preventDefault();
    e.stopPropagation();
  };

  useEffect(() => {
    const move = (e: globalThis.MouseEvent) => {
      const held = press.current;
      if (!held || held.dragging) return;
      // The button came up outside the window: that press is over.
      if (!(e.buttons & 1)) {
        press.current = null;
        return;
      }
      if (Math.hypot(e.screenX - held.x, e.screenY - held.y) < DRAG_THRESHOLD_PX) return;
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

  const v2 = !!ui.flags["ui_v2.recording_controls"];
  if (!shown || !live || concealed || flagsFor !== runKey) {
    if (blocked && !concealed && !live) {
      const freeUp = () => void api.storageOpenFreeUp().catch(() => undefined);
      return v2 ? (
        <div className="pill-root el-root el-embedded">
          <div className="el-pill-stack">
            <div className="el-pill el-pill--stopped el-pill--blocked" data-material data-hit role="alert" data-testid="pill-blocked">
              <span className="el-pill__line" dir="auto">{PILL_NOT_RECORDED}</span>
              <button type="button" className="el-pill__retry" onClick={freeUp}><span aria-hidden="true">· </span>Free up space</button>
            </div>
          </div>
        </div>
      ) : (
        <div className="pill-root">
          <div className="rec-pill stopped" data-hit role="alert" data-testid="pill-blocked">
            <span className="rec-source rec-notice"><span className="rec-label">{PILL_NOT_RECORDED}</span></span>
            <button type="button" className="rec-text-btn" onClick={freeUp}>Free up space</button>
          </div>
        </div>
      );
    }
    // Stop on a recording that heard nothing: said where Stop was pressed, whole (it wraps), nothing to click.
    if (nothing !== null && !concealed) {
      return v2 ? (
        <div className={`pill-root el-root el-embedded${placed}`}>
          <div className="el-pill-stack">
            <div className="el-pill el-pill--stopped el-pill--said" lang={URDU.test(nothing) ? "ur" : undefined} data-material role="alert" data-testid="pill-nothing"><span className="el-pill__line" dir="auto">{nothing}</span></div>
          </div>
        </div>
      ) : (
        <div className={`pill-root${placed}`}>
          <div className="rec-pill stopped said" lang={URDU.test(nothing) ? "ur" : undefined} role="alert" data-testid="pill-nothing"><span className="rec-source rec-notice"><span className="rec-label" dir="auto">{nothing}</span></span></div>
        </div>
      );
    }
    if (stopped === null || concealed) return <div className="pill-root" />;
    // What was kept of a recording that stopped by itself, for a few seconds; nothing to click.
    return v2 ? (
      <div className="pill-root el-root el-embedded">
        <div className="el-pill-stack">
          <div className="el-pill el-pill--stopped" data-material role="status" data-testid="pill-stopped"><span className="el-pill__line" dir="auto">{stoppedLine(stopped)}</span></div>
        </div>
      </div>
    ) : (
      <div className="pill-root">
        <div className="rec-pill stopped" role="status" data-testid="pill-stopped"><span className="rec-source rec-notice"><span className="rec-label">{stoppedLine(stopped)}</span></span></div>
      </div>
    );
  }

  const paused = live.paused;
  const screens = live.screens ? screensButton(live.screens) : null;
  const label = sourceLabel(live.sourceApp);
  const elapsed = formatTimer(elapsedAt(anchor, now));
  const [me, client] = live.levels;

  if (v2) {
    return (
      <div className={`pill-root el-root el-embedded${placed}`} onMouseDown={pressBody} onClickCapture={swallowDragClick}>
        <Suspense fallback={null}>
          <RecordingPillV2
            onMenu={setMenuV2}
            beforeOpen={growFirst}
            onPrepare={prepare}
            anchor={opensTo}
            model={{
              elapsed, name: pillLabel(live), shortcuts: keys, saving, paused, captions: live.captions, language: languageChip(live.language, "en"), notice: banner ? null : notice,
              // One calm line: a failed control first (Retry), then what the recording is missing right now.
              problem: failed ? { text: failed.line, retry: failed.retry ?? true, click: true } : deviceNote?.warning ? { text: deviceNote.short ?? deviceNote.text, detail: deviceNote.text, retry: false, kind: deviceNote.device === "mic" ? "mic" : "no_sound" }
                : farSide && running ? { text: "Not hearing the other side", retry: false, kind: "no_sound" } : null,
              // Their voice moved to the device the call app plays on (Windows 10): its line under the pill for its 3 s; else
              // a microphone that changed, or a Bluetooth one, for PASSING_LINE_MS, beside the microphone. Never over an error:
              // the pill's warning and problem lines come first.
              news: deviceNote && !deviceNote.warning && deviceNote.followed ? { text: deviceNote.text, name: deviceNote.name ?? null }
                : micLine ? { text: micChangedLine(micLine), name: micLine.name, mic: true }
                  : bluetooth ? { text: t(BLUETOOTH_NOTE), name: null, mic: true } : null,
              screens: live.screens ? { on: live.screens.on, count: live.screens.count, reason: live.screens.reason } : null,
              call: live.mode === "call", choice: live.callChoice ?? null, defaultChoice: live.defaultChoice ?? null, banner, reminder, shareHide, share: share.view, shareWindows, screensAuto: live.screensAuto,
              assistHidden: !!live.assistCardHidden, assistHelp: !!live.assistHelp, storage: live.storage ?? null,
              assistButton: !!live.assistButton, assistRunning: !!live.assistRunning, assistBusy: assistPending || !!live.assistStarting, assistStreamStarting: !!live.assistStreamStarting,
              warning: missing ? { text: missing, sentence: notRecorded?.sentence ?? live.missing?.[0]?.sentence ?? missing, notRecorded: !!notRecorded, waits: notRecorded?.otherSide === "not_yet" } : null,
            }}
            actions={{
              onCaptions: toggleCaptions, onPause: togglePause, onStop: stop, onScreens: toggleScreens, onRetry: () => failed?.again(),
              onCapture: () => void run("screens", captureNowV2, screenLine), onLanguage: cycleLanguage, onChoice: choose,
              onAutoSlides: (on) => void run("slides", () => api.screensSetAutomatic(on)),
              onAllowScreens: () => void api.screensPermission().catch(() => undefined),
              onHideFromShares: (choice) => void run("shares", () => api.pillHideFromShares(choice), choice ? FAILED.shares : FAILED_SHOW),
              onShareToggle: share.toggle,
              // Through the core, as the menu bar's pick (the pill's own command changes only the pill).
              onShareWindow: (which, shown) => void run("shares", () => api.pillShareWindow(which), shown ? FAILED_SHOW : FAILED.shares),
              onOpenSettings: () => void api.openPrivacySettings("system_audio").catch(() => undefined),
              onRetrySystem: () => void api.captureRetrySystem().catch(() => undefined),
              onDismissWarning: () => setMissingDismissed(true),
              onReminderDone: () => setReminding(false),
              onShowAssist: () => void api.assistCardShow().catch(() => undefined),
              onAssistNow: () => openAssist(),
              // The card asking about a session on another device is no failure; the plan's refusal says its own words.
              onAssist: () => openAssist(),
            }} />
        </Suspense>
      </div>
    );
  }

  // The other side not being recorded: the sentence on a line of its own, whole, and its two buttons under it.
  const missingRow = missing && (notRecorded ? (
    <div className="mark-tray warn stacked" lang="en" data-hit data-testid="missing-permission" role="alert" title={notRecorded.sentence}>
      <span className="mark-line"><WarningIcon size={14} /><span className="mark-text whole">{missing}</span></span>
      {notRecorded.otherSide !== "not_yet" && <span className="mark-buttons">
        <button type="button" className="rec-text-btn" title={notRecorded.sentence} onClick={() => void api.openPrivacySettings("system_audio").catch(() => undefined)}>Open System Settings</button>
        <button type="button" className="rec-text-btn" onClick={() => void api.captureRetrySystem().catch(() => undefined)}>Try again</button>
      </span>}
    </div>
  ) : (
    <div className="mark-tray warn" data-hit data-testid="missing-permission" role="alert" title={live?.missing?.[0]?.sentence}>
      <WarningIcon size={14} />
      <span className="mark-text">{missing}</span>
      <button type="button" className="rec-btn" aria-label="Dismiss warning" title="Dismiss" onClick={() => setMissingDismissed(true)}><MinimizeIcon size={14} /></button>
    </div>
  ));

  return (
    <div className={`pill-root${placed}`} onClickCapture={swallowDragClick}>
      <div className={`rec-pill${paused ? " paused" : ""}${share.view?.toggle ? ` el-share-frame el-share-frame--${share.view.shown ? "shown" : "hidden"}` : ""}`} data-hit data-testid="recording-pill" role="toolbar"
        aria-label="Recording controls" onMouseDown={pressBody}>
        <button type="button" className="rec-choice" data-testid="pill-choice" data-drag aria-haspopup="menu" aria-expanded={menu} aria-controls="rec-menu"
          aria-label={`${paused ? "Paused" : "Recording"} ${elapsed}. ${menu ? "Hide" : "Show"} what happens to this recording`}
          onClick={() => { if (menu) setMenu(false); else void growFirst().then(() => setMenu(true)); }}>
          <span className="rec-status">
            <span className="rec-dot" aria-hidden="true" />
            <span className="rec-state">{paused ? "Paused" : "REC"}</span>
          </span>
          <span className="rec-timer" data-testid="pill-timer">{elapsed}</span>
        </button>
        {error ? (
          <span className="rec-source rec-error" role="alert" title={error}><span className="rec-label">{error}</span></span>
        ) : (
          <span className="rec-source" title={label}>
            <SourceAppIcon app={live.sourceApp ?? "other"} size={14} />
            <span className="rec-label">{label}</span>
          </span>
        )}
        {isTwoChannel(live.mode) && (
          <span className="rec-meters" data-testid="pill-meters">
            <span className="rec-meter me" title="Me" aria-hidden="true"><span style={fillHeight(meterLevel(me))} /></span>
            <span className="rec-meter client" title="Client" aria-hidden="true"><span style={fillHeight(meterLevel(client))} /></span>
          </span>
        )}
        <span className="rec-actions">
            {share.view?.toggle
              ? <ShareToggle view={share.view} compact testId="pill-share" onToggle={() => { share.toggle(); setShareSaid(true); }} />
              : <PrivacyBadge compact />}
            <PillButton label={paused ? "Resume recording" : "Pause recording"} onClick={togglePause}>
              {paused ? <PlayIcon size={14} /> : <PauseIcon size={14} />}
            </PillButton>
            <PillButton label="Stop recording" className="stop" onClick={stop}><StopIcon size={14} /></PillButton>
            <PillButton label="Bookmark this moment" onClick={markNow}><BookmarkIcon size={15} /></PillButton>
            <button type="button" className="rec-lang" data-testid="pill-language" onClick={cycleLanguage}
              aria-label={`Language: ${languageLabel(live.language, "en")}. Click to change`} title={`Language: ${languageLabel(live.language, "en")} (click to change)`}>
              {languageChip(live.language, "en")}
            </button>
            {screens && live.screens && (
              <button type="button" className={`rec-btn rec-screens${live.screens.on ? " on" : screens.on ? " held" : " off"}`} data-testid="pill-screens"
                aria-label={screens.name} title={screens.tip} onClick={toggleScreens}>
                {screens.on ? <MonitorIcon size={15} /> : <LucideMonitorOffIcon size={15} />}
              </button>
            )}
            <PillButton label={live.captions ? "Turn captions off" : "Turn captions on"} pressed={live.captions} onClick={toggleCaptions}>
              <CaptionsIcon size={15} />
            </PillButton>
            <PillButton label="Hide controls" onClick={hide}><MinimizeIcon size={15} /></PillButton>
        </span>
      </div>
      {warningWithOpen && missingRow}
      {shareSaid && !warningWithOpen && !tray && share.view && <ShareLine view={share.view} className="rec-share" />}
      {tray === "menu" && (
        <div className="rec-menu" id="rec-menu" lang="en" data-hit role="menu" aria-label={CALL_WORDS.setting_title} data-testid="pill-menu">
          {PILL_MENU.filter((m) => live.mode === "call" || m.choice === "delete").map((m) => (
            <button key={m.choice} type="button" role={m.choice === "delete" ? "menuitem" : "menuitemradio"}
              aria-checked={m.choice === "delete" ? undefined : live.callChoice === m.choice} className={`rec-menu-item${m.choice === "delete" ? " danger" : ""}`}
              onClick={() => choose(m.choice)}>
              <span className="rec-menu-mark" aria-hidden="true">{live.callChoice === m.choice ? <CheckIcon size={14} /> : m.choice === "delete" ? <TrashIcon size={14} /> : null}</span>
              {m.label}
            </button>
          ))}
        </div>
      )}
      {tray === "start" && (
        <div className="mark-tray note" lang="en" data-hit data-testid="start-banner" role="status">
          <span className="rec-dot" aria-hidden="true" />
          <span className="mark-text" dir="auto">{CALL_WORDS.start_banner}</span>
          <button type="button" className="rec-text-btn" onClick={() => choose("delete")}>{CALL_WORDS.dont_record}</button>
        </div>
      )}
      {tray === "reminder" && (
        <div className="mark-tray note" data-hit data-testid="consent-reminder" role="status">
          <span className="mark-text" dir="auto">{REMINDER_WORDS.line}</span>
          <button type="button" className="rec-text-btn" onClick={() => setReminding(false)}>{REMINDER_WORDS.ok}</button>
        </div>
      )}
      {tray === "notice" && (
        <div className="mark-tray note" data-testid="pill-notice" role="status">
          <CheckIcon size={14} />
          {/* The core says it in the window's language (words.rs): Urdu reads right to left. */}
          <span className="mark-text" dir="auto">{notice}</span>
        </div>
      )}
      {tray === "mark" && mark && (
        <div className="mark-tray" data-hit data-testid="mark-tray" role="group" aria-label="Bookmark">
          <span className="mark-done">Bookmarked {formatTimer(mark.atMs)}</span>
          <span className="mark-tags">
            {tags.map((tag) => (
              <button type="button" key={tag} className="mark-tag" aria-pressed={mark.tag === tag} onClick={() => tagMark(tag)}>{tag}</button>
            ))}
          </span>
          <button type="button" className="rec-text-btn" onClick={undoMark}>Undo</button>
        </div>
      )}
      {tray === "warn" && farSide && (
        <div className="mark-tray warn" data-hit data-testid="far-side-warning" role="alert">
          <WarningIcon size={14} />
          <span className="mark-text">Not hearing the other side for {farSide.seconds} s. Check the call's speaker or device.</span>
          <button type="button" className="rec-btn" aria-label="Dismiss warning" title="Dismiss" onClick={() => setFarSide(null)}><MinimizeIcon size={14} /></button>
        </div>
      )}
      {tray === "device" && deviceNote && (
        <div className={`mark-tray mark-device ${deviceNote.warning ? "warn" : "note"}`} dir={URDU.test(deviceNote.text) ? "rtl" : undefined} lang={URDU.test(deviceNote.text) ? "ur" : undefined}
          data-hit data-testid="device-notice" role={deviceNote.warning ? "alert" : "status"} title={deviceNote.text}>
          {deviceNote.warning ? <WarningIcon size={14} /> : deviceNote.followed ? <LucideAudioLinesIcon size={14} /> : <MicIcon size={14} />}
          <DeviceLine note={deviceNote} />
        </div>
      )}
      {tray === "missing" && missingRow}
      {tray === "storage" && storage && (
        <div className={`mark-tray ${storage === "full" ? "warn" : "note"}`} data-hit data-testid="pill-storage" role="status">
          <WarningIcon size={14} />
          <span className="mark-text">{PILL_STORAGE[storage]}</span>
          <button type="button" className="rec-text-btn" onClick={() => void api.storageOpenFreeUp().catch(() => undefined)}>Free up space</button>
        </div>
      )}
      {tray === "screens" && (
        <div className="mark-tray note" data-hit data-testid="screens-notice" role="status">
          <MonitorIcon size={14} />
          <span className="mark-text">Screens on for this meeting</span>
          <button type="button" className="rec-text-btn" onClick={toggleScreens}>Pause</button>
        </div>
      )}
      {tray === "bluetooth" && (
        <div className="mark-tray note" data-hit data-testid="bluetooth-notice" role="status">
          <MicIcon size={14} />
          <span className="mark-text">{BLUETOOTH_NOTE}</span>
          <button type="button" className="rec-btn" aria-label="Dismiss notice" title="Dismiss" onClick={() => setBluetooth(false)}><MinimizeIcon size={14} /></button>
        </div>
      )}
    </div>
  );
}

/**
 * The core's device line in the tray (its row right to left when the line is Urdu). The follow's news (in the window's
 * language, words.rs) reads in its own direction, and when it is too long its device's name is cut (CutName), never the
 * words round it. Every other line as it was.
 */
function DeviceLine({ note }: { note: DeviceNote }) {
  const parts = note.followed ? aroundName(note.text, note.name) : null;
  if (!parts) return <span className="mark-text">{note.text}</span>;
  const urdu = URDU.test(note.text);
  const [before, device, after] = parts;
  return (
    <span className="mark-text mark-text--named" dir={urdu ? "rtl" : "ltr"} lang={urdu ? "ur" : undefined}>
      {before && <span className="mark-words">{before}</span>}
      <CutName name={device} className="mark-name" hidden="sr-only" />
      {after && <span className="mark-words">{after}</span>}
    </span>
  );
}

function PillButton({ label, onClick, pressed, className, children }: {
  label: string;
  onClick: () => void;
  pressed?: boolean;
  className?: string;
  children: ReactNode;
}) {
  return (
    <button type="button" className={`rec-btn${className ? ` ${className}` : ""}`} aria-label={label} title={label}
      aria-pressed={pressed} onClick={onClick}>
      {children}
    </button>
  );
}
