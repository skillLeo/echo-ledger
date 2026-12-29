// The server's answers about people and projects (docs/MADAD_API.md: MM-04b the list and a page, MM-05 the place, MM-15a the
// rules), turned into what the pages show. It adds nothing: what cannot be read or has no proof is left out, what is not sure
// is never called agreed, and no name, value or quote goes anywhere but onto the page.
import { dayText, valueText } from "../../madad/cards";
import type { Choices, WhereAnswer } from "../../madad/pages/beforeAnswer";
import { calledName, COMMA, entriesIn, isUnchecked, type Entry, type OpenEntry } from "../../madad/pages/entries";
import type { CardValue, Names, Proof as Given } from "../../madad/store/events";
import { word } from "../../madad/words";
import { recordingSourceLabel } from "../../lib/format";
import type {
  CallRow, DocumentRow, FactToCheck, Form, Look, LooseCall, PeopleList, Person, PersonLabel, PersonRow, Proof, Rule, RuleKind, RuleMeaning, RuleOp, Said, SourceRow, Spoken, Teaching, Topic, TopicState, TwoWays, Where,
} from "./data";
import { ALL_LINES, type Words } from "./words";

type Side = "me" | "them";
/** In the list no point has a proof, and a yes to something without a name of its own has no topic. */
type Point = Omit<OpenEntry, "topic" | "proof"> & { topic?: { names: Names }; proof?: Given[] };
interface CallAnswer { id: string; title: string | null; source_app: string | null; started_at: string; duration_ms: number | null; facts?: number }

export interface ListAnswer {
  projects: {
    id: string; parent_id: string | null; name: string; kind: PersonLabel | null;
    calls: number; voice_notes: number; documents: number; agreed: number; open: number; last_call_at: string | null; next_call_at: string | null;
    last_agreed: Point[]; to_settle: Point[];
  }[];
  loose: { count: number; calls: CallAnswer[] };
  suggestion: { project_id: string; reason: "number" | "name"; call_ids: string[] } | null;
}
export interface TopicRow {
  state: TopicState;
  id: string;
  topic?: { id?: string; names: Names };
  by?: Side;
  value?: CardValue;
  tax?: Entry["tax"];
  at?: string;
  proof?: Given[];
  checked?: boolean;
  before?: { value: CardValue; tax?: Entry["tax"]; at: string };
  outcome?: "kept" | "broken";
  open?: Point[];
}
/** What two engines heard differently: both readings, the one that the transcript shows first. */
export interface TwoWaysRow {
  id: string;
  topic?: TopicRow["topic"] | null;
  asks?: string;
  readings: { quote: string; value?: CardValue; tax?: Entry["tax"]; due?: string }[];
  proof?: Given[];
}
export interface PageAnswer {
  project: { id: string; name: string; kind: PersonLabel | null };
  next_call_at: string | null;
  last_call_at: string | null;
  read: { done: number; of: number };
  counts: { calls: number; voice_notes: number; documents: number; agreed: number; open: number };
  topics: TopicRow[];
  two_ways?: TwoWaysRow[];
  calls: CallAnswer[];
  documents: { id: string; name: string; pages: number | null; status: "ready" | "extracting" | "failed"; added_at: string | null; facts: number }[];
}
export type PlaceAnswer = WhereAnswer & { choices: Choices };
export interface RuleReading { op: RuleOp | null; kind: RuleKind | null; value: CardValue | null; which_money?: boolean; watched?: boolean | null; language?: string | null }
export interface RuleAnswer extends RuleReading { id: string; topic_id: string | null; text: string; private: boolean; updated_at: string }

const [en, ar, ur] = ALL_LINES.aYes;
const A_YES: Names = { en, ar, ur };
const entryOf = <P extends Point>(point: P) => ({ ...point, topic: point.topic ?? { names: A_YES }, proof: point.proof ?? [] });
const quoted = (text: string) => `“${text}”`;

/** One proof, or nothing for a kind these pages do not know. */
export function proofOf(given: Given): Proof | null {
  const none = { opens: true, at: null, ms: null, page: null, name: null };
  switch (given.kind) {
    case "call":
    case "voice_note":
      return { ...none, kind: given.kind, at: given.at, ms: given.start_ms, recordingId: given.recording_id, plays: given.playable };
    case "document":
      return { ...none, kind: "document", at: given.at ?? null, page: given.page ?? null, name: given.name, fileId: given.file_id };
    case "web":
      return { ...none, kind: "web", at: given.checked_at, name: given.title };
    case "user":
      return { ...none, kind: "user", at: given.at };
    default:
      return null;
  }
}

/** The exact words. What our user tells of somebody's yes is no quote: nobody said it so. */
function quoteOf(given: Given): Said | null {
  if (given.kind === "user") return given.said_by || !given.text ? null : { text: quoted(given.text), lang: "" };
  return "quote" in given && given.quote ? { text: quoted(given.quote), lang: "quote_lang" in given ? given.quote_lang : "" } : null;
}

export function topicOf(row: TopicRow, words: Words, name: string): Topic | null {
  const { lang, w } = words;
  const { valueOf, open } = entriesIn(lang, name);
  const topic = (row.topic?.names ?? A_YES)[lang];
  // The same sentences as before a call; here the topic stands above them already.
  const lookOf = (of: { id: string; checked?: boolean; proof?: Given[] }, text: string, exact?: string): Look | undefined => (isUnchecked(of) ? { id: of.id, name: topic, value: text, exact, proofs: (of.proof ?? []).flatMap((one) => proofOf(one) ?? []) } : undefined);
  const all = (row.open ?? []).flatMap((point) => open(entryOf(point)).map(({ text: whole, look }) => {
    const text = whole.startsWith(`${topic}: `) ? whole.slice(topic.length + 2) : whole;
    return { text, look: lookOf(point, text, look?.exact) };
  }));
  if (row.outcome) { const text = w(row.outcome === "kept" ? "wasKept" : "wasBroken"); all.unshift({ text, look: lookOf(row, text) }); }
  const given = row.proof?.length ? row.proof : (row.open ?? []).flatMap((point) => point.proof ?? []);
  const proofs = given.flatMap((one) => proofOf(one) ?? []);
  const quote = given.map(quoteOf).find((one) => one !== null) ?? null;
  const exact = valueOf(entryOf({ ...row, what: row.state }));
  // What is open about it stands for a value that is not there. But words of its own that nobody has looked at stay, with their
  // mark: another fact beside them says nothing about them.
  const isOwn = isUnchecked(row) && !!row.proof?.length && quote !== null;
  const first = exact || (isOwn && all[0]?.look?.id !== row.id) ? undefined : all.shift();
  const value = exact ?? first?.text ?? quote?.text;
  if (!value || proofs.length === 0) return null;
  const look = first ? first.look : lookOf(row, value, exact);
  // The same fact once more in other words: its mark stands at the value already.
  const isSaid = (note: { look?: Look }) => !note.look || note.look.id === look?.id;
  const notes = all.filter(isSaid).map(({ text }) => text);
  const unseen = all.flatMap((note) => (isSaid(note) ? [] : note.look!));
  const before = row.before && valueOf(entryOf({ ...row, value: row.before.value, tax: row.before.tax, what: row.state }));
  return {
    id: row.id, name: topic, value, exact: exact ?? "", at: row.at ?? null, notes, ...(look && { look }), ...(unseen.length > 0 && { unseen }), before: before ? { value: before, at: row.before!.at } : null, promised: 0,
    state: row.state, saidBy: row.by ?? null, quote: quote?.text === value ? null : quote, proofs,
  };
}

/** The question with both readings. The values stand above the words only where both have one and the two are not the same. */
export function twoWaysOf(row: TwoWaysRow, words: Words, name: string, rows: ReadonlyMap<string | undefined, string>): TwoWays | null {
  const { lang } = words;
  const { valueOf } = entriesIn(lang, name);
  const proofs = (row.proof ?? []).flatMap((one) => proofOf(one) ?? []);
  if (row.readings.length !== 2 || !row.readings.every((one) => one.quote) || proofs.length === 0) return null;
  const topic = row.topic ?? { names: A_YES };
  const values = row.readings.map(({ due, value, tax }) => {
    const day = due && dayText(due, lang);
    return day ? word("before.due", lang, { day }) : valueOf({ id: row.id, topic, value, tax, proof: [] });
  });
  const differ = values.every(Boolean) && values[0] !== values[1];
  const spoken = row.proof?.[0];
  const reading = (n: 0 | 1) => ({ value: differ ? values[n]! : null, quote: { text: quoted(row.readings[n].quote), lang: spoken && "quote_lang" in spoken ? spoken.quote_lang : "" } });
  return {
    id: row.id, name: topic.names[lang], at: (row.topic && rows.get(row.topic.id)) ?? null, asks: row.asks === "prices" || row.asks === "dates" ? row.asks : "answers",
    first: reading(0), second: reading(1), yes: row.proof?.[1] ? quoteOf(row.proof[1]) : null, proofs,
  };
}

function callOf(call: CallAnswer, words: Words): LooseCall {
  const app = call.source_app;
  return {
    id: call.id, title: call.title?.trim() || words.w("source.call"), kind: app === "voice_note" ? "voice_note" : app === "phone_call" ? "phone" : "meeting",
    app: app && app !== "voice_note" ? recordingSourceLabel(app, words.lang === "ur" ? "ur" : "en") : null, at: call.started_at, ms: call.duration_ms ?? 0,
  };
}

export function listFrom(answer: ListAnswer, words: Words): PeopleList {
  const names = new Map(answer.projects.map(({ id, name }) => [id, name]));
  const people = answer.projects.map((p): PersonRow => {
    const { valueOf, open } = entriesIn(words.lang, calledName(p));
    // Whatever the server calls it: what nobody has looked at was never agreed.
    const agreed = p.last_agreed.filter((point) => !isUnchecked(point)).map(entryOf).flatMap((entry) => { const value = valueOf(entry); return value ? [`${entry.topic.names[words.lang]}: ${value}`] : []; });
    const settle = p.to_settle.slice(0, 2).map(entryOf).flatMap(open).map(({ text, look }) => ({ text, ...(look && { look: look.id }) }));
    return {
      id: p.id, name: p.name, label: p.kind, parent: (p.parent_id && names.get(p.parent_id)) || null, calls: p.calls, voiceNotes: p.voice_notes, documents: p.documents,
      next: p.next_call_at, last: p.last_call_at, agreedLine: words.dots(...agreed) || null, openLine: words.dots(...settle.map(({ text }) => text)) || null, openPoints: settle, agreed: p.agreed, open: p.open,
    };
  });
  const { loose, suggestion } = answer;
  return {
    people, loose: loose.calls.map((call) => callOf(call, words)), looseCount: loose.count,
    suggestion: suggestion && { personId: suggestion.project_id, callIds: suggestion.call_ids, reason: suggestion.reason },
  };
}

/** `GET /api/madad/projects/{project}/speak`: the people of the file, and our user. */
export interface SpeakAnswer { me: string | null; people: { name: string; spoken_to_as: string | null }[] }
const formOf = (said: string | null): Form | null => (said === "her" || said === "him" ? said : null);

type Somewhere = NonNullable<WhereAnswer["where"]>;
const placeOf = (place: Somewhere | null, words: Words): Where | undefined => (place ? {
  id: place.city ? `${place.country}/${place.city}` : place.country,
  name: [place.city_names?.[words.lang], place.country_names[words.lang]].filter(Boolean).join(COMMA[words.lang]), tz: place.tz,
} : undefined);

export const meaningOf = (rule: RuleReading, words: Words): RuleMeaning => ({
  op: rule.op, kind: rule.kind, value: (rule.value && valueText(rule.value, words.lang)) || null, whichMoney: rule.which_money === true, watched: rule.watched ?? null, language: rule.language ?? undefined,
});
const ruleOf = (rule: RuleAnswer, words: Words): Rule => ({
  // What does not say that it is for everybody's eyes is private.
  id: rule.id, text: rule.text, private: rule.private !== false, meaning: meaningOf(rule, words), topicId: rule.topic_id ?? undefined, version: rule.updated_at,
});

const READ = { ready: "read", extracting: "reading", failed: "unread" } as const;

/** One person's page. `where`, `rules` and `speak` are null when the server has no such part for this account. */
export function personFrom(answer: PageAnswer, where: PlaceAnswer | null, rules: RuleAnswer[] | null, words: Words, speak: SpeakAnswer | null = null): Person {
  const { project, counts } = answer;
  const name = calledName(project);
  const topics = answer.topics.flatMap((row) => topicOf(row, words, name) ?? []);
  const shown = new Set(topics.map(({ id }) => id));
  const rows = new Map(answer.topics.filter((row) => row.topic?.id && shown.has(row.id)).map((row) => [row.topic!.id, row.id]));
  const twoWays = (answer.two_ways ?? []).flatMap((row) => twoWaysOf(row, words, name, rows) ?? []);
  return {
    row: {
      id: project.id, name: project.name, label: project.kind, calls: counts.calls, voiceNotes: counts.voice_notes, documents: counts.documents, next: answer.next_call_at, last: answer.last_call_at,
      agreedLine: null, openLine: null, agreed: counts.agreed, open: counts.open,
    },
    ...(where && {
      places: where.choices, where: placeOf(where.where, words),
      // Asked before, or a team: the question stays away. It can still be said by hand.
      where_guess: where.where_ask ? placeOf(where.where_guess, words) : undefined,
    }),
    ...(speak && { forms: speak.people.map((one): Spoken => ({ name: one.name, form: formOf(one.spoken_to_as) })) }),
    topics,
    ...(twoWays.length > 0 && { twoWays }),
    calls: answer.calls.map((call): CallRow => ({ ...callOf(call, words), facts: call.facts ?? 0 })),
    documents: answer.documents.map((d): DocumentRow => ({ id: d.id, name: d.name, pages: d.pages, rows: null, addedAt: d.added_at, usedIn: 0, facts: d.facts, state: READ[d.status] ?? "read" })),
    rules: rules?.map((rule) => ruleOf(rule, words)) ?? null,
    ruleIdeas: [], tries: [],
  };
}

/** Teach: everything that was added, the newest first, and what the other side said yes to and nobody has confirmed. */
export function teachingFrom(answer: PageAnswer, loose: readonly LooseCall[], words: Words): Teaching {
  const { learned } = entriesIn(words.lang, calledName(answer.project));
  const blank = { pages: null, messages: null, ms: null };
  // How much is read is known only for all of them together: as long as something is missing, no single call is called read.
  const read = answer.read.done >= answer.read.of ? "read" as const : null;
  const sources: SourceRow[] = [
    ...answer.documents.map((d): SourceRow => ({ ...blank, id: d.id, name: d.name, kind: "document", pages: d.pages, at: d.added_at, state: READ[d.status] ?? null })),
    ...answer.calls.map((c): SourceRow => { const { id, title, kind, at, ms } = callOf(c, words); return { ...blank, id, name: title, kind: kind === "voice_note" ? "voice_note" : "call", at, ms, state: read }; }),
  ].sort((a, b) => (b.at ?? "").localeCompare(a.at ?? ""));
  const waits = answer.topics.flatMap((row) => row.open ?? []).filter((point) => point.what === "yes_waits" && point.yes_by === "them" && point.value).map(entryOf);
  const toCheck = waits.flatMap((entry): FactToCheck[] => {
    const proof = entry.proof.flatMap((one) => proofOf(one) ?? [])[0];
    return proof ? learned(entry, true).map(({ id, topic, text, unchecked }) => ({ id, topic, value: text, proof, ...(unchecked && { unchecked }) })) : [];
  });
  return { sources, choice: null, toCheck, calls: [...loose], examples: [] };
}
