// The server's answer about one call that ended (docs/MADAD_API.md, MM-04a), turned into what the page shows. The agreement card is not
// in it: that comes with the read-back of the call.
import { word, type WindowLang } from "../words";
import type { AfterData, Learned } from "./data";
import { calledName, entriesIn, isUnchecked, type Entry, type OpenEntry } from "./entries";

interface LearnedEntry extends Entry {
  /** Only `accepted` is a yes that waits for our user, and only `agreed` a deal. */
  status: string;
  answer?: string;
  /** What stands in its place since our user corrected it. */
  now?: Entry;
}
export interface AfterAnswer {
  /** False: the call was only read, and nothing of it was kept. */
  kept: boolean;
  state: string;
  /** `language`: the call is not read, because its language is not open for customers yet. */
  reason?: string;
  file: { id: string; name: string; kind: string | null } | null;
  steps: OpenEntry[];
  open: OpenEntry[];
  learned: LearnedEntry[];
  /** It is about something that nobody sends on (health, a court case, bank codes). Null: its words are not written down yet. */
  private?: boolean | null;
}

const ANSWERS: readonly string[] = ["right", "fixed", "not_important"] satisfies NonNullable<Learned["answer"]>[];

/** `known`: what the window calls the other side; the file says it better. */
export function afterFrom(answer: AfterAnswer, lang: WindowLang, known?: string): Pick<AfterData, "them" | "reading" | "notReady" | "keptNothing" | "steps" | "heard" | "open" | "learned"> {
  const them = answer.file ? { id: answer.file.id, name: calledName(answer.file) } : known ? { name: known } : null;
  const { open, learned } = entriesIn(lang, them?.name ?? word("before.they", lang));
  return {
    them,
    reading: answer.state === "reading",
    notReady: (answer.kept && answer.reason === "language") || undefined,
    keptNothing: !answer.kept || undefined,
    steps: answer.steps.filter((step) => !isUnchecked(step)).flatMap(open).map((step) => ({ ...step, done: false })),
    heard: answer.steps.filter(isUnchecked).flatMap(open),
    open: answer.open.flatMap(open),
    learned: answer.learned.flatMap((entry) => {
      const says = ANSWERS.includes(entry.answer ?? "") ? (entry.answer as Learned["answer"]) : undefined;
      // A corrected card keeps its place and its id, and shows what is right now.
      const [now] = says === "fixed" && entry.now ? learned(entry.now, false) : [];
      return learned(entry, entry.status === "accepted" && !says).map(({ unchecked, ...one }) => ({ ...one, ...(now && { text: now.text, from: now.from, now: now.id }), ...(says ? { answer: says } : unchecked && { unchecked }) }));
    }),
  };
}
