// What the server says about one thing somebody promised, offered or said yes to (docs/MADAD_API.md, MM-05 and MM-04a), in the words of
// both pages, before and after a call. An entry that cannot be read is left out, and nobody is named for what nobody knows.
import { dayText, valueText } from "../cards";
import { proofText } from "../cards/cardText";
import type { CardValue, Names, Proof } from "../store/events";
import { word, type WindowLang, type WordKey } from "../words";
import type { Known, Learned } from "./data";

type Side = "me" | "them";
export interface Entry {
  id: string;
  topic: { id?: string; names: Names };
  /** Who named the value or promised it. Missing for a document. */
  by?: Side;
  /** Who said yes to it: not always the other one, so a sentence about a yes needs this and never `by`. */
  yes_by?: Side;
  value?: CardValue;
  tax?: "plus" | "included";
  proof: Proof[];
}
export interface OpenEntry extends Entry {
  what: string;
  due?: string;
  late?: boolean;
  times?: number;
}

export const COMMA: Record<WindowLang, string> = { en: ", ", ar: "، ", ur: "، " };

/** "James · Harbor Foods": people are called by the part before their company. A project keeps its whole name. */
export const calledName = ({ name, kind }: { name: string; kind: string | null }) => (kind === "project" || kind === "team" ? name : name.split(" · ")[0]).trim();

/** A value in words inside a sentence: "you offered “Separate price”". Its capital letter would stand in the middle otherwise. */
const QUOTED: Record<WindowLang, (text: string) => string> = { en: (text) => `“${text}”`, ar: (text) => `«${text}»`, ur: (text) => `”${text}“` };

/** A sentence with its places filled in, or nothing when one of them has nothing to say. */
const filled = (key: WordKey, lang: WindowLang, fill: Record<string, string | undefined>) => (Object.values(fill).every(Boolean) ? word(key, lang, fill as Record<string, string>) : undefined);

export function entriesIn(lang: WindowLang, name: string) {
  const valueOf = ({ value, tax }: Entry) => {
    const text = value && valueText(value, lang);
    return text && tax ? word(tax === "plus" ? "before.plusTax" : "before.withTax", lang, { value: text }) : text;
  };
  const known = (entry: Entry, text: string | undefined): Known[] => (text ? [{ id: entry.id, text, from: (entry.proof[0] && proofText(entry.proof[0], lang)?.source) ?? "" }] : []);
  const open = (entry: OpenEntry): Known[] => {
    const topic = entry.topic.names[lang];
    if (entry.what === "promise") {
      const day = entry.due && dayText(entry.due, lang);
      const who = !entry.by ? word("before.promised", lang) : entry.by === "me" ? word("before.mePromised", lang) : word("before.theyPromised", lang, { name });
      const says = [who, (entry.times ?? 0) > 1 && word("before.times", lang, { n: entry.times! }), day && word(entry.late ? "before.late" : "before.due", lang, { day })];
      return known(entry, `${topic}: ${says.filter(Boolean).join(COMMA[lang])}`);
    }
    const value = valueOf(entry);
    const isYes = entry.what === "yes_waits";
    if (!isYes && entry.what !== "offer") return [];
    const who = isYes ? entry.yes_by : entry.by;
    if (!who) return known(entry, value && `${topic}: ${value}`);
    const key: WordKey = isYes ? (who === "me" ? "before.meYes" : "before.theyYes") : who === "me" ? "before.meOffered" : "before.theyOffered";
    return known(entry, filled(key, lang, { topic, value: value && entry.value?.kind === "text" ? QUOTED[lang](value) : value, ...(who === "me" ? {} : { name }) }));
  };
  /** A yes of the other side is a question; whether our user said yes, they know. `waits`: nobody has confirmed it. */
  const asked = (entry: Entry, waits: boolean): string => {
    const topic = entry.topic.names[lang];
    return waits && entry.yes_by === "them" ? word("before.saidYes", lang, { topic, name }) : topic;
  };
  const learned = (entry: Entry, waits: boolean): Learned[] => {
    // What has no value, such as a name, is said by the words it was said with.
    const text = entry.value ? valueOf(entry) : entry.proof[0] && proofText(entry.proof[0], lang)?.quote?.text;
    return known(entry, text).map((one) => ({ ...one, topic: asked(entry, waits) }));
  };
  return { valueOf, known, open, learned };
}
