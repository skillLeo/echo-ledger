// People & projects as the server answers it (docs/MADAD_API.md: MM-04b, MM-05, MM-15a and MM-15c), for the app's own window
// (screens/main.tsx with md_people in uiflags). Everybody and everything in it is invented. "&people=failed": the new pages
// cannot be opened; "&people=none": calls, and nobody yet; "&people=unchecked": nobody has looked at what was read about James
// (the mark goes with the answer).
import type { ListAnswer, PageAnswer, PlaceAnswer, RuleAnswer, TopicRow } from "../../src/v2/people/answers";
import type { OldAnswer } from "../../src/v2/people/oldAnswer";

const names = (en: string, ar: string, ur: string) => ({ en, ar, ur });
const sar = (value: number) => ({ kind: "amount" as const, value, unit: "SAR" });
const said = (quote: string, start_ms: number) => ({ kind: "call" as const, recording_id: "r5", at: "2026-12-01T10:12:00Z", playable: true, start_ms, end_ms: start_ms + 3_000, said_by: "them" as const, quote, quote_lang: "en" });
const PRICE = names("Website price", "سعر الموقع", "ویب سائٹ کی قیمت");
const DELIVERY = names("Delivery", "التسليم", "ڈیلیوری");
const PAYMENT = names("First payment", "الدفعة الأولى", "پہلی ادائیگی");
const waits = { id: "f9", what: "yes_waits", yes_by: "them" as const, by: "me" as const, topic: { names: DELIVERY }, value: { kind: "duration" as const, value: 3, unit: "week" as const }, proof: [said("Three weeks is fine for us.", 1_090_000)] };

const none = { calls: 0, voice_notes: 0, documents: 0, agreed: 0, open: 0, last_call_at: null, next_call_at: null, last_agreed: [], to_settle: [] };
const LIST: ListAnswer = {
  projects: [
    { id: "c-north", parent_id: null, name: "James · Northwind", kind: "client", calls: 7, voice_notes: 1, documents: 3, agreed: 3, open: 1, last_call_at: "2026-12-01T10:12:00Z", next_call_at: "2026-12-28T09:00:00Z", last_agreed: [{ id: "f1", what: "agreed", topic: { names: PRICE }, value: sar(5000) }], to_settle: [waits] },
    { ...none, id: "c-acme", parent_id: null, name: "Acme Holdings", kind: "client", calls: 4, documents: 1, last_call_at: "2026-11-24T08:00:00Z" },
    { ...none, id: "c-acme-con", parent_id: "c-acme", name: "Contracts", kind: "project", calls: 1, last_call_at: "2026-11-20T08:00:00Z" },
    { ...none, id: "c-aria", parent_id: null, name: "Aria Studio", kind: null, calls: 1, last_call_at: "2026-11-18T08:00:00Z" },
  ],
  loose: { count: 2, calls: [
    { id: "r1", title: "Kick-off", source_app: "phone_call", started_at: "2026-12-04T10:00:00Z", duration_ms: 780_000 },
    { id: "r2", title: "After the visit", source_app: "voice_note", started_at: "2026-12-03T10:00:00Z", duration_ms: 42_000 },
  ] },
  suggestion: { project_id: "c-north", reason: "number", call_ids: ["r1"] },
};

const TOPICS: TopicRow[] = [
  { state: "changed", id: "t1", topic: { names: PRICE }, by: "me", value: sar(5000), at: "2026-12-01T10:12:00Z", proof: [said("Okay, five thousand it is.", 872_000)], before: { value: sar(4800), at: "2026-11-20T09:00:00Z" } },
  { state: "agreed", id: "t2", topic: { names: PAYMENT }, by: "them", value: { kind: "percent", value: 50 }, at: "2026-12-01T10:20:00Z", proof: [said("Half before you start.", 1_240_000)] },
  { state: "open", id: "t3", topic: { names: DELIVERY }, by: "me", value: waits.value, at: "2026-12-01T10:18:00Z", proof: waits.proof, open: [waits] },
];
const page = (id: string): PageAnswer => {
  const row = LIST.projects.find((one) => one.id === id) ?? LIST.projects[0];
  const { name, kind, calls, voice_notes, documents, agreed, open, last_call_at, next_call_at } = row;
  const known = row.id === "c-north";
  return {
    project: { id: row.id, name, kind }, next_call_at, last_call_at, read: { done: calls, of: calls }, counts: { calls, voice_notes, documents, agreed, open }, topics: known ? TOPICS : [],
    calls: [
      { id: "r5", title: "Price and delivery", source_app: "zoom", started_at: "2026-12-01T10:00:00Z", duration_ms: 1_860_000, facts: known ? 4 : 0 },
      ...(known ? [{ id: "r2", title: "After the visit", source_app: "voice_note", started_at: "2026-11-25T10:00:00Z", duration_ms: 52_000, facts: 1 }] : []),
    ],
    documents: known ? [{ id: "f1", name: "Quotation-v2.pdf", pages: 3, status: "ready", added_at: "2026-12-02T09:00:00Z", facts: 2 }] : [],
  };
};

const CHICAGO = { country: "US", city: "Chicago", tz: "America/Chicago", country_names: names("United States", "الولايات المتحدة", "امریکہ"), city_names: names("Chicago", "شيكاغو", "شکاگو") };
const PLACE: PlaceAnswer = {
  where: null, where_guess: CHICAGO, where_ask: true,
  choices: { cities: [{ id: "Chicago", country: "US", names: CHICAGO.city_names }], countries: [{ id: "US", names: CHICAGO.country_names }] },
};
const RULES: { data: RuleAnswer[] } = { data: [
  { id: "u1", topic_id: "t1", text: "Never below 4,500 riyals for the website.", private: true, updated_at: "2026-12-02T09:00:00Z", op: "at_least", kind: "price", value: sar(4500), watched: true },
] };

const OLD: OldAnswer = {
  price: { calls: 12, minutes: 381, usd: 2.54 }, offer: { calls: 8, minutes: 250, usd: 1.67 }, credits_left_usd: 1.7, left_out: 1, done: 0, waiting: 0, asked: false, failed: [], waits_for: null, off: null,
  questions: [{ recording_id: "r2", name: "After the visit", at: "2026-10-14T10:00:00Z", usd: 0, voices: [
    { voice: "Speaker 1", lines: [{ text: "We can start the menu page first.", language: "en", at_ms: 4_200 }] },
    { voice: "Speaker 2", lines: [{ text: "پہلے مجھے قیمت بتا دیں۔", language: "ur", at_ms: 9_100 }] },
  ] }],
};

const HOSTING: TopicRow = { state: "document", id: "t4", topic: { names: names("Hosting", "الاستضافة", "ہوسٹنگ") }, value: sar(1200), at: "2026-12-02T09:00:00Z", proof: [{ kind: "document", file_id: "f1", name: "Quotation-v2.pdf", page: 2, quote: "Hosting, 1,200 SAR a year", quote_lang: "en" }] };
const LATE = { id: "f8", what: "promise", by: "them" as const, due: "2026-12-03", late: true, times: 1, topic: { names: names("Contract", "العقد", "معاہدہ") }, proof: [said("You get the contract by the third.", 1_300_000)] };
/** The same people, and what was read about James is not checked yet, but for what is in `answered`. */
const unchecked = (answered: Set<string>) => {
  const seen = <T extends { id: string }>(one: T): T => (answered.has(one.id) ? one : { ...one, checked: false });
  const left = <T extends { id: string }>(all: T[]) => all.filter(({ id }) => !answered.has(`not ${id}`)).map(seen);
  return {
    list: () => ({ ...LIST, projects: LIST.projects.map((one) => (one.id === "c-north" ? { ...one, open: 2, to_settle: left([...one.to_settle, LATE as (typeof one.to_settle)[number]]) } : one)) }),
    page: (id: string) => {
      const known = page(id);
      return known.topics.length === 0 ? known : { ...known, topics: [known.topics[1], ...left<TopicRow>([{ ...known.topics[0], state: "said" }, { ...known.topics[2], id: waits.id, open: left([waits]) }, HOSTING])] };
    },
  };
};

const failed = () => Promise.reject({ code: "failed", message: "The server could not answer." });

/** The core's commands of these pages. */
export function peopleCommands(what: string | null): Record<string, (args: { id?: string }) => unknown> {
  let old = OLD;
  const answered = new Set<string>();
  const mine = what === "unchecked" ? unchecked(answered) : null;
  return {
    ...(mine && { fact_answer: ({ fact, answer }: { fact?: string; answer?: string }) => void answered.add(answer === "not_important" ? `not ${fact}` : fact!) }),
    people_list: what === "failed" ? failed : mine ? mine.list : () => (what === "none" ? { ...LIST, projects: [], suggestion: null } : LIST),
    person_get: what === "failed" ? failed : ({ id }) => (mine ? mine.page : page)(id ?? ""),
    person_where: () => PLACE,
    person_speak: () => ({ me: null, people: [] }),
    person_rules: ({ id }) => (id === "c-north" ? RULES : { data: [] }),
    person_try: () => ({ answer: "quiet", card: null }),
    old_calls: ({ id }) => (id === "c-north" ? old : { ...OLD, price: { calls: 0, minutes: 0, usd: 0 }, offer: null, left_out: 0, questions: [] }),
    old_calls_read: () => (old = { ...old, price: { calls: 4, minutes: 131, usd: 0.87 }, offer: null, waiting: 8, asked: true }),
    old_calls_stop: () => (old = { ...OLD }),
    old_calls_voice: () => (old = { ...old, questions: [] }),
  };
}
