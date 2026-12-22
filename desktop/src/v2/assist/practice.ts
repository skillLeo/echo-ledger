// Practice for nervous beginners (V23-23): what the practice card works out by itself. The pace band and the filler
// note in kind words (never a score), the hint ladder (key words, the first sentence, then the answer once the person
// has said theirs), the end screen's lines, the question read aloud on this computer (its microphone held meanwhile),
// and what is remembered between practices. Every Practice button starts through ../assistant/practiceEntry.
import { t, tc } from "../../i18n";
import { api } from "../../lib/ipc";
import type { PracticeLevel, PracticeQuestionSpec } from "./adapter";
import type { PracticeFeedback, PracticeRecord } from "./card";

export type { PracticeLevel } from "./adapter";

export const PRACTICE_LEVELS: PracticeLevel[] = ["gentle", "real", "tough"];

/** After the person spoke, this long without a word of theirs counts as "I'm done". */
export const SILENCE_AFTER_SPEECH_MS = 4_000;
/** This long without a word after the question: the line that a pause is fine. */
export const PAUSE_LINE_MS = 3_000;
/** The slower voice (Normal is 1): faster speech is harder for someone listening in a second language. */
export const SLOWER_RATE = 0.85;
/** After the voice stops, the microphone waits this long (the room's echo of the last word). */
export const AFTER_VOICE_MS = 300;

/** The calm band before the person's own average is known (words a minute). */
const CALM = { low: 90, high: 170 };

export type PaceBand = "calm" | "fast" | "slow";

/**
 * The pace band of an answer (pure): calm at about 100-160 words a minute, a bit fast above 170, a bit slow below 90;
 * after three answers the band follows the person's own average (20 % either side), so no fixed number is pushed.
 * None without a pace.
 */
export function paceBand(wpm: number | null, earlier: readonly number[]): PaceBand | null {
  if (wpm == null || wpm <= 0) return null;
  if (earlier.length >= 3) {
    const average = earlier.reduce((a, b) => a + b, 0) / earlier.length;
    if (wpm > average * 1.2) return "fast";
    if (wpm < average * 0.8) return "slow";
    return "calm";
  }
  if (wpm > CALM.high) return "fast";
  if (wpm < CALM.low) return "slow";
  return "calm";
}

export function paceWords(band: PaceBand): string {
  switch (band) {
    case "calm": return t("Pace: calm");
    case "fast": return t("Pace: a bit fast. Take a breath between sentences.");
    case "slow": return t("Pace: a bit slow");
  }
}

/** Filler words are named only above about 4 in every 100 words (pure). */
export function fillersWorthSaying(fillers: number, words: number): boolean {
  return words > 0 && (fillers * 100) / words > 4;
}

/** The filler line (pure wording): only when worth saying, with last time's count when there was one. */
export function fillerWords(fillers: number, words: number, lastTime: number | null): string | null {
  if (!fillersWorthSaying(fillers, words)) return null;
  return lastTime == null
    ? t("Filler words: :count", { count: fillers })
    : t("Filler words: :count (last time :last)", { count: fillers, last: lastTime });
}

/** How long the answer took, from its words and pace (pure); none without a pace. */
export function answerSeconds(words: number, wpm: number | null): number | null {
  return wpm && words > 0 ? Math.max(1, Math.round((words / wpm) * 60)) : null;
}

/** The numbers line of a feedback: pace, filler words (only above the line) and length, joined with " · ". */
export function numbersLine(feedback: PracticeFeedback, earlierWpm: readonly number[], lastFillers: number | null): string {
  const band = paceBand(feedback.wpm, earlierWpm);
  const seconds = answerSeconds(feedback.words, feedback.wpm);
  return [
    band && paceWords(band),
    fillerWords(feedback.fillers, feedback.words, lastFillers),
    seconds != null && tc(":count second|:count seconds", seconds),
  ].filter(Boolean).join(" · ");
}

const STOP = new Set(("about after again also because been before being between both could does doing during each from have having "
  + "here into just like more most much only other over same should some such than that their them then there these they this "
  + "those through under until very want were what when where which while with would your yours myself really thing things").split(" "));

/** Plain words of a hint: its ⟦key words⟧ marks and Markdown taken off. */
export function plainHint(text: string): string {
  return text.replace(/[⟦⟧*_#>`]/g, "").replace(/^\s*[-•]\s*/gm, "").replace(/\s+/g, " ").trim();
}

/**
 * The hint's key words (pure): the ones it marked ⟦like this⟧ or **like this**, else its longest plain words, at most
 * five, in the order they come.
 */
export function keyWords(text: string): string[] {
  const marked = [...text.matchAll(/⟦([^⟧]+)⟧|\*\*([^*]+)\*\*/g)].map((m) => (m[1] ?? m[2]).trim()).filter(Boolean);
  const unique = (words: string[]) => words.filter((w, i) => words.findIndex((x) => x.toLowerCase() === w.toLowerCase()) === i);
  if (marked.length) return unique(marked).slice(0, 5);
  const words = plainHint(text).split(" ").map((w) => w.replace(/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/gu, ""));
  const content = unique(words.filter((w) => w.length >= 5 && !STOP.has(w.toLowerCase())));
  const chosen = new Set([...content].sort((a, b) => b.length - a.length).slice(0, 5).map((w) => w.toLowerCase()));
  return content.filter((w) => chosen.has(w.toLowerCase()));
}

/** The hint ladder's second step is at most this many words. */
const FIRST_WORDS = 12;

/**
 * The hint's first sentence (pure): of its first line (an outline's first point), at most 12 words, and never the
 * whole hint (a hint of one sentence gives its first half); "…" where it was cut.
 */
export function firstSentence(text: string): string {
  const all = plainHint(text).split(" ").filter(Boolean);
  const line = plainHint(text.split("\n").map((l) => l.trim()).find(Boolean) ?? "");
  const end = line.search(/[.!?۔؟](\s|$)/);
  const words = (end === -1 ? line : line.slice(0, end + 1)).split(" ").filter(Boolean);
  const most = words.length >= all.length ? Math.max(1, Math.floor(all.length / 2)) : FIRST_WORDS;
  return words.length > most ? `${words.slice(0, most).join(" ")}…` : words.join(" ");
}

/**
 * A hint's own words (pure): its answer lines, without the line that explains the question in Urdu (Explain in Urdu
 * shows that one) or "Say next".
 */
export function hintText(text: string): string {
  return text.split("\n").map((l) => l.trim()).filter((l) => l && !/^(Urdu|Roman Urdu|Arabic):/.test(l) && !/^say next:/i.test(l)).join("\n");
}

/** Who asks, by the meeting (pure wording): the interviewer, the client, the manager, or "They". */
export function askerWords(meetingType: string | null | undefined): string {
  switch (meetingType) {
    case "interview": return t("The interviewer asks:");
    case "existing_client":
    case "new_client": return t("The client asks:");
    case "boss": return t("Your manager asks:");
    default: return t("They ask:");
  }
}

/** The hint ladder's steps: key words, the first sentence, then the whole answer (only once the person has answered). */
export type HintStep = 0 | 1 | 2 | 3;

/** What one step of the hint ladder shows (pure): nothing at 0; the answer itself only once the person answered. */
export function hintShown(step: HintStep, hint: string | null, answered: boolean): { words: string[]; sentence: string | null; answer: string | null } {
  if (!hint || step === 0) return { words: [], sentence: null, answer: null };
  return {
    words: keyWords(hint),
    sentence: step >= 2 ? firstSentence(hint) : null,
    answer: step >= 3 && answered ? plainHint(hint) : null,
  };
}

/** The end screen (pure): what went well (at most two), the two questions to practise again, the pace and the filler words against last time. */
export type PracticeSummary = {
  asked: number;
  minutes: number;
  wentWell: string[];
  again: PracticeRecord[];
  pace: PaceBand | null;
  fillers: number;
  /** Filler words in every 100 words of this practice's answers (none without words), and last time's. */
  fillerRate: number | null;
  lastFillerRate: number | null;
};

/** Filler words in every 100 words (pure), to one decimal; none without words. */
export function fillerRate(fillers: number, words: number): number | null {
  return words > 0 ? Math.round((fillers * 1000) / words) / 10 : null;
}

/** The end screen's filler line (pure wording): only above about 4 in every 100 words, against last time's rate. */
export function endFillerWords(rate: number | null, lastRate: number | null): string | null {
  if (rate == null || rate <= 4) return null;
  const count = Math.round(rate);
  return lastRate == null
    ? t("Filler words: about :count in every 100 words.", { count })
    : t("Filler words: about :count in every 100 words (last time :last).", { count, last: Math.round(lastRate) });
}

/**
 * The end screen's lines (pure). The two questions to practise again are those whose answers had the most to work on
 * (an English fix, filler words above the line, a pace off its band, no answer at all), the later first on a tie.
 */
export function practiceSummary(log: readonly PracticeRecord[], minutes: number, lastFillerRate: number | null): PracticeSummary {
  const answered = log.filter((r) => r.feedback);
  const wpms: number[] = [];
  const work = log.map((r, i) => {
    const f = r.feedback;
    let score = 0;
    if (!f) score += 3;
    else {
      if (f.englishFix) score += 1;
      if (fillersWorthSaying(f.fillers, f.words)) score += 1;
      const band = paceBand(f.wpm, wpms);
      if (band && band !== "calm") score += 1;
      if (f.words < 25) score += 1;
      if (f.wpm) wpms.push(f.wpm);
    }
    return { r, i, score };
  });
  const again = [...work].sort((a, b) => b.score - a.score || b.i - a.i).slice(0, 2).sort((a, b) => a.i - b.i).map((w) => w.r);
  const average = wpms.length ? Math.round(wpms.reduce((a, b) => a + b, 0) / wpms.length) : null;
  return {
    asked: log.length,
    minutes,
    wentWell: answered.map((r) => r.feedback!.good.trim()).filter(Boolean).slice(-2),
    again: log.length > 2 ? again : [...log],
    pace: paceBand(average, []),
    fillers: answered.reduce((n, r) => n + (r.feedback?.fillers ?? 0), 0),
    fillerRate: fillerRate(answered.reduce((n, r) => n + (r.feedback?.fillers ?? 0), 0), answered.reduce((n, r) => n + (r.feedback?.words ?? 0), 0)),
    lastFillerRate,
  };
}

/** The questions to practise again, as a practice of chosen questions asks them (their prepared answers kept). */
export function againQuestions(records: readonly PracticeRecord[]): PracticeQuestionSpec[] {
  return records.map((r) => ({ q: r.text, answer: r.feedback?.preparedAnswer ?? "", type: r.prepared ? "prepared" : "likely" }));
}

// What is remembered between practices, on this computer only (the card's window).
const LEVEL_KEY = "echoledger-practice-level";
const VOICE_KEY = "echoledger-practice-voice";
const LAST_KEY = "echoledger-practice-fillers";

function stored(key: string): string | null {
  try {
    return localStorage.getItem(key);
  } catch {
    return null;
  }
}

function keep(key: string, value: string) {
  try {
    localStorage.setItem(key, value);
  } catch {
    // Not kept: the next practice starts with the defaults.
  }
}

/** The level last chosen; Gentle the first time. */
export function rememberedLevel(): PracticeLevel {
  const level = stored(LEVEL_KEY);
  return PRACTICE_LEVELS.includes(level as PracticeLevel) ? (level as PracticeLevel) : "gentle";
}

export function rememberLevel(level: PracticeLevel) {
  keep(LEVEL_KEY, level);
}

export type Voice = "normal" | "slower";

export function rememberedVoice(): Voice {
  return stored(VOICE_KEY) === "slower" ? "slower" : "normal";
}

export function rememberVoice(voice: Voice) {
  keep(VOICE_KEY, voice);
}

/** The last practice's filler words in every 100 words (for "last time"), per prep ("" for a practice without one). */
export function lastFillerRate(prepId: string | null): number | null {
  try {
    const all = JSON.parse(stored(LAST_KEY) ?? "{}") as Record<string, number>;
    const value = all[prepId ?? ""];
    return typeof value === "number" ? value : null;
  } catch {
    return null;
  }
}

export function rememberFillerRate(prepId: string | null, rate: number) {
  try {
    const all = JSON.parse(stored(LAST_KEY) ?? "{}") as Record<string, number>;
    all[prepId ?? ""] = rate;
    // Only the last few preps.
    const keys = Object.keys(all);
    for (const key of keys.slice(0, Math.max(0, keys.length - 20))) delete all[key];
    keep(LAST_KEY, JSON.stringify(all));
  } catch {
    keep(LAST_KEY, JSON.stringify({ [prepId ?? ""]: rate }));
  }
}

/** The webview's own voice, when it has one. */
function synth(): SpeechSynthesis | null {
  return typeof window !== "undefined" && "speechSynthesis" in window && window.speechSynthesis && typeof SpeechSynthesisUtterance !== "undefined" ? window.speechSynthesis : null;
}

export function canReadAloud(): boolean {
  return synth() !== null;
}

/** About how long `text` takes to say at `rate` (with room to spare): the microphone never stays held past it. */
export function voiceLimitMs(text: string, rate: number): number {
  const words = text.trim().split(/\s+/).filter(Boolean).length;
  return Math.round(((words / 2.2) / rate) * 1_000) + 3_000;
}

/**
 * Reads `text` aloud at `rate`, the practice's microphone held meanwhile (and a moment after), so the voice is never
 * heard as the answer. `onEnd` once it stopped (finished, failed, cancelled or timed out). Returns a stop.
 */
export function readAloud(text: string, rate: number, lang: string, onEnd: () => void): () => void {
  const speech = synth();
  if (!speech || !text.trim()) {
    onEnd();
    return () => undefined;
  }
  let over = false;
  let released: ReturnType<typeof setTimeout> | null = null;
  const finish = () => {
    if (over) return;
    over = true;
    clearTimeout(limit);
    released = setTimeout(() => {
      void api.assistPracticeVoice(false).catch(() => undefined);
      onEnd();
    }, AFTER_VOICE_MS);
  };
  void api.assistPracticeVoice(true).catch(() => undefined);
  speech.cancel();
  const utterance = new SpeechSynthesisUtterance(text);
  utterance.rate = rate;
  utterance.lang = lang;
  const voice = speech.getVoices().find((v) => v.lang.toLowerCase().startsWith(lang.slice(0, 2).toLowerCase()));
  if (voice) utterance.voice = voice;
  utterance.onend = finish;
  utterance.onerror = finish;
  const limit = setTimeout(() => {
    speech.cancel();
    finish();
  }, voiceLimitMs(text, rate));
  speech.speak(utterance);
  return () => {
    if (!over) speech.cancel();
    finish();
    if (released) {
      clearTimeout(released);
      void api.assistPracticeVoice(false).catch(() => undefined);
    }
  };
}
