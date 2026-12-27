// "Everybody said yes" before a call, as the core tells it (said_yes.rs): what is asked, what was pressed, and nothing about
// who really agreed. The window draws this and reports presses; whether a call may start is decided in the core alone.
import { RECORDING_NOTICE, type NoticeLanguage } from "../../v2/madad/noticeText";
import { timeText } from "../cards/valueText";
import { word, type WindowLang, type WordKey } from "../words";

/** What is about to begin: a recording with captions, or "Read only", which keeps nothing. */
export type YesKind = "recording" | "read_only";
export type YesQuestion = "record_and_translate" | "record" | "translate";

export interface YesStepState {
  kind: YesKind;
  /** One question today; two when recording and translating each need a yes. */
  answers: { question: YesQuestion; yes: boolean }[];
  /** Somebody said no: nothing starts until the person asks again. */
  refused: boolean;
  /** It was heard for a while before the no, and what was kept of it is deleted. */
  stopped?: boolean;
  /** The start after the last yes is under way: only a no takes it back. */
  starting?: boolean;
  /** Why the start after the yes did not begin. The answer stays, one more press tries again. */
  why?: string | null;
}

/** How the core's sentence about a start that failed begins, and what the window says for it (a test reads them from the core's source). */
const REASONS: readonly [string, WordKey][] = [
  ["Audio error:", "readOnly.why.no_sound"],
  ["I/O error:", "yes.why.notKept"],
  ["The microphone and system audio are both off", "yes.why.notAllowed"],
  ["Not recorded: your storage is full", "yes.why.storageFull"],
  ["EchoLedger is installing an update", "yes.why.updating"],
  ["This computer is not signed in", "yes.why.signedOut"],
  ["You are a viewer in", "yes.why.viewer"],
];

/** Why the start did not begin, in the window's language. The core says it in the app's words, and an error of the system in English: that
 *  stands as it is only in an English window. */
export function reasonIn(why: string, lang: WindowLang): string {
  if (lang === "en") return why;
  const known = REASONS.find(([begins]) => why.startsWith(begins));
  if (known) return word(known[1], lang);
  return lang === "ur" && /\p{Script=Arabic}/u.test(why) ? why : word("yes.why.other", lang);
}

/** The sentence for the others, in their language. "Read only" has its own: it must not say that something is recorded. */
export const noticeFor = (kind: YesKind, their: NoticeLanguage): string => (kind === "recording" ? RECORDING_NOTICE[their] : word("yes.notice.read_only", their));

/** Why Start is grey before a call; null when nothing is asked. */
export const startWhy = (step: YesStepState | null, lang: WindowLang): string | null => (step ? word("yes.startWhy", lang) : null);

/** "4:20 PM", as every other clock of the window. */
export const pressedAt = (at: Date, lang: WindowLang): string => timeText([at.getHours(), at.getMinutes()].map((part) => String(part).padStart(2, "0")).join(":"), lang)!;
