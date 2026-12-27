// The server's answer about one person or project before a call (docs/MADAD_API.md, MM-05), turned into what the page shows. It adds
// nothing: an entry that cannot be read is left out, and what nobody said is never shown as known.
import { initial } from "../frame/SideHead";
import type { Names } from "../store/events";
import type { WindowLang } from "../words";
import type { BeforeData, Place, Sentence, Where } from "./data";
import { calledName, COMMA, entriesIn, isUnchecked, type Entry, type OpenEntry } from "./entries";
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
export interface BeforeAnswer extends WhereAnswer {
  file: { id: string; name: string; kind: string | null };
  read: { done: number; of: number };
  /** How much there is of it. An older server does not say. */
  counts?: { calls: number; voice_notes: number; documents: number };
  last_agreed: Entry | null;
  /** Two values for one topic that both claim to be settled, the newer one first. */
  which?: { topic_id: string; topic: { kind: string; names: Names }; facts: Entry[] } | null;
  open: OpenEntry[];
  /** Missing: a server that does not know them yet. */
  sentences?: { state: "none" | "writing" | "ready"; items: { id: string; lang: WindowLang; text: string; meaning: Partial<Record<WindowLang, string>> }[] };
}
/** Everything for "Another place". */
export interface Choices {
  cities: { id: string; country: string; names: Names }[];
  countries: { id: string; names: Names }[];
}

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

/** What somebody can begin with, in the language of the calls; what it means in the window's own, when that is another one. */
function sentencesFrom(sentences: BeforeAnswer["sentences"], lang: WindowLang): BeforeData["sentences"] {
  if (sentences?.state === "writing") return "writing";
  if (sentences?.state !== "ready") return null;
  return sentences.items.map(({ id, lang: spoken, text, meaning }): Sentence => {
    const means = spoken === lang ? undefined : meaning[lang];
    return { id, text: { lang: spoken, text }, meaning: means ? { lang, text: means } : undefined };
  });
}

export function beforeFrom(answer: BeforeAnswer, lang: WindowLang): Pick<BeforeData, "them" | "file" | "where" | "lastAgreed" | "open" | "confirm" | "which" | "sentences"> {
  const { file, read } = answer;
  const name = calledName(file);
  const { valueOf, known, open, learned } = entriesIn(lang, name);
  // Whatever the server calls it: what nobody has looked at was never agreed.
  const last = answer.last_agreed && !isUnchecked(answer.last_agreed) ? answer.last_agreed : null;
  const agreed = last ? valueOf(last) : undefined;
  const { which } = answer;
  const options = which?.facts.flatMap((one) => known(one, valueOf(one))) ?? [];
  return {
    them: { id: file.id, name, initial: initial(name) },
    file: { state: read.done < read.of ? "reading" : "ready", read: read.done, of: read.of },
    where: whereFrom(answer, lang),
    lastAgreed: (last && known(last, agreed && `${last.topic.names[lang]}: ${agreed}`)[0]) ?? null,
    open: answer.open.flatMap(open),
    confirm: answer.open.filter((entry) => entry.what === "yes_waits" && entry.yes_by === "them" && valueOf(entry)).flatMap((entry) => learned(entry, true)),
    // With one of them alone there is nothing to choose.
    which: which && options.length > 1 ? [{ id: which.topic_id, topic: which.topic.names[lang], about: which.topic.kind === "price" || which.topic.kind === "date" ? which.topic.kind : "other", options }] : [],
    sentences: sentencesFrom(answer.sentences, lang),
  };
}
