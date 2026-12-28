import { processName } from "./format";
// Pure helpers behind the recording pill, the after-call toast and chip, and the ask chip (unit-tested in
// controls.test.ts).
import { SOURCE_APP_LABELS, formatDuration, timestamp } from "./format";
import type { AskPayload, MissingPermission, PendingItem, PermissionsStatus, RecordingState } from "./ipc";
import { t } from "../i18n";

/** The button that opens the system's privacy settings, in the platform's words (none where there is no such page). */
export const SETTINGS_LABEL: Record<PermissionsStatus["platform"], string> = { macos: "Open System Settings", windows: "Open Windows Settings", other: "" };

/**
 * Display label of a `source_app` value; unknown values read as words instead of a raw id. `other` (or none) is a
 * Recording: Record now's recording in the room is one (REC-02), so the pill says so.
 */
export function sourceLabel(app: string | null | undefined): string {
  const key = app || "other";
  if (key === "other") return "Recording";
  const known = SOURCE_APP_LABELS[key];
  if (known) return known;
  const words = key.split("_").filter(Boolean).join(" ");
  return words.charAt(0).toUpperCase() + words.slice(1);
}

/**
 * Record now with no meeting on (REC-02): the people in the room, through the microphone, Source `other` (the core's
 * `call_guard::IN_PERSON_SOURCE`). A recording, not a voice note, though it takes the microphone alone as one does.
 */
export function isInPerson(r: { mode: string | null; sourceApp: string } | null | undefined): boolean {
  return r?.mode === "mic_note" && r.sourceApp === "other";
}

/** A voice note spoken into the microphone (New voice note, N): mic_note, but not Record now's recording in the room. */
export function isMicNote(r: { mode: string | null; sourceApp: string } | null | undefined): boolean {
  return r?.mode === "mic_note" && !isInPerson(r);
}

/** Voice notes capture one side only (the microphone or the audio playing), so they get no Me/Client meters. */
export function isTwoChannel(mode: RecordingState["mode"]): boolean {
  return mode !== "voice_note" && mode !== "mic_note";
}

/** The pill timer: `m:ss` under an hour, `h:mm:ss` from an hour, always with seconds, `0:00` at the start. */
export function formatTimer(ms: number): string {
  return timestamp(Number.isFinite(ms) ? ms : 0);
}

/** Level bar fill (0-1) for an RMS level; same scale as the Record view meters (RMS 0.25 fills the bar). */
export function meterLevel(rms: number): number {
  if (!Number.isFinite(rms) || rms <= 0) return 0;
  return Math.min(1, rms * 4);
}

/**
 * The pill timer between the core's once-a-second `recording:state` events: the last known elapsed time and the
 * local clock reading it belongs to. Paused anchors stand still.
 */
export interface TimerAnchor {
  elapsedMs: number;
  at: number;
  running: boolean;
}

export function elapsedAt(anchor: TimerAnchor | null, now: number): number {
  if (!anchor) return 0;
  return anchor.running ? anchor.elapsedMs + Math.max(0, now - anchor.at) : anchor.elapsedMs;
}

/**
 * The anchor after a new state arrives. Events land a little after the core measured them, so a running timer
 * that is already ahead by less than a second keeps its own value instead of stepping back; anything else
 * (start, pause, resume, a new recording, a large correction) takes the core's value.
 */
export function nextAnchor(prev: TimerAnchor | null, state: Pick<RecordingState, "active" | "paused" | "elapsedMs">, now: number): TimerAnchor {
  const running = state.active && !state.paused;
  if (!state.active) return { elapsedMs: 0, at: now, running: false };
  if (!running || !prev || !prev.running) return { elapsedMs: state.elapsedMs, at: now, running };
  const shown = elapsedAt(prev, now);
  const behind = shown - state.elapsedMs;
  return { elapsedMs: behind > 0 && behind < 1000 ? shown : state.elapsedMs, at: now, running: true };
}

/**
 * What the after-call toast and chip call a recording (v1.5): its own title, else "Call with <name>" when the meeting
 * app named the other side, else the app ("WhatsApp"); voice notes read "Voice note", an unknown app "Call".
 */
export function afterCallTitle(item: { title?: string | null; callerName?: string | null; sourceApp: string; mode: PendingItem["mode"] }): string {
  const title = item.title?.trim();
  if (title) return title;
  if (item.mode !== "call") return "Voice note";
  const caller = item.callerName?.trim();
  if (caller) return `Call with ${caller}`;
  return !item.sourceApp || item.sourceApp === "other" ? "Call" : sourceLabel(item.sourceApp);
}

/** A recording's length on the after-call toast and chip (`4:12`); a zero-length one still reads `0:00`. */
export function reviewDuration(ms: number): string {
  return formatDuration(ms) || "0:00";
}

/** Seconds (with fractions) until `deadlineAt`, never below zero; null without a valid deadline. */
export function secondsLeft(deadlineAt: string | null, now: number): number | null {
  if (!deadlineAt) return null;
  const deadline = Date.parse(deadlineAt);
  if (Number.isNaN(deadline)) return null;
  return Math.max(0, (deadline - now) / 1000);
}

/**
 * Who the ask chip (its first look) names: the browser's site when the core knows it, else the app as people know it,
 * never its bundle id or file name (CA-A6). A process the system won't name is "An app" (BA-09).
 */
export function askSubject(ask: AskPayload): string {
  const named = (ask.browser ? ask.product?.trim() || ask.site?.trim() : null) || ask.app?.trim();
  if (named) return named;
  return ask.name.trim().toLowerCase() === "a protected process" ? "An app" : processName(ask.name);
}

/** A site means "this site" and its absence "this app"; a browser's tab whose site can't be told has no such rule. */
export function alwaysIgnoreLabel(ask: AskPayload): string | null {
  if (ask.canRule === false) return null;
  return ask.browser && ask.site ? "Always ignore this site" : ask.browser ? null : "Always ignore this app";
}

/** How long the ask chip stays: the payload's `seconds`, 8 when missing or invalid. */
export function askSeconds(ask: AskPayload): number {
  return Number.isFinite(ask.seconds) && ask.seconds > 0 ? ask.seconds : 8;
}

/**
 * A call's other side the recording itself found not recorded (2.0.6): a tap that failed or gives buffers with no
 * data (System Audio Recording), or one that heard only silence for the call's first 10 s while it played sound. None
 * otherwise.
 */
export function otherSideNotRecorded(missing: MissingPermission[] | undefined): MissingPermission | null {
  return (missing ?? []).find((m) => !!m.otherSide) ?? null;
}

/** What the pill and the captions say when the system does not let a recording use something (one short line). */
export function missingShort(missing: MissingPermission[] | undefined, mode?: RecordingState["mode"]): string | null {
  const kinds = (missing ?? []).map((m) => m.kind);
  const found = otherSideNotRecorded(missing);
  // The computer has not opened its sound yet: that is no missing permission, and the sentence is said whole.
  if (found?.otherSide === "not_yet" && !kinds.includes("microphone")) return found.sentence;
  if (found && !kinds.includes("microphone")) return found.otherSide === "no_sound" ? "Can't hear your computer's sound" : "The other side isn't being recorded";
  if (kinds.includes("microphone") && kinds.includes("system_audio")) return "Nothing is being recorded: no permission";
  // A note has one side, so without it nothing is being recorded.
  if ((mode === "mic_note" && kinds.includes("microphone")) || (mode === "voice_note" && kinds.includes("system_audio"))) return "Nothing is being recorded: no permission";
  if (kinds.includes("microphone")) return "No microphone: recording the other side";
  if (kinds.includes("system_audio")) return "No system audio: recording your voice";
  return null;
}

/** The core's line when the recording's microphone changes (audio/devices.rs moved_sentence, English, for its 8 s). */
const MIC_CHANGED = /^Microphone changed(?: to (.+))?\. Still recording\.$/;

/**
 * The new microphone's name when `text` is the core's line for a microphone that changed during the recording (pure):
 * `{ name: null }` when the core had no name for it, null for any other line (the sound output's, a warning's).
 */
export function micChanged(text: string): { name: string | null } | null {
  const found = MIC_CHANGED.exec(text.trim());
  return found ? { name: found[1]?.trim() || null } : null;
}

/** The changed microphone's line in the window's language, the name isolated in Urdu (t's values): "Mic", so a
 * name such as AirPods Pro fits the pill's one row whole (the core's "Microphone changed to …" did not, nor its Urdu). */
export function micChangedLine(change: { name: string | null }): string {
  return change.name ? t("Mic changed to :device. Still recording.", { device: change.name }) : t("Mic changed. Still recording.");
}

/**
 * A line from the core that names a device, split round the name (pure): the words before it, the name, the words
 * after it, so a row too short for the line cuts the name and keeps the sentence. In Urdu the core isolates the name
 * (U+2068 … U+2069): those marks go, as the name's own element isolates it. Null without a name, or when the line
 * doesn't hold the name exactly once (a catalogue that says it another way): the row shows the line whole, as before.
 */
export function aroundName(text: string, name: string | null | undefined): [string, string, string] | null {
  if (!name) return null;
  for (const said of [`\u2068${name}\u2069`, name]) {
    const at = text.indexOf(said);
    if (at < 0) continue;
    if (text.indexOf(said, at + 1) >= 0) return null;
    return [text.slice(0, at), name, text.slice(at + said.length)];
  }
  return null;
}
