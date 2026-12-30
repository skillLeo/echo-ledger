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
  /** A program read it, and nobody has looked at it yet: the question that its mark opens. It is never drawn without that mark. */
  look?: Learned;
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
  /** It asks them whether the call may be recorded. */
  asksToRecord?: boolean;
}

export interface Place {
  id: string;
  /** With its country, as it is read in the window's language: "Karachi, Pakistan". */
  name: string;
}
/** Where the other side is. Known is only what our user said with a tap; a guess is a question. */
export type Where = { state: "known"; /** "Karachi" */ place: string; /** Left out: a country with several clocks. Then no time stands there. */ tz?: string } | { state: "ask"; guess?: Place };

/** Two values that both stand for one topic. Asked once, before the next call; "later" brings it again before the one after. */
export interface Which {
  /** The topic's id. */
  id: string;
  topic: string;
  about: "price" | "date" | "other";
  /** Each a value and where it was said. */
  options: Known[];
}

export interface BeforeData {
  me: { initial: string };
  checks: Check[];
  /** Nobody listens to the voices yet: a check that is missing is then not on its way either. */
  unheard?: boolean;
  /** Nobody picked: null. */
  them: { /** The file's: two people can have one name. */ id: string; name: string; initial: string } | null;
  /** Left out: not known, and not to be asked (again). */
  where?: Where;
  /** How much of the file is read. What is read already can be used. `none`: nobody has said all that is in the file, so what is
   *  missing here is not called nothing. */
  file: { state: "reading" | "ready"; read: number; of: number } | { state: "none" };
  lastAgreed: Known | null;
  open: Known[];
  /** What the other side said yes to in an earlier call and nobody confirmed yet. Each stands in `open` too, under the same id. */
  confirm?: Learned[];
  which?: Which[];
  /** `writing`: they are on their way. None in the list: they were asked for, and none was good enough. Null: nobody prepares any. */
  sentences: Sentence[] | "writing" | null;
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
  /** What Fix begins with, when `text` says more than the value: "14 January", and not "James promised it, by 14 January". */
  exact?: string;
  /** Nobody has looked at it yet. */
  unchecked?: true;
  answer?: "right" | "fixed" | "not_important";
  /** Corrected: the id of what stands there now. The next answer is about that one. */
  now?: string;
  /** The answer was not saved: the card asks again, and Fix begins with what was typed. `why`: it arrived, but no clear number or day was in it, or
   *  it does not say whether it is included. */
  failed?: { typed?: string; why?: "value" | "day" | "included" };
}

/** The call is not in the file our user picked, because others can see that file. It goes there only after a press. */
export interface Filing {
  /** Of this question. The answer goes with it, so it never counts for a newer one. */
  id: number;
  name: string;
  /** How many others; null: nobody can say. */
  people: number | null;
  /** Whoever has a link to it. */
  link: boolean;
}

export interface AfterData {
  them: { /** The file's. Left out: the call is in none yet. */ id?: string; name: string } | null;
  /** The call is still being read, for some minutes after it ended. What is there already is shown. */
  reading: boolean;
  /** The language of the call is not open for customers yet, so nobody read it: the page never says that there was nothing in it. */
  notReady?: boolean;
  /** "Read only, keep nothing": there is nothing to show and never will be. */
  keptNothing?: boolean;
  /** What somebody has to do, and our user said so. */
  steps: Step[];
  /** Promises of this call that nobody has looked at yet: they are no next steps before our user says "Right". */
  heard?: Known[];
  open: OpenPoint[];
  /** `said`: there are points, and not both sides said yes. Only `agreed` is ever called agreed. */
  card: { state: "none" | "said" | "agreed"; sides: CardSide[] };
  message: { text: Said; meaning?: Said } | null;
  filing?: Filing | null;
  /** At most five. */
  learned: Learned[];
  /** The server read that the call is about something private: no summary of it is marked. */
  isPrivate?: boolean;
}

export interface Person {
  id: string;
  name: string;
  kind: "person" | "team";
  /** What they are and when you last spoke, or why they were picked. */
  about?: string;
}
