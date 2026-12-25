// What People & projects shows, and where it comes from. The screens know only PeopleSource; today it is the invented
// people of sample.ts, later the server (MM-04). The shapes follow the server's facts (ProjectFacts): one fact, one
// proof, and the deal of a topic is its newest agreed fact.
// Names, quotes and values are private: they never go into a log or into the text of an error.

export const LABELS = ["client", "supplier", "developer", "team", "project", "interview"] as const;
export type PersonLabel = (typeof LABELS)[number];

export interface PersonRow {
  id: string;
  name: string;
  label: PersonLabel | null;
  calls: number;
  documents: number;
  /** A plan for a call with a time, when there is one. */
  next: string | null;
  last: string | null;
  /** Short lines the server makes from the topics, in the window's language; null: nothing. */
  agreedLine: string | null;
  openLine: string | null;
  agreed: number;
  open: number;
  /** Only for the label Interview. */
  interview?: { cv: boolean; stories: number; ready: boolean } | null;
}

/** A call that is in no file. */
export interface LooseCall { id: string; title: string; kind: CallKind; app: string | null; at: string; ms: number }

/** One suggestion for the calls in no file, with its reason. Nothing is filed until the person says so. */
export interface Suggestion { personId: string; callIds: string[]; reason: "number" | "name" }

export interface PeopleList { people: PersonRow[]; loose: LooseCall[]; suggestion: Suggestion | null }

export type CallKind = "meeting" | "phone" | "voice_note";
export type ProofKind = "call" | "voice_note" | "document" | "voice" | "email" | "web" | "user";

/** Where a fact stands. `opens` is false when its recording, line or page is gone: such a fact is never shown. */
export interface Proof {
  kind: ProofKind;
  opens: boolean;
  at: string | null;
  /** On the recording's own clock. */
  ms: number | null;
  page: number | null;
  /** The file's name. */
  name: string | null;
  recordingId?: string | null;
  fileId?: string | null;
}

export type TopicState = "agreed" | "document" | "changed" | "open" | "said" | "noted";

export interface Topic {
  id: string;
  name: string;
  value: string;
  before: { value: string; at: string } | null;
  /** How often it was promised and not kept yet (0: no promise). */
  promised: number;
  state: TopicState;
  saidBy: "me" | "them" | null;
  /** The exact words, in their own language. */
  quote: { text: string; lang: string } | null;
  /** The newest first; the first one opens. */
  proofs: Proof[];
}

export interface Rule { id: string; text: string; private: boolean }
export interface CallRow extends LooseCall { facts: number }
export interface DocumentRow { id: string; name: string; pages: number | null; rows: number | null; addedAt: string; usedIn: number }

export interface Said { text: string; lang: string }

/** Where a person is: the country in two letters, the city when it is known, and the clock there ("Asia/Karachi"). */
export interface Where { country: string; city?: string; tz: string }

export interface Person {
  row: PersonRow;
  /** Set only by the person's own press; the days off and the clock of the other side count from here. */
  where?: Where;
  /** A question from the number's country or an earlier file. It counts for nothing until it is answered. */
  where_guess?: Where;
  topics: Topic[];
  calls: CallRow[];
  documents: DocumentRow[];
  rules: Rule[];
  ruleIdeas: string[];
  /** New calls with them go into this file by themselves. */
  auto: boolean;
  /** Sentences they could say, to try. */
  tries: Said[];
}

export interface TryAnswer {
  kind: "changed" | "rule" | "note" | "quiet";
  /** The card's own words (from the core's templates); empty for "quiet". */
  title: string;
  text: string;
  proof: Proof | null;
  ruleNumber: number | null;
  /** What to say: in the language of the other side first, then in the person's own. */
  say: Said[];
}

export interface SourceRow {
  id: string;
  name: string;
  kind: "document" | "call" | "voice" | "text";
  pages: number | null;
  messages: number | null;
  at: string | null;
  ms: number | null;
  state: "read" | "reading" | "unread";
}

/** A fact that waits for Right, Fix or Not important. */
export interface FactToCheck { id: string; topic: string; value: string; proof: Proof }
/** Two standing values of one topic. */
export interface Choice { topicId: string; topic: string; about: "price" | "date" | "other"; options: { factId: string; value: string; proof: Proof }[] }

export interface Teaching {
  sources: SourceRow[];
  choice: Choice | null;
  toCheck: FactToCheck[];
  /** Calls that can be added to this file. */
  calls: LooseCall[];
  examples: (Said & { kind: TryAnswer["kind"] })[];
}

export type NewSource = { kind: "files"; files: File[] } | { kind: "text"; text: string } | { kind: "calls"; ids: string[] };
export type Verdict = { say: "right" } | { say: "fixed"; value: string } | { say: "not_important" };

export interface PeopleSource {
  list: () => Promise<PeopleList>;
  person: (id: string) => Promise<Person>;
  teaching: (id: string) => Promise<Teaching>;
  add: (name: string, label: PersonLabel | null) => Promise<string>;
  rename: (id: string, name: string) => Promise<void>;
  setLabel: (id: string, label: PersonLabel | null) => Promise<void>;
  setAuto: (id: string, on: boolean) => Promise<void>;
  /** Null: not known, and the question is not asked again. The answer puts back what stood there. */
  setWhere: (id: string, where: Where | null) => Promise<() => Promise<void>>;
  /** Puts calls in a file; the answer takes them out again. */
  file: (callIds: string[], personId: string) => Promise<() => Promise<void>>;
  addSource: (id: string, source: NewSource) => Promise<void>;
  addRule: (id: string, text: string) => Promise<void>;
  changeRule: (id: string, ruleId: string, text: string) => Promise<void>;
  /** The answer puts it back. */
  deleteRule: (id: string, ruleId: string) => Promise<() => Promise<void>>;
  verdict: (id: string, factId: string, verdict: Verdict) => Promise<void>;
  choose: (id: string, topicId: string, factId: string) => Promise<void>;
  tryIt: (id: string, words: string) => Promise<TryAnswer>;
  rateTry: (id: string, words: string, answer: { good: true } | { good: false; text: string }) => Promise<void>;
}

/** What went wrong, without any of the person's words. */
export class PeopleError extends Error {
  constructor(readonly why: "offline" | "failed") {
    super(`people: ${why}`);
  }
}
export const whyOf = (e: unknown): PeopleError["why"] => (e instanceof PeopleError ? e.why : "failed");

/** "James · Harbor Foods" → "James"; a name without a dot stays whole. */
export const shortName = (name: string): string => name.split(" · ")[0].trim() || name;

/** The first letter that is a letter or digit, for the square. */
export const firstLetter = (name: string): string => /[\p{L}\p{N}]/u.exec(name)?.[0].toLocaleUpperCase() ?? "";

export const proofOpens = (proofs: readonly Proof[]): boolean => proofs.some((p) => p.opens);

/** The facts that may be shown: each one opens. The tab's number counts these, not what the server holds. */
export const shownTopics = (topics: readonly Topic[]): Topic[] =>
  topics.filter((t) => proofOpens(t.proofs)).map((t) => (t.proofs[0].opens ? t : { ...t, proofs: [...t.proofs].sort((a, b) => Number(b.opens) - Number(a.opens)) }));

/** At most this many facts wait at a time, so Check never becomes a long list. */
export const CHECK_AT_ONCE = 5;

/** Text as a search compares it: capitals, accents, Arabic's marks and the thousands commas ignored. */
export const fold = (text: string) => text.normalize("NFKD").replace(/\p{M}/gu, "").replace(/(\d),(?=\d{3})/g, "$1").toLocaleLowerCase();

/** A name, a price or a word: every typed word stands somewhere in the row. */
export function matches(row: PersonRow, query: string): boolean {
  const text = fold([row.name, row.agreedLine, row.openLine].filter(Boolean).join(" \n "));
  return fold(query).split(/\s+/).filter(Boolean).every((word) => text.includes(word));
}
