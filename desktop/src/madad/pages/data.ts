// What the pages before and after a call show, ready to draw: every text already stands in the language it is read in, with its
// source beside it. The pages know nothing of where it comes from; one reader turns the server's answer into these shapes, and
// another one the pretend calls. Anything can be missing, and every page has a quiet way to say so.

/** A text in its own language. */
export interface Said {
  lang: string;
  text: string;
}

/** Something from the file, and where it was said: "Call · Tue 1 Dec 2026 · minute 14:32". */
export interface Known {
  id: string;
  text: string;
  from: string;
}

export interface Check {
  /** Your microphone, the sound of the call, the language you speak and read, the language they speak. */
  kind: "my_voice" | "their_voice" | "my_language" | "their_language";
  value: string;
  state: "ok" | "checking" | "wrong";
  /** With "wrong": what to do about it. */
  help?: string;
}

export interface Sentence {
  id: string;
  text: Said;
  meaning?: Said;
}

export interface Place {
  id: string;
  /** With its country, as it is read in the window's language: "Karachi, Pakistan". */
  name: string;
}
/** Where the other side is. Known is only what our user said with a tap; a guess is a question. */
export type Where = { state: "known"; /** "Karachi" */ place: string; /** Left out: a country with several clocks. Then no time stands there. */ tz?: string } | { state: "ask"; guess?: Place };

export interface BeforeData {
  me: { initial: string };
  checks: Check[];
  /** Nobody picked: null. */
  them: { name: string; initial: string } | null;
  /** Left out: not known, and not to be asked (again). */
  where?: Where;
  /** How much of the file is read. What is read already can be used. */
  file: { state: "reading" | "ready"; read: number; of: number };
  lastAgreed: Known | null;
  open: Known[];
  sentences: Sentence[];
}

export interface Step extends Known {
  done: boolean;
}

export interface OpenPoint extends Known {
  reminded?: boolean;
}

/** One language of the agreement card. */
export interface CardSide {
  lang: string;
  rows: { topic: string; value: string }[];
  /** Who said yes, when and with which words. */
  yes?: string;
}

export interface Learned extends Known {
  topic: string;
  answer?: "right" | "fixed" | "not_important";
}

export interface AfterData {
  them: { name: string } | null;
  /** The call is still being read, for some minutes after it ended. What is there already is shown. */
  reading: boolean;
  steps: Step[];
  open: OpenPoint[];
  /** `said`: there are points, and not both sides said yes. Only `agreed` is ever called agreed. */
  card: { state: "none" | "said" | "agreed"; sides: CardSide[] };
  message: { text: Said; meaning?: Said } | null;
  /** At most five. */
  learned: Learned[];
}

export interface Person {
  id: string;
  name: string;
  kind: "person" | "team";
  /** What they are and when you last spoke, or why they were picked. */
  about?: string;
}
