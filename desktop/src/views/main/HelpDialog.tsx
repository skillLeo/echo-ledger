// Help & shortcuts (v1.6, P4.1): every key of the window in one place ("?" opens it), the global shortcuts as set in
// Settings › Keyboard shortcuts, and where to read more (answers to common questions in Settings › Help); how to get a
// screenshot of EchoLedger and what to send for support. It fits the window: the lists scroll, the title and buttons stay.
import { shortcutOf } from "../../v2/actions/registry";
import { useEffect, useState } from "react";
import { t, type Lang } from "../../i18n";
import { api, type Settings, type ShortcutAction } from "../../lib/ipc";
import { prettyShortcut } from "../../lib/format";
import { paletteKeys } from "../../lib/shell";
import { PLAYER_KEYS } from "../../lib/player";
import { keyedPlaceNames, keyedPlaces } from "../../v2/shell/NavRail";
import { Sheet } from "./ProjectDialogs";

/**
 * The keys of the main window (they work while EchoLedger is in front, never while typing in a field). `threeLevels`:
 * the rail · panel · page layout (ui_v2.library), whose keys replace the sidebar's "[". The lines are English keys of the
 * catalogue; `lang` is for the one that lists the rail's places, which are joined here.
 */
import { usePrivacyMode } from "../../components/ShareVisibility";
export function windowKeys(platform: string, threeLevels = false, zoom = false, lang: Lang = "en"): readonly (readonly [string, string])[] {
  const mod = platform === "macos" ? "⌘" : "Ctrl+";
  const keys: [string, string][] = [
    [paletteKeys(platform), "Search recordings, transcripts and pages, or run a command"],
    ["/", "Search this page's list"],
    ["J / K", "Next / previous recording in the list"],
    ["Enter", "Open the recording"],
    ["X", "Select the recording (then Move, Label, Export or Delete)"],
    ["Esc", "Close the recording, a menu or a dialog"],
    ...(threeLevels ? [[shortcutOf("file.newVoiceNote", platform === "macos" ? "macos" : "windows") ?? "", "Start or stop a voice note"] as [string, string]] : []),
    [PLAYER_KEYS.toggle, "Play or pause the open recording"],
    [`${PLAYER_KEYS.back5} / ${PLAYER_KEYS.forward5}`, "Back or forward 5 seconds"],
    [`${PLAYER_KEYS.back10} / ${PLAYER_KEYS.forward10}`, "Back or forward 10 seconds"],
    [`${mod}F`, "Find in the open transcript. When no recording is open: search."],
    ["[", "Collapse or expand the sidebar"],
    ["?", "This list"],
  ];
  // UX-07: zoom, like Chrome (Ctrl + the mouse wheel too, off a Mac).
  if (zoom) keys.push([`${mod}+ / ${mod}− / ${mod}0`, platform === "macos" ? "Zoom in, zoom out, or back to 100%" : "Zoom in, zoom out, or back to 100% (Ctrl + the mouse wheel too)"]);
  return threeLevels ? keys.flatMap((row) => (row[0] === "[" ? navKeys(platform, lang) : [row])) : keys;
}

/** The three levels' own keys (PLAN_NAV_3_LEVELS §6), in place of the sidebar's "[" (one list for Help and Settings). */
export function navKeys(platform: string, lang: Lang = "en"): readonly [string, string][] {
  const mod = platform === "macos" ? "⌘" : "Ctrl+";
  const alt = platform === "macos" ? "⌥" : "Alt+";
  return [
    [`${mod}1 … ${mod}${keyedPlaces().length}`, keyedPlaceNames(lang)],
    [`${mod},`, "Open Settings"],
    [`${alt}1 … ${alt}9`, "The panel's views: the Library's, then My views"],
    [`${mod}\\`, "Hide or show the panel"],
    [`${mod}[ / ${mod}]`, "Back or forward through the Library's views and filters"],
  ];
}


export const GLOBAL_SHORTCUTS: readonly (readonly [ShortcutAction, string])[] = [
  ["record_now", "Record now"],
  ["toggle_captions", "Show / hide live captions"],
  ["toggle_saving", "Start / stop saving a recording"],
  ["dictation", "Dictation box"],
  ["mark", "Bookmark this moment"],
];

/** How to get a screenshot of EchoLedger and what to send for support (D-125). */
export const CAPTURE_HELP = "EchoLedger's windows show in your screenshots; only the live words (Live Assist, captions, translation) are hidden from them. For support, send Copy diagnostics (Settings › Screen-share privacy).";
/** The same with `ca_privacy_v2` (CA-A4): every window private in calls. */
export const CAPTURE_HELP_V2 = "In calls and with the Assistant, EchoLedger's windows are private: left out of screenshots, screen shares and recordings. Each has its own Private toggle. For support, send Copy diagnostics (Settings › Screen-share privacy).";
/** The same while the account's "Private during calls" is off (V23-11). */
export const CAPTURE_HELP_V2_OFF = "Private during calls is off: EchoLedger's windows show in screen shares and recordings during calls. Each has its own Private toggle. For support, send Copy diagnostics (Settings › Screen-share privacy).";
/** Help's capture line for the pages' privacy mode (usePrivacyMode). */
export const captureHelp = (mode: "legacy" | "private" | "shown") => (mode === "legacy" ? CAPTURE_HELP : mode === "private" ? CAPTURE_HELP_V2 : CAPTURE_HELP_V2_OFF);

export function HelpDialog({ platform, onClose, onSettings, threeLevels = false, zoom = false }: {
  platform: string; onClose: () => void; onSettings: (page: string) => void;
  /** The rail · panel · page layout: its keys in place of the sidebar's "[". */
  threeLevels?: boolean;
  /** Zoom is on (UX-07): its keys too. */
  zoom?: boolean;
}) {
  const [settings, setSettings] = useState<Settings | null>(null);
  const privacyMode = usePrivacyMode();
  useEffect(() => {
    api.settings().then(setSettings).catch(() => undefined);
  }, []);
  const go = (page: string) => {
    onClose();
    onSettings(page);
  };
  return (
    <Sheet title="Help & shortcuts" onClose={onClose} className="help-sheet" closeButton>
      <div className="help-body">
        <h3 className="help-head">In this window</h3>
        <dl className="key-list">
          {windowKeys(platform, threeLevels, zoom).map(([keys, what]) => <div key={keys}><dt><span className="kbd">{keys}</span></dt><dd>{what}</dd></div>)}
        </dl>
        <h3 className="help-head">Anywhere on this computer</h3>
        <dl className="key-list">
          {GLOBAL_SHORTCUTS.map(([action, what]) => (
            <div key={action}><dt><span className="kbd">{settings?.shortcuts[action] ? prettyShortcut(settings.shortcuts[action], platform) : "Not set"}</span></dt><dd>{what}</dd></div>
          ))}
        </dl>
        <p className="small muted">Change the shortcuts in Settings › Keyboard shortcuts. Answers to common questions are in Settings › Help.</p>
        <p className="small muted" data-testid="capture-help">{t(captureHelp(privacyMode))}</p>
      </div>
      <div className="row sheet-actions help-actions">
        <button type="button" className="btn ghost" onClick={() => go("shortcuts")}>Keyboard shortcuts</button>
        <button type="button" className="btn ghost" onClick={() => go("help")}>Help articles</button>
        <button type="button" className="btn ghost" onClick={() => go("share_privacy")}>Screen-share privacy</button>
        <span className="spacer" />
        <button type="button" className="btn primary" onClick={onClose}>Close</button>
      </div>
    </Sheet>
  );
}
