// What People & projects shows, and where it comes from. The screens know only PeopleSource: in the app it is the server
// (server.ts), in the pictures and the tests also the invented people of sample.ts. What a source cannot do is left out of
// it, and then no screen offers it.
// Names, quotes and values are private: they never go into a log or into the text of an error.

import type { Choices } from "../../madad/pages/beforeAnswer";
import type { OldCallsWay } from "./useOldCalls";

export const LABELS = ["client", "supplier", "developer", "team", "project", "interview"] as const;
export type PersonLabel = (typeof LABELS)[number];

export interface PersonRow {
  id: string;
  name: string;
  label: PersonLabel | null;
  /** The person or project this one stands in. */
  parent?: string | null;
  calls: number;
  /** Counted apart from the calls, when the source knows how many. */
  voiceNotes?: number;
  documents: number;
  /** A plan for a call with a time, when there is one. */
  next: string | null;
  last: string | null;
  /** Short lines the server makes from the topics, in the window's language; null: nothing. */
  agreedLine: string | null;
  openLine: string | null;
  /** The same, each point by itself; `look`: the fact in it that nobody has looked at yet. Left out: the source only has the line. */
  openPoints?: { text: string; look?: string }[];
  agreed: number;
  open: number;
  /** Only for the label Interview. */
  interview?: { cv: boolean; stories: number; ready: boolean } | null;
}

/** A call that is in no file. */
export interface LooseCall { id: string; title: string; kind: CallKind; app: string | null; at: string; ms: number }

/** One suggestion for the calls in no file, with its reason. Nothing is filed until the person says so. */
export interface Suggestion { personId: string; callIds: string[]; reason: "number" | "name" }

/** `looseCount`: how many there are, when `loose` holds only the newest of them. */
export interface PeopleList { people: PersonRow[]; loose: LooseCall[]; looseCount?: number; suggestion: Suggestion | null }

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
  /** The file's name, or the page's title. */
  name: string | null;
  recordingId?: string | null;
  fileId?: string | null;
  /** False: the sound is gone and only its words are there, so it is opened and not heard. */
  plays?: boolean;
}

/** `unsure`: it was agreed, and something after it is not clear yet. `cancelled`: a deal that was called off. */
export type TopicState = "agreed" | "document" | "changed" | "unsure" | "cancelled" | "open" | "said" | "noted";

/** A program read it in a call or a paper, and nobody has looked at it yet: what its mark leads to. */
export interface Look {
  /** The fact that is answered. */
  id: string;
  name: string;
  value: string;
  exact?: string;
  /** The first one opens the minute or the page. */
  proofs: Proof[];
}

export interface Topic {
  id: string;
  name: string;
  value: string;
  /** The value is not checked yet: it is never drawn without its mark. */
  look?: Look;
  /** What is still open about it and not checked yet, each with a mark of its own. */
  unseen?: Look[];
  /** The value alone, to correct it; empty when none was said and `value` holds other words. */
  exact?: string;
  /** When it was said or agreed. */
  at?: string | null;
  /** What is still open about it, each in one short line. */
  notes?: string[];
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

/** One of two readings: its value in words where both have one and they differ, and what was said. */
export interface Reading { value: string | null; quote: Said }
/** Two engines heard one statement differently. It is no fact: only the person can say which reading is right. */
export interface TwoWays {
  id: string;
  name: string;
  /** The row of the same thing; without one it stands above them all. */
  at: string | null;
  asks: "prices" | "dates" | "answers";
  first: Reading;
  second: Reading;
  /** Somebody said yes to it: then it is the deal as soon as the person says which one is right. */
  yes: Said | null;
  proofs: Proof[];
}

export type RuleOp = "at_least" | "at_most" | "never";
export const RULE_OPS: readonly RuleOp[] = ["at_least", "at_most", "never"];
export const RULE_KINDS = ["price", "payment", "date", "scope", "quantity", "person", "place", "promise", "condition", "other"] as const;
export type RuleKind = (typeof RULE_KINDS)[number];

/** What a rule's words mean, read by the server. A missing part is asked for, never filled in. */
export interface RuleMeaning {
  op: RuleOp | null;
  kind: RuleKind | null;
  /** In words: "4,500 SAR". */
  value: string | null;
  /** The money can be more than one country's. */
  whichMoney: boolean;
  /** False: nothing that is said in a call can show that it is broken. Null: not known yet. */
  watched: boolean | null;
  language?: string;
}
/** A rule as the person saves it. */
export interface RuleDraft { text: string; op?: RuleOp; kind?: RuleKind; topicId?: string; language?: string }
export interface Rule {
  id: string;
  text: string;
  private: boolean;
  meaning?: RuleMeaning;
  topicId?: string;
  /** Which version the person sees: a change made elsewhere meanwhile is never lost unseen. */
  version?: string;
}
export interface CallRow extends LooseCall { facts: number }
export interface DocumentRow { id: string; name: string; pages: number | null; rows: number | null; addedAt: string | null; usedIn: number; facts?: number; state?: ReadState }
export type ReadState = "read" | "reading" | "unread";

export interface Said { text: string; lang: string }

/** Where a person is: "Karachi, Pakistan", and the clock there ("Asia/Karachi") unless the country has several. */
export interface Where { id: string; name: string; tz?: string }

/** How Arabic and Urdu speak of a person. */
export type Form = "her" | "him";
/** One person of the file; null: our user has not said it. */
export interface Spoken { name: string; form: Form | null }

export interface Person {
  row: PersonRow;
  /** Set only by the person's own press; the days off and the clock of the other side count from here. */
  where?: Where;
  /** A question from the number's country or an earlier file. It counts for nothing until it is answered. */
  where_guess?: Where;
  /** Every place there is to choose. Left out: the source knows of no places, and nothing about them is drawn. */
  places?: Choices;
  /** Its people, man, woman or not said. Left out: the source has no such part, and nothing about it is drawn. */
  forms?: Spoken[];
  topics: Topic[];
  /** Left out: there is none, or the source knows of no such thing. */
  twoWays?: TwoWays[];
  calls: CallRow[];
  documents: DocumentRow[];
  /** Null: the source has none, and there is no tab for them. */
  rules: Rule[] | null;
  ruleIdeas: string[];
  /** New calls with them go into this file by themselves. Left out: not known. */
  auto?: boolean;
  /** Sentences they could say, to try. */
  tries: Said[];
}

export interface TryAnswer {
  kind: "changed" | "rule" | "note" | "quiet";
  /** The card's own words (from the core's templates); empty for "quiet". */
  title: string;
  /** The word behind the title of a card whose check is only tried by the people of our trial. */
  trial?: string;
  text: string;
  proof: Proof | null;
  ruleNumber: number | null;
  /** It says something of a private rule: it stands behind one press, as the rule does. */
  private?: boolean;
  /** What to say: in the language of the other side first, then in the person's own. */
  say: Said[];
  /** The check that spoke, by its number (docs/MADAD_CONTRACT.md, 6.1). Missing: none did. */
  check?: number;
}

/** Under a tried sentence: good, or what is right instead. */
export type Rating = { good: true } | { good: false; text: string };

export interface SourceRow {
  id: string;
  name: string;
  kind: "document" | "call" | "voice_note" | "voice" | "text";
  pages: number | null;
  messages: number | null;
  at: string | null;
  ms: number | null;
  /** Null: not known for this one. */
  state: ReadState | null;
}

/** A fact that waits for Right, Fix or Not important. */
export interface FactToCheck { id: string; topic: string; value: string; proof: Proof; unchecked?: true }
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

/** Which of two readings is right, or that neither is. */
export type Heard = "first" | "second" | "neither";
export type Verdict = { say: "right" } | { say: "fixed"; value: string } | { say: "not_important" } | { say: Heard };

/** How files come in where the page cannot take them itself: in the app they are paths, which only the core can read. */
export interface FileWay {
  /** The computer's own window for files. Empty: it was closed without one. */
  pick: () => Promise<string[]>;
  /** Files dropped on the window, until the answer is called. */
  drops: (take: (paths: string[]) => void) => () => void;
}

export interface PeopleSource {
  /** Earlier calls nobody read yet (oldCalls.ts). Left out: nothing is said about them. */
  oldCalls?: (id: string) => OldCallsWay;
  list: () => Promise<PeopleList>;
  person: (id: string) => Promise<Person>;
  /** One page of a paper as a picture (`data:`). Left out: a paper opens in the project's files. */
  pagePicture?: (id: string, file: string, page: number) => Promise<string>;
  teaching: (id: string) => Promise<Teaching>;
  add: (name: string, label: PersonLabel | null) => Promise<string>;
  rename: (id: string, name: string) => Promise<void>;
  setLabel: (id: string, label: PersonLabel | null) => Promise<void>;
  setAuto?: (id: string, on: boolean) => Promise<void>;
  /** The id of a place; null: not known, and the question is not asked again. */
  setWhere: (id: string, place: string | null) => Promise<void>;
  /** Null: not said. */
  setForm: (id: string, name: string, form: Form | null) => Promise<void>;
  /** Puts calls in a file; the answer takes them out again. */
  file: (callIds: string[], personId: string) => Promise<() => Promise<void>>;
  files?: FileWay;
  addFiles: (id: string, files: readonly (File | string)[]) => Promise<void>;
  addText?: (id: string, text: string) => Promise<void>;
  readRule: (id: string, text: string) => Promise<RuleMeaning>;
  addRule: (id: string, rule: RuleDraft) => Promise<void>;
  changeRule: (id: string, old: Rule, rule: RuleDraft) => Promise<void>;
  /** The answer puts it back. */
  deleteRule: (id: string, rule: Rule) => Promise<() => Promise<void>>;
  verdict: (id: string, factId: string, verdict: Verdict) => Promise<void>;
  choose: (id: string, topicId: string, factId: string) => Promise<void>;
  tryIt?: (id: string, words: string) => Promise<TryAnswer>;
  /** The page of a call for the other person, in the browser (md_page). Nothing is sent by this. */
  callPage?: (call: string) => Promise<void>;
  /** What is right becomes one more text to learn from; only that it was good, or not, is counted. */
  rateTry?: (id: string, answer: TryAnswer, rating: Rating) => Promise<void>;
}

/** What went wrong, in the server's own codes; each has its words (words.ts, "why.…"). Anything else is `failed`. */
export const WHYS = ["not_allowed", "fact_changed", "fix_needs_value", "fix_needs_day", "fix_needs_included", "rule_needs_number", "rule_one_number", "rule_needs_money", "rules_full", "rule_changed",
  "not_checked", "kind_off", "rate_limited", "turned_off", "feature_not_in_plan", "budget_exhausted",
  // Earlier calls (oldCalls.ts).
  "price_changed", "busy", "being_read", "no_such_voice", "ai_notes_off", "ai_unavailable", "ai_budget_reached"] as const;
export type Why = "offline" | "failed" | (typeof WHYS)[number];

/** What went wrong, without any of the person's words. */
export class PeopleError extends Error {
  /** `said`: a whole sentence of the app about a file, in the window's language. */
  constructor(readonly why: Why, readonly said?: string) {
    super(`people: ${why}`);
  }
}
export const whyOf = (e: unknown): Why => (e instanceof PeopleError ? e.why : "failed");

/** "James · Harbor Foods" → "James"; a name without a dot stays whole. */
export const shortName = (name: string): string => name.split(" · ")[0].trim() || name;

/** The first letter that is a letter or digit, for the square. */
export const firstLetter = (name: string): string => /[\p{L}\p{N}]/u.exec(name)?.[0].toLocaleUpperCase() ?? "";

/** Whether a call, file or document of this person is being read now. */
export const isReading = (person: Pick<Person, "documents">): boolean => person.documents.some((d) => d.state === "reading");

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
