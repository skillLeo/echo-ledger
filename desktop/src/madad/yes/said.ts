// "Everybody said yes" before a call, as the core tells it (said_yes.rs): what is asked, what was pressed, and nothing about
// who really agreed. The window draws this and reports presses; whether a call may start is decided in the core alone.
import { RECORDING_NOTICE, type NoticeLanguage } from "../../v2/madad/noticeText";
import { timeText } from "../cards/valueText";
import { word, type WindowLang } from "../words";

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

/** The sentence for the others, in their language. "Read only" has its own: it must not say that something is recorded. */
export const noticeFor = (kind: YesKind, their: NoticeLanguage): string => (kind === "recording" ? RECORDING_NOTICE[their] : word("yes.notice.read_only", their));

/** Why Start is grey before a call; null when nothing is asked. */
export const startWhy = (step: YesStepState | null, lang: WindowLang): string | null => (step ? word("yes.startWhy", lang) : null);

/** "4:20 PM", as every other clock of the window. */
export const pressedAt = (at: Date, lang: WindowLang): string => timeText([at.getHours(), at.getMinutes()].map((part) => String(part).padStart(2, "0")).join(":"), lang)!;
