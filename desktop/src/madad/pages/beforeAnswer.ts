// The server's answer about one person or project before a call (docs/MADAD_API.md, MM-05), turned into what the page shows. It adds
// nothing: an entry that cannot be read is left out, and what nobody said is never shown as known.
import { valueText, dayText } from "../cards";
import { proofText } from "../cards/cardText";
import { initial } from "../frame/SideHead";
import type { CardValue, Names, Proof } from "../store/events";
import { word, type WindowLang, type WordKey } from "../words";
import type { BeforeData, Known, Learned, Place, Where } from "./data";
import { plain } from "./FilePicker";

interface Somewhere {
  country: string;
  city?: string;
  /** Missing for a country with several clocks as long as no city is known. */
  tz?: string;
  country_names: Names;
  city_names?: Names;
}
export interface WhereAnswer {
  where: Somewhere | null;
  where_guess: Somewhere | null;
  where_ask: boolean;
}
interface Entry {
  id: string;
  topic: { names: Names };
  /** Missing for a document. */
  by?: "me" | "them";
  value?: CardValue;
  tax?: "plus" | "included";
  proof: Proof[];
}
export interface BeforeAnswer extends WhereAnswer {
  file: { id: string; name: string; kind: string | null };
  read: { done: number; of: number };
  last_agreed: Entry | null;
  open: (Entry & { what: string; due?: string; late?: boolean; times?: number })[];
}
/** Everything for "Another place". */
export interface Choices {
  cities: { id: string; country: string; names: Names }[];
  countries: { id: string; names: Names }[];
}

const COMMA: Record<WindowLang, string> = { en: ", ", ar: "، ", ur: "، " };
/** The id of a place on the page: its country, and its city where one was named. */
const placeId = (country: string, city?: string) => (city ? `${country}/${city}` : country);
/** What the server is told: a place, or that nobody is to be asked again. */
export function whereAnswer(answer: { place: string } | "skip"): { country: string | null; city?: string } {
  if (answer === "skip") return { country: null };
  const [country, city] = answer.place.split("/");
  return city ? { country, city } : { country };
}

const named = (place: Somewhere, lang: WindowLang) => [place.city_names?.[lang], place.country_names[lang]].filter(Boolean).join(COMMA[lang]);

function whereFrom({ where, where_guess: guess, where_ask }: WhereAnswer, lang: WindowLang): Where | undefined {
  if (where) return { state: "known", place: where.city_names?.[lang] ?? where.country_names[lang], tz: where.tz };
  if (!where_ask) return undefined;
  return { state: "ask", guess: guess ? { id: placeId(guess.country, guess.city), name: named(guess, lang) } : undefined };
}

/** The places whose name in any of the three languages has every typed part; those that begin with it first, and cities before countries. */
export function findPlaces({ cities, countries }: Choices, lang: WindowLang) {
  const country = new Map(countries.map(({ id, names }) => [id, names]));
  const all = [
    ...cities.map(({ id, country: of, names }) => ({ id: placeId(of, id), name: [names[lang], country.get(of)?.[lang]].filter(Boolean).join(COMMA[lang]), first: Object.values(names), more: Object.values(country.get(of) ?? {}) })),
    ...countries.map(({ id, names }) => ({ id, name: names[lang], first: Object.values(names), more: [] as string[] })),
  ].map(({ id, name, first, more }) => ({ id, name, begins: first.map(plain), text: plain([...first, ...more].join(" ")) }));
  return (typed: string): Place[] => {
    const words = plain(typed).split(/[\s,،]+/).filter(Boolean);
    if (words.length === 0) return [];
    const found = all.filter(({ text }) => words.every((part) => text.includes(part)));
    const begins = (one: (typeof all)[number]) => one.begins.some((name) => name.startsWith(words[0]));
    return [...found.filter(begins), ...found.filter((one) => !begins(one))].map(({ id, name }) => ({ id, name }));
  };
}

/** A sentence with its places filled in, or nothing when one of them has nothing to say. */
const filled = (key: WordKey, lang: WindowLang, fill: Record<string, string | undefined>) => (Object.values(fill).every(Boolean) ? word(key, lang, fill as Record<string, string>) : undefined);

export function beforeFrom(answer: BeforeAnswer, lang: WindowLang): Pick<BeforeData, "them" | "file" | "where" | "lastAgreed" | "open" | "confirm" | "sentences"> {
  const { file, read } = answer;
  // "James · Harbor Foods": people are called by the part before their company. A project keeps its whole name.
  const name = (file.kind === "project" || file.kind === "team" ? file.name : file.name.split(" · ")[0]).trim();
  const valueOf = ({ value, tax }: Entry) => {
    const text = value && valueText(value, lang);
    return text && tax ? word(tax === "plus" ? "before.plusTax" : "before.withTax", lang, { value: text }) : text;
  };
  const known = (entry: Entry, text: string | undefined): Known[] => (text ? [{ id: entry.id, text, from: (entry.proof[0] && proofText(entry.proof[0], lang)?.source) ?? "" }] : []);
  const open = answer.open.flatMap((entry) => {
    const topic = entry.topic.names[lang];
    const mine = entry.by === "me";
    if (entry.what === "promise") {
      const day = entry.due && dayText(entry.due, lang);
      const who = !entry.by ? word("before.promised", lang) : mine ? word("before.mePromised", lang) : word("before.theyPromised", lang, { name });
      const says = [who, (entry.times ?? 0) > 1 && word("before.times", lang, { n: entry.times! }), day && word(entry.late ? "before.late" : "before.due", lang, { day })];
      return known(entry, `${topic}: ${says.filter(Boolean).join(COMMA[lang])}`);
    }
    const value = valueOf(entry);
    if (entry.what !== "yes_waits" && entry.what !== "offer") return [];
    if (!entry.by) return known(entry, value && `${topic}: ${value}`);
    const key: WordKey = entry.what === "offer" ? (mine ? "before.meOffered" : "before.theyOffered") : mine ? "before.meYes" : "before.theyYes";
    return known(entry, filled(key, lang, { topic, value, ...(mine ? {} : { name }) }));
  });
  // Only their yes is a question: whether we said yes ourselves, our user knows.
  const confirm = answer.open.flatMap((entry): Learned[] => {
    const text = entry.what === "yes_waits" && entry.by === "them" ? valueOf(entry) : undefined;
    return text ? known(entry, text).map((one) => ({ ...one, topic: word("before.saidYes", lang, { topic: entry.topic.names[lang], name }) })) : [];
  });
  const last = answer.last_agreed;
  const agreed = last ? valueOf(last) : undefined;
  return {
    them: { name, initial: initial(name) },
    file: { state: read.done < read.of ? "reading" : "ready", read: read.done, of: read.of },
    where: whereFrom(answer, lang),
    lastAgreed: (last && known(last, agreed && `${last.topic.names[lang]}: ${agreed}`)[0]) ?? null,
    open,
    confirm,
    // The sentences come with the reading voice; until then the page says so.
    sentences: [],
  };
}
