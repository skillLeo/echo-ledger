// The library's transcript player (plan B6): which line and word are being played, skipping silences, speaker
// names and grouping, the keys, and search snippets. Pure; the views only wire them to the audio element.
import type { Segment } from "./ipc";
import { wordsIn, type Lang } from "../i18n/locale.ts";
import { carriesNumber, numbersKept } from "./hintWords.ts";

export const SPEEDS = [0.5, 0.75, 1, 1.25, 1.5, 1.75, 2] as const;
/** Silences shorter than this are not skipped. */
export const SKIP_SILENCE_MS = 1500;
/** Where playback lands before the next line after a skip. */
export const SKIP_LEAD_MS = 200;

/** The line being played at `ms`: the last one that started, or -1 before the first. */
export function activeIndex(segments: Pick<Segment, "start_ms">[], ms: number): number {
  let lo = 0;
  let hi = segments.length - 1;
  let found = -1;
  while (lo <= hi) {
    const mid = (lo + hi) >> 1;
    if (segments[mid].start_ms <= ms) {
      found = mid;
      lo = mid + 1;
    } else {
      hi = mid - 1;
    }
  }
  return found;
}

/** The word being spoken within a line at `ms`, or -1. */
export function activeWord(words: { start_ms: number }[] | undefined, ms: number): number {
  if (!words) return -1;
  let found = -1;
  for (let i = 0; i < words.length && words[i].start_ms <= ms; i++) found = i;
  return found;
}

/** With "Skip silence": where to jump when `ms` sits in a silence longer than 1.5 s before the next line, else null. */
/** A word below this confidence (0-1) is shown as uncertain: dotted underline, a click plays it (the server's threshold). */
export const UNCERTAIN_BELOW = 0.5;

export function uncertainWord(word: { confidence?: number | null }): boolean {
  return typeof word.confidence === "number" && word.confidence < UNCERTAIN_BELOW;
}

/** Whether a line has a word the engine was not sure of. */
export function hasUncertainWords(segment: Pick<Segment, "words">): boolean {
  return (segment.words ?? []).some(uncertainWord);
}

export function skipTarget(segments: Pick<Segment, "start_ms" | "end_ms">[], ms: number): number | null {
  if (segments.some((s) => s.start_ms <= ms && s.end_ms >= ms)) return null;
  const next = segments.find((s) => s.start_ms > ms);
  if (!next || next.start_ms - ms <= SKIP_SILENCE_MS) return null;
  return next.start_ms - SKIP_LEAD_MS;
}

/** The name to show for a speaker label: the renamed one when set. */
export function speakerName(names: Record<string, string> | undefined, label: string): string {
  return names?.[label]?.trim() || label;
}

/** True when a line continues the previous speaker's turn (the label is shown once per turn). */
export function continuesTurn(segments: Pick<Segment, "speaker">[], index: number): boolean {
  return index > 0 && segments[index - 1].speaker === segments[index].speaker;
}

/** The speaker labels in the transcript, in order of first appearance. */
export function speakerLabels(segments: Pick<Segment, "speaker">[]): string[] {
  return [...new Set(segments.map((s) => s.speaker).filter((s) => s !== ""))];
}

const SAYS_WORDS = 5;
const SAYS_LETTERS = 140;

/** Something a voice says, to know it by: its first line of a few words, else its longest one (as the website's "Who is who?"). */
export function saidBy(segments: readonly { speaker: string; text: string }[], label: string): string {
  const words = (text: string) => text.trim().split(/\s+/).length;
  const own = segments.filter((s) => s.speaker === label && s.text.trim() !== "").map((s) => s.text.trim());
  const line = own.find((text) => words(text) >= SAYS_WORDS) ?? own.reduce((a, b) => (words(b) > words(a) ? b : a), own[0] ?? "");
  return line.length > SAYS_LETTERS ? `${line.slice(0, SAYS_LETTERS).trimEnd()}…` : line;
}

/**
 * What Save sends for the speakers' names: only the names changed here, "" for one that was cleared (the server then
 * removes it). A speaker left out keeps the name, also one given meanwhile on another device. Nothing changed: nothing
 * to send, or, to keep the names for the project's next recordings ([keep]), the names there are.
 */
export function changedSpeakerNames(labels: readonly string[], known: Readonly<Record<string, string>>, typed: Readonly<Record<string, string>>,
  keep: boolean): Record<string, string> {
  const now = (label: string) => known[label]?.trim() ?? "";
  const changed = labels.filter((l) => typed[l] !== undefined && typed[l].trim() !== now(l)).map((l) => [l, typed[l].trim()]);
  if (changed.length || !keep) return Object.fromEntries(changed);
  return Object.fromEntries(labels.filter((l) => now(l)).map((l) => [l, now(l)]));
}

export type PlayerKey = "toggle" | "back10" | "forward10" | "back5" | "forward5";

/** The keys `playerKey` answers, as people read them: the player's tooltips, its hint and Help all say these (D-047). */
export const PLAYER_KEYS: Readonly<Record<PlayerKey, string>> = { toggle: "Space", back5: "←", forward5: "→", back10: "Shift+←", forward10: "Shift+→" };

/**
 * The player's one-line hint, from the same keys, in the window's language (or English with `lang` "en"). The keys keep
 * their names in every language, and each is one value of the line.
 */
export function playerHint(lang?: Lang): string {
  const seconds = (n: number) => `${n} s`;
  return wordsIn(lang).t(":toggle plays · :back5 / :forward5 :short · :back10 / :forward10 :long", { ...PLAYER_KEYS, short: seconds(5), long: seconds(10) });
}
/** The hint in English, for a window still in English (classic's player). */
export const PLAYER_HINT = playerHint("en");

/**
 * What a key does in the player: Space plays or pauses, the arrows jump 5 s and Shift with an arrow 10 s. Since v1.6
 * (P4.4) J and K move through the list instead, as in the console. Keys typed into a field are never taken, and Space
 * and the arrows keep their meaning on buttons and the audio element.
 */
export function playerKey(key: string, targetTag: string, editable = false, shift = false): PlayerKey | null {
  const tag = targetTag.toUpperCase();
  if (editable || ["INPUT", "TEXTAREA", "SELECT"].includes(tag)) return null;
  const onControl = ["BUTTON", "AUDIO", "A"].includes(tag);
  if (key === " " && !onControl) return "toggle";
  if (key === "ArrowLeft" && !onControl) return shift ? "back10" : "back5";
  if (key === "ArrowRight" && !onControl) return shift ? "forward10" : "forward5";
  return null;
}

export const KEY_SECONDS: Record<Exclude<PlayerKey, "toggle">, number> = { back10: -10, forward10: 10, back5: -5, forward5: 5 };

/** Position on the timeline in percent, clamped to 0-100. */
export function timelinePercent(ms: number, durationMs: number): number {
  if (!Number.isFinite(ms) || durationMs <= 0) return 0;
  return Math.min(100, Math.max(0, (ms / durationMs) * 100));
}

/** A search snippet split into plain and highlighted parts (the server sends character ranges, never HTML). */
export function snippetParts(snippet: string, highlights: [number, number][]): { text: string; hit: boolean }[] {
  const chars = [...snippet];
  const parts: { text: string; hit: boolean }[] = [];
  let pos = 0;
  for (const [start, length] of [...highlights].sort((a, b) => a[0] - b[0])) {
    if (start < pos || start >= chars.length) continue;
    if (start > pos) parts.push({ text: chars.slice(pos, start).join(""), hit: false });
    parts.push({ text: chars.slice(start, start + length).join(""), hit: true });
    pos = start + length;
  }
  if (pos < chars.length) parts.push({ text: chars.slice(pos).join(""), hit: false });
  return parts;
}

/** One bar of the docked player's waveform: its height (0-1) and the side that talks most in it. */
export interface WaveBar {
  level: number;
  channel: 1 | 2;
}

/**
 * The waveform drawn from the transcript, not the audio (decoding a long recording in the page would be slow): each bar
 * is how much of its slice someone speaks, a little higher for fast speech, and coloured by the side that talks. Bars
 * of silence stay low.
 */
export function waveformBars(segments: Pick<Segment, "start_ms" | "end_ms" | "channel" | "text" | "words">[], durationMs: number, count = 96): WaveBar[] {
  if (!(durationMs > 0) || count <= 0) return [];
  const step = durationMs / count;
  const bars = Array.from({ length: count }, () => ({ talk: [0, 0], rate: 0 }));
  for (const s of segments) {
    const from = Math.max(0, s.start_ms);
    const to = Math.min(durationMs, s.end_ms);
    if (!(to > from)) continue;
    const side = s.channel === 2 ? 1 : 0;
    const words = s.words?.length ?? s.text.split(/\s+/).filter(Boolean).length;
    const rate = words / Math.max(1, (to - from) / 1000);
    for (let i = Math.floor(from / step); i < count && i * step < to; i++) {
      const overlap = Math.min(to, (i + 1) * step) - Math.max(from, i * step);
      if (overlap <= 0) continue;
      bars[i].talk[side] += overlap / step;
      bars[i].rate = Math.max(bars[i].rate, rate);
    }
  }
  return bars.map((b, i) => {
    const talk = Math.min(1, b.talk[0] + b.talk[1]);
    // Some variation from the speech rate and the bar's place, so a long turn does not draw as one flat block.
    const wobble = 0.72 + 0.28 * Math.abs(Math.sin(i * 12.9898 + b.rate * 3.7));
    const level = talk === 0 ? 0.1 : Math.min(1, 0.22 + 0.78 * talk * wobble);
    return { level: Math.round(level * 100) / 100, channel: b.talk[1] > b.talk[0] ? 2 : 1 };
  });
}

/** One match of Find in a transcript: segment, character offset and length. */
export interface FindMatch {
  seg: number;
  start: number;
  length: number;
}

/** Every literal, case-insensitive match of `query` in the lines shown, in reading order. */
export function findMatches(lines: string[], query: string): FindMatch[] {
  const q = query.trim().toLowerCase();
  if (!q) return [];
  const out: FindMatch[] = [];
  lines.forEach((line, seg) => {
    const text = line.toLowerCase();
    for (let at = text.indexOf(q); at >= 0; at = text.indexOf(q, at + q.length)) out.push({ seg, start: at, length: q.length });
  });
  return out;
}

/** A line split around the given matches (`current` is the index into `matches` of the one to show strongest). */
export function markParts(line: string, matches: (FindMatch & { index: number })[]): { text: string; match: number | null }[] {
  const parts: { text: string; match: number | null }[] = [];
  let pos = 0;
  for (const m of matches) {
    if (m.start < pos) continue;
    if (m.start > pos) parts.push({ text: line.slice(pos, m.start), match: null });
    parts.push({ text: line.slice(m.start, m.start + m.length), match: m.index });
    pos = m.start + m.length;
  }
  if (pos < line.length) parts.push({ text: line.slice(pos), match: null });
  return parts;
}

/** Where a suggested fix's words sit in its line (case-insensitive, first occurrence), or null when they are gone. */
export function suggestionSpan(line: string, from: string): [number, number] | null {
  const at = from ? line.toLowerCase().indexOf(from.toLowerCase()) : -1;
  return at < 0 ? null : [at, at + from.length];
}

/**
 * Words an edit added that were not in the line before (candidates for "Add to vocabulary"): capitalised or
 * containing a digit, at most three, punctuation stripped. While `gt_numbers` is on none with a number: no engine is given
 * one, so it would not be heard right next time. "Remember for Khalid:" (md_people) never has one either.
 */
export function newTerms(before: string, after: string, neverNumbers = numbersKept()): string[] {
  const clean = (w: string) => w.replace(/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/gu, "");
  const old = new Set(before.split(/\s+/).map((w) => clean(w).toLowerCase()));
  const terms: string[] = [];
  for (const word of after.split(/\s+/).map(clean)) {
    if (word.length < 2 || old.has(word.toLowerCase()) || terms.includes(word)) continue;
    if (neverNumbers ? /^\p{Lu}/u.test(word) && !carriesNumber(word) : /^\p{Lu}/u.test(word) || /\d/.test(word)) terms.push(word);
  }
  return terms.slice(0, 3);
}

/**
 * The length the player shows (Phase 1C, E1): the recording's own, as the server has it; what the audio file itself says only
 * while the server has none (a voice note, an import). A web view guesses a file's length from its first bytes and corrects
 * it as the rest comes: a call of 1:23 was 2:50, then 2:01. It is never shorter than the transcript's last line, nor than
 * the moment being played (`nowMs`). It never depends on the view shown (Roman Urdu, English, Urdu or Original), so every
 * view shows the real length.
 */
export function playerLength(itemMs: number | null | undefined, segments: readonly { end_ms: number }[] | null | undefined, mediaSeconds: number | null | undefined, nowMs = 0): number {
  const media = typeof mediaSeconds === "number" && Number.isFinite(mediaSeconds) && mediaSeconds > 0 ? Math.round(mediaSeconds * 1000) : 0;
  return Math.max(itemMs || media, nowMs, ...(segments ?? []).map((s) => (Number.isFinite(s.end_ms) ? s.end_ms : 0)));
}
