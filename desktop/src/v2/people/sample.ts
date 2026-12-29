// The invented people of the design (pictures 22 to 25), as a PeopleSource that keeps its changes in memory: for the
// picture page and the tests. Nobody here is real, and no word is from a call.
import {
  PeopleError,
  type CallRow, type DocumentRow, type FactToCheck, type LooseCall, type PeopleSource, type Person, type PersonLabel, type PersonRow, type Proof, type Rule,
  type RuleMeaning, type Spoken, type Teaching, type Topic, type TryAnswer, type Where,
} from "./data";
import type { Choices } from "../../madad/pages/beforeAnswer";
import { calledName } from "../../madad/pages/entries";
import type { PeopleLang } from "./words";
import type { OldCalls } from "./useOldCalls";

/** The sample's "now": Thursday 7 January 2027, 9:00, in the time zone of the computer. */
export const SAMPLE_NOW = new Date(2027, 0, 7, 9, 0);
const at = (y: number, m: number, d: number, h = 12, min = 0) => new Date(y, m - 1, d, h, min).toISOString();
const min = (m: number, s = 0) => (m * 60 + s) * 1000;

type Three = readonly [string, string, string];
const AT: Record<PeopleLang, 0 | 1 | 2> = { en: 0, ar: 1, ur: 2 };

const NAMES: Record<string, Three> = {
  james: ["James · Harbor Foods", "جيمس · Harbor Foods", "جیمز · Harbor Foods"],
  ahmed: ["Ahmed · Falcon Trading", "أحمد · Falcon Trading", "احمد · Falcon Trading"],
  sara: ["Sara · Noor Clinic", "سارة · Noor Clinic", "سارہ · Noor Clinic"],
  web: ["Website team", "فريق الموقع", "ویب سائٹ ٹیم"],
  warehouse: ["New warehouse", "المستودع الجديد", "نیا گودام"],
  jobs: ["Job interviews", "مقابلات العمل", "ملازمت کے انٹرویو"],
};

/** A few of the places there are to choose, each with its clock; the United States have several, so there the city says it. */
const COUNTRIES: Record<string, { names: Three; tz?: string }> = {
  AE: { names: ["United Arab Emirates", "الإمارات", "متحدہ عرب امارات"], tz: "Asia/Dubai" },
  GB: { names: ["United Kingdom", "المملكة المتحدة", "برطانیہ"], tz: "Europe/London" },
  PK: { names: ["Pakistan", "باكستان", "پاکستان"], tz: "Asia/Karachi" },
  SA: { names: ["Saudi Arabia", "السعودية", "سعودی عرب"], tz: "Asia/Riyadh" },
  US: { names: ["United States", "الولايات المتحدة", "امریکہ"] },
};
const CITIES: Record<string, { names: Three; tz?: string }> = {
  "AE/dubai": { names: ["Dubai", "دبي", "دبئی"] },
  "GB/london": { names: ["London", "لندن", "لندن"] },
  "PK/karachi": { names: ["Karachi", "كراتشي", "کراچی"] },
  "PK/lahore": { names: ["Lahore", "لاهور", "لاہور"] },
  "SA/jeddah": { names: ["Jeddah", "جدة", "جدہ"] },
  "SA/riyadh": { names: ["Riyadh", "الرياض", "ریاض"] },
  "US/chicago": { names: ["Chicago", "شيكاغو", "شکاگو"], tz: "America/Chicago" },
  "US/new-york": { names: ["New York", "نيويورك", "نیویارک"], tz: "America/New_York" },
};
const inThree = ([en, ar, ur]: Three) => ({ en, ar, ur });
const CHOICES: Choices = {
  cities: Object.entries(CITIES).map(([id, { names }]) => ({ id: id.split("/")[1], country: id.split("/")[0], names: inThree(names) })),
  countries: Object.entries(COUNTRIES).map(([id, { names }]) => ({ id, names: inThree(names) })),
};
const placeAt = (id: string, l: 0 | 1 | 2): Where => {
  const country = COUNTRIES[id.split("/")[0]];
  const city = CITIES[id];
  return { id, name: [city?.names[l], country.names[l]].filter(Boolean).join(l === 0 ? ", " : "، "), tz: city?.tz ?? country.tz };
};
/** James said "London time" once: a question. Sara's number is American, and its country has several clocks. Ahmed's place was
 *  answered long ago. Nobody knows the others'. */
const placed = (id: string, l: 0 | 1 | 2): Pick<Person, "where" | "where_guess" | "places"> => ({
  places: CHOICES,
  ...(id === "ahmed" && { where: placeAt("SA/riyadh", l) }), ...(id === "james" && { where_guess: placeAt("GB/london", l) }), ...(id === "sara" && { where_guess: placeAt("US", l) }),
});

/** Our user has said it of Ahmed, and of nobody else. */
const formsOf = (id: string, row: PersonRow): Spoken[] => (row.label === "project" || row.label === "team" ? [] : [{ name: calledName({ name: row.name, kind: row.label }), form: id === "ahmed" ? "him" : null }]);

/** What the server would read in a rule, for the few the tests and pictures write. */
export function readSample(text: string): RuleMeaning {
  const number = /\d[\d,]*/.exec(text)?.[0];
  const money = /SAR|AED|ريال|ریال/.test(text);
  const op = /below|less|under|أقل|کم/i.test(text) ? "at_least" as const : /never|not promise|أبدًا|کبھی/i.test(text) ? "never" as const : null;
  return { op, kind: money ? "price" : null, value: number ? `${number}${money ? " SAR" : ""}` : null, whichMoney: /dollar/i.test(text), watched: op === null ? null : op !== "never" || !!number, language: "en" };
}

const LINES: Record<string, { agreed: Three; open: Three | null }> = {
  james: { agreed: ["Website 5,000 SAR, 8 pages", "الموقع 5,000 ريال، 8 صفحات", "ویب سائٹ 5,000 ریال، 8 صفحے"], open: ["First payment and date", "الدفعة الأولى والموعد", "پہلی ادائیگی اور تاریخ"] },
  ahmed: { agreed: ["Storage 2,400 SAR a month", "التخزين 2,400 ريال في الشهر", "گودام 2,400 ریال ماہانہ"], open: null },
  sara: { agreed: ["Booking page, 3,200 SAR", "صفحة الحجز، 3,200 ريال", "بکنگ کا صفحہ، 3,200 ریال"], open: ["Hosting and start date", "الاستضافة وموعد البدء", "ہوسٹنگ اور شروع کی تاریخ"] },
  web: { agreed: ["Blue design, version 3", "التصميم الأزرق، النسخة 3", "نیلا ڈیزائن، ورژن 3"], open: ["Photos, texts, launch day", "الصور والنصوص ويوم الإطلاق", "تصویریں، متن، لانچ کا دن"] },
  warehouse: { agreed: ["Rent from 1 March", "الإيجار من 1 مارس", "کرایہ 1 مارچ سے"], open: ["Who pays for the shelves", "من يدفع ثمن الرفوف", "شیلف کے پیسے کون دے گا"] },
  jobs: { agreed: ["Salary from 9,000 SAR", "راتب من 9,000 ريال", "تنخواہ 9,000 ریال سے"], open: ["Questions about the team", "أسئلة عن الفريق", "ٹیم کے بارے میں سوال"] },
};

const rows = (l: 0 | 1 | 2): PersonRow[] => {
  const row = (id: string, label: PersonLabel, calls: number, documents: number, agreed: number, open: number, when: Partial<PersonRow>): PersonRow => ({
    id, name: NAMES[id][l], label, calls, documents, agreed, open, next: null, last: null, agreedLine: LINES[id].agreed[l], openLine: LINES[id].open?.[l] ?? null, ...when,
  });
  return [
    row("james", "client", 7, 3, 3, 1, { next: at(2027, 1, 7, 11), last: at(2026, 12, 17) }),
    row("ahmed", "supplier", 11, 6, 5, 0, { last: at(2027, 1, 6, 15) }),
    row("sara", "client", 4, 2, 2, 2, { last: at(2027, 1, 3, 10) }),
    row("web", "developer", 12, 5, 9, 3, { next: at(2027, 1, 8, 10), last: at(2026, 12, 30) }),
    row("warehouse", "project", 6, 8, 4, 1, { last: at(2026, 12, 31, 13) }),
    row("jobs", "interview", 2, 3, 1, 1, { next: at(2027, 1, 13, 16), interview: { cv: true, stories: 6, ready: true } }),
  ];
};

const call = (y: number, m: number, d: number, h: number, mm: number, ms: number): Proof => ({ kind: "call", opens: true, at: at(y, m, d, h, mm), ms, page: null, name: null, recordingId: `rec-${m}-${d}` });
const doc = (name: string, page: number): Proof => ({ kind: "document", opens: true, at: null, ms: null, page, name, fileId: name });
const voice = (ms: number): Proof => ({ kind: "voice", opens: true, at: null, ms, page: null, name: null, recordingId: "rec-voice" });

const AGREED = call(2026, 12, 1, 15, 12, min(14, 32));

const topics = (l: 0 | 1 | 2): Topic[] => {
  const topic = (id: string, name: Three, value: Three, state: Topic["state"], quote: string, proofs: Proof[], more: Partial<Topic> = {}): Topic =>
    ({ id, name: name[l], value: value[l], before: null, promised: 0, state, saidBy: "them", quote: { text: quote, lang: "en" }, proofs, exact: value[l], ...more });
  return [
    topic("price", ["Website price", "سعر الموقع", "ویب سائٹ کی قیمت"], ["5,000 SAR", "5,000 ريال", "5,000 ریال"], "agreed", "“Five thousand for the website is fine.”", [AGREED]),
    topic("pages", ["Number of pages", "عدد الصفحات", "صفحوں کی تعداد"], ["8 pages", "8 صفحات", "8 صفحے"], "changed", "“Yes, let’s make it eight pages.”", [call(2026, 12, 1, 15, 12, min(9, 10))],
      { before: { value: (["6 pages", "6 صفحات", "6 صفحے"] as const)[l], at: at(2026, 11, 24) } }),
    topic("app", ["Mobile app", "التطبيق", "موبائل ایپ"], ["Separate price", "سعر منفصل", "الگ قیمت"], "document", "“Mobile app: separate price.”", [doc("Quotation-v2.pdf", 2)], { saidBy: null }),
    topic("logo", ["Logo payment", "دفعة الشعار", "لوگو کی ادائیگی"], ["800 SAR, not paid", "800 ريال، لم تُدفع", "800 ریال، ادا نہیں ہوئے"], "open", "“I will pay next week.”",
      [call(2026, 12, 15, 16, 0, min(3, 44)), call(2026, 12, 8, 14, 0, min(6, 10))], { promised: 2 }),
    topic("decides", ["Who decides", "من يقرر", "فیصلہ کون کرتا ہے"], ["James and Helen", "جيمس وهيلين", "جیمز اور ہیلن"], "said", "“Helen has to say yes too.”", [{ kind: "voice_note", opens: true, at: at(2026, 12, 17), ms: min(0, 41), page: null, name: null, recordingId: "rec-12-17" }]),
    topic("hours", ["Working hours", "ساعات العمل", "کام کے اوقات"], ["London time", "بتوقيت لندن", "لندن کے وقت پر"], "said", "“I work nine to five, London time.”", [call(2026, 11, 24, 11, 0, min(2, 15))]),
  ];
};

const calls = (l: 0 | 1 | 2): CallRow[] => {
  const phone = (["Phone call", "مكالمة هاتفية", "فون کال"] as const)[l];
  const whatsapp = (["WhatsApp call", "مكالمة واتساب", "واٹس ایپ کال"] as const)[l];
  const row = (id: string, title: Three, kind: CallRow["kind"], app: string | null, when: string, ms: number, facts: number): CallRow => ({ id, title: title[l], kind, app, at: when, ms, facts });
  return [
    row("rec-12-17", ["Helen also decides", "هيلين تقرر أيضًا", "ہیلن بھی فیصلہ کرتی ہیں"], "voice_note", null, at(2026, 12, 17), min(0, 58), 1),
    row("rec-12-15", ["Logo payment and photos", "دفعة الشعار والصور", "لوگو کی ادائیگی اور تصویریں"], "meeting", "Google Meet", at(2026, 12, 15, 16), min(18), 2),
    row("rec-12-8", ["Logo payment", "دفعة الشعار", "لوگو کی ادائیگی"], "phone", whatsapp, at(2026, 12, 8, 14), min(12), 1),
    row("rec-12-1", ["Price and pages agreed", "الاتفاق على السعر والصفحات", "قیمت اور صفحے طے ہوئے"], "meeting", "Google Meet", at(2026, 12, 1, 15, 12), min(31), 5),
    row("rec-11-24", ["First plan", "الخطة الأولى", "پہلا منصوبہ"], "meeting", "Zoom", at(2026, 11, 24, 11), min(26), 4),
    row("rec-11-19", ["What Harbor Foods needs", "ما تحتاجه Harbor Foods", "Harbor Foods کو کیا چاہیے"], "voice_note", null, at(2026, 11, 19), min(1, 20), 2),
    row("rec-11-17", ["First talk", "أول حديث", "پہلی بات چیت"], "phone", phone, at(2026, 11, 17), min(9), 1),
  ];
};

const documents = (): DocumentRow[] => [
  { id: "Quotation-v2.pdf", name: "Quotation-v2.pdf", pages: 3, rows: null, addedAt: at(2026, 11, 30), usedIn: 2 },
  { id: "Brand-guide.pdf", name: "Brand-guide.pdf", pages: 14, rows: null, addedAt: at(2026, 11, 24), usedIn: 0 },
  { id: "Page-list.xlsx", name: "Page-list.xlsx", pages: null, rows: 8, addedAt: at(2026, 12, 2), usedIn: 0 },
];

const RULES: Three[] = [
  ["Do not go below 4,500 SAR for the website.", "لا تقبل أقل من 4,500 ريال للموقع.", "ویب سائٹ کے لیے 4,500 ریال سے کم پر نہ جائیں۔"],
  ["50% must be paid before the work starts.", "يجب دفع 50% قبل بدء العمل.", "کام شروع ہونے سے پہلے 50% ادائیگی لازمی ہے۔"],
];
const IDEAS: Three[] = [
  ["Warn me if the delivery time is under 10 days.", "نبّهني إذا كانت مدة التسليم أقل من 10 أيام.", "اگر ڈیلیوری کا وقت 10 دن سے کم ہو تو مجھے بتائیں۔"],
  ["Do not promise a discount without asking me.", "لا تعد بخصم قبل أن تسألني.", "مجھ سے پوچھے بغیر رعایت کا وعدہ نہ کریں۔"],
  ["Keep my answers short and polite.", "اجعل ردودي قصيرة ومهذبة.", "میرے جواب مختصر اور شائستہ رکھیں۔"],
];

const TRIES = ["So it’s four thousand, right?", "Can you start before the first payment?", "Didn’t we say six pages?", "Okay."];
const quoted = (text: string) => `“${text}”`;

function answer(words: string, l: 0 | 1 | 2): TryAnswer {
  const said = words.toLocaleLowerCase();
  const own = (["en", "ar", "ur"] as const)[l];
  const say = (en: string, mine: Three) => [{ text: en, lang: "en" }, { text: l === 0 ? mine[1] : mine[l], lang: l === 0 ? "ar" : own }];
  if (/four thousand|4,?000|أربعة آلاف/.test(said)) {
    return { kind: "changed", title: (["Careful: the price changed", "انتبه: السعر تغيّر", "دھیان دیں: قیمت بدل گئی ہے"] as const)[l],
      text: (["You agreed 5,000. Now James says 4,000.", "اتفقتما على 5,000. الآن يقول جيمس 4,000.", "5,000 طے ہوئے تھے۔ اب جیمز 4,000 کہہ رہے ہیں۔"] as const)[l], proof: AGREED, ruleNumber: null,
      say: say("We agreed 5,000 riyals for the website on 1 December.", ["", "اتفقنا على 5,000 ريال للموقع في 1 ديسمبر.", "ویب سائٹ کے لیے 1 دسمبر کو 5,000 ریال طے ہوئے تھے۔"]) };
  }
  if (/before (the first payment|i pay)/.test(said)) {
    return { kind: "rule", title: (["This is against your rule", "هذا يخالف تعليماتك", "یہ آپ کی ہدایت کے خلاف ہے"] as const)[l],
      text: (["You start only after 50% is paid.", "تبدأ العمل فقط بعد دفع 50%.", "آپ 50% ادائیگی کے بعد ہی کام شروع کرتے ہیں۔"] as const)[l], proof: null, ruleNumber: 2,
      say: say("We can start as soon as the first 50 percent arrives.", ["", "نبدأ فور وصول الدفعة الأولى 50%.", "پہلے 50% آتے ہی ہم کام شروع کر دیں گے۔"]) };
  }
  if (/six pages|6 pages/.test(said)) {
    return { kind: "note", title: (["This changed on 1 December", "تغيّر هذا في 1 ديسمبر", "یہ 1 دسمبر کو بدلا تھا"] as const)[l],
      text: (["It was 6 pages. Then you both agreed on 8.", "كانت 6 صفحات، ثم اتفقتما على 8.", "پہلے 6 صفحے تھے، پھر دونوں 8 پر راضی ہوئے۔"] as const)[l], proof: call(2026, 12, 1, 15, 12, min(9, 10)), ruleNumber: null,
      say: say("We started with six pages. On 1 December we agreed on eight.", ["", "بدأنا بست صفحات، وفي 1 ديسمبر اتفقنا على ثماني.", "ہم نے چھ صفحوں سے شروع کیا تھا۔ 1 دسمبر کو آٹھ طے ہوئے۔"]) };
  }
  return { kind: "quiet", title: "", text: "", proof: null, ruleNumber: null, say: [] };
}

const loose = (l: 0 | 1 | 2): LooseCall[] => [
  { id: "loose-1", title: (["Storage and delivery", "التخزين والتوصيل", "گودام اور ڈیلیوری"] as const)[l], kind: "phone", app: (["Phone call", "مكالمة هاتفية", "فون کال"] as const)[l], at: at(2027, 1, 6, 15), ms: min(6) },
  { id: "loose-2", title: (["A short question", "سؤال قصير", "ایک مختصر سوال"] as const)[l], kind: "meeting", app: "Zoom", at: at(2027, 1, 5, 12), ms: min(14) },
];

const teachingOf = (l: 0 | 1 | 2): Teaching => {
  const fact = (id: string, topic: Three, value: Three, proof: Proof): FactToCheck => ({ id, topic: topic[l], value: value[l], proof });
  const source = (id: string, name: string, kind: Teaching["sources"][number]["kind"], more: Partial<Teaching["sources"][number]>) =>
    ({ id, name, kind, pages: null, messages: null, at: null, ms: null, state: "read" as const, ...more });
  return {
    sources: [
      source("s1", "Quotation-v2.pdf", "document", { pages: 3 }),
      source("s2", (["Call with James", "مكالمة مع جيمس", "جیمز کے ساتھ کال"] as const)[l], "call", { at: at(2026, 12, 1, 15, 12), ms: min(31) }),
      source("s3", (["You, about James", "أنت، عن جيمس", "آپ، جیمز کے بارے میں"] as const)[l], "voice", { ms: min(0, 52) }),
      source("s4", (["WhatsApp chat with James", "محادثة واتساب مع جيمس", "جیمز کے ساتھ واٹس ایپ چیٹ"] as const)[l], "text", { messages: 46 }),
    ],
    choice: {
      topicId: "price", topic: (["Website price", "سعر الموقع", "ویب سائٹ کی قیمت"] as const)[l], about: "price",
      options: [
        { factId: "f-5000", value: (["5,000 SAR", "5,000 ريال", "5,000 ریال"] as const)[l], proof: AGREED },
        { factId: "f-4800", value: (["4,800 SAR", "4,800 ريال", "4,800 ریال"] as const)[l], proof: { kind: "email", opens: true, at: at(2026, 11, 20), ms: null, page: null, name: null, fileId: "mail" } },
      ],
    },
    toCheck: [
      fact("c1", ["Mobile app", "التطبيق", "موبائل ایپ"], ["Separate price", "سعر منفصل", "الگ قیمت"], doc("Quotation-v2.pdf", 2)),
      fact("c2", ["First payment", "الدفعة الأولى", "پہلی ادائیگی"], ["50% before the work starts", "50% قبل بدء العمل", "کام شروع ہونے سے پہلے 50%"], voice(min(0, 34))),
      fact("c3", ["Who decides", "من يقرر", "فیصلہ کون کرتا ہے"], ["James and Helen", "جيمس وهيلين", "جیمز اور ہیلن"], voice(min(0, 21))),
    ],
    calls: [],
    examples: [{ text: "Okay.", lang: "en", kind: "quiet" }, { text: "Can you start before I pay?", lang: "en", kind: "rule" }],
  };
};

/** James's earlier calls: nobody read them yet, and one of them had both voices on one microphone. */
const oldOf = (l: 0 | 1 | 2): OldCalls => ({
  price: { calls: 12, minutes: 381, usd: 2.54 },
  offer: { calls: 12, minutes: 381, usd: 2.54 },
  creditsLeft: 4.1, leftOut: 0, done: 0, waiting: 0, asked: false, failed: [], waitsFor: null, off: null,
  ask: [{
    callId: "old-1", usd: 0, name: (["Voice note after the visit", "رسالة صوتية بعد الزيارة", "ملاقات کے بعد وائس نوٹ"] as const)[l], at: at(2026, 10, 14, 17, 5),
    voices: [
      { id: "A", lines: [{ text: "We can start the menu page first.", lang: "en" }, { text: "I send you the plan on Sunday.", lang: "en" }] },
      { id: "B", lines: [{ text: "پہلے مجھے قیمت بتا دیں۔", lang: "ur" }, { text: "Helen decides with me.", lang: "en" }] },
    ],
  }],
});

export interface SampleOptions {
  /** Earlier calls that nobody read, on James's Teach page. */
  old?: Partial<OldCalls> | null;
  /** Nobody is there yet (picture 25). */
  empty?: boolean;
  /** Every answer fails this way, from the start; `fail` on the source changes it later. */
  fail?: "offline" | "failed" | null;
  /** Never answers (the loading look). */
  wait?: boolean;
}

export type SampleSource = PeopleSource & { fail: "offline" | "failed" | null };

export function sampleSource(lang: PeopleLang, { empty = false, fail = null, wait = false, old = null }: SampleOptions = {}): SampleSource {
  const l = AT[lang];
  let people = empty ? [] : rows(l);
  let looseCalls = empty ? [] : loose(l);
  const kept = new Map<string, { person: Person; teaching: Teaching }>();
  let made = 0;

  const blank = (row: PersonRow): { person: Person; teaching: Teaching } => ({
    person: { row, ...placed(row.id, l), forms: formsOf(row.id, row), topics: [], calls: [], documents: [], rules: [], ruleIdeas: IDEAS.map((i) => i[l]), auto: false, tries: [] },
    teaching: { sources: [], choice: null, toCheck: [], calls: [], examples: [] },
  });
  for (const row of people) kept.set(row.id, blank(row));
  if (!empty) {
    kept.set("james", {
      person: {
        row: people[0], ...placed("james", l), forms: formsOf("james", people[0]), topics: topics(l), calls: calls(l), documents: documents(), auto: true, ruleIdeas: IDEAS.map((i) => i[l]),
        rules: RULES.map((r, i): Rule => ({ id: `r${i + 1}`, text: r[l], private: i === 0 })), tries: TRIES.map((text) => ({ text: quoted(text), lang: "en" })),
      },
      teaching: teachingOf(l),
    });
  }

  const answerAfter = async <T>(value: () => T): Promise<T> => {
    if (wait) return new Promise<T>(() => undefined);
    await Promise.resolve();
    if (source.fail) throw new PeopleError(source.fail);
    return value();
  };
  const of = (id: string) => {
    const found = kept.get(id);
    if (!found) throw new PeopleError("failed");
    return found;
  };
  const setRow = (id: string, change: Partial<PersonRow>) => {
    people = people.map((p) => (p.id === id ? { ...p, ...change } : p));
    of(id).person = { ...of(id).person, row: people.find((p) => p.id === id)! };
  };

  const added = (name: string, kind: Teaching["sources"][number]["kind"], more: Partial<Teaching["sources"][number]> = {}): Teaching["sources"][number] =>
    ({ id: `s-${++made}`, name, kind, pages: null, messages: null, at: null, ms: null, state: "reading", ...more });
  const rulesOf = (id: string): Rule[] => (of(id).person.rules ??= []);
  const saved = ({ text, op, kind }: { text: string; op?: RuleMeaning["op"]; kind?: RuleMeaning["kind"] }): RuleMeaning => ({ ...readSample(text), op: op ?? null, kind: kind ?? null });

  let oldNow: OldCalls = { ...oldOf(l), ...old };
  const source: SampleSource = {
    fail,
    ...(old && {
      oldCalls: () => ({
        look: () => answerAfter(() => structuredClone(oldNow)),
        read: () => answerAfter(() => {
          oldNow = { ...oldNow, price: { calls: 0, minutes: 0, usd: 0 }, offer: null, waiting: oldNow.offer?.calls ?? 0, asked: true };
          return { dearer: false, calls: structuredClone(oldNow) };
        }),
        stop: () => answerAfter(() => {
          const calls = oldNow.waiting;
          const price = { calls, minutes: 32 * calls, usd: Math.ceil((32 * calls * 40) / 60) / 100 };
          oldNow = { ...oldNow, waiting: 0, asked: false, price, offer: price };
          return structuredClone(oldNow);
        }),
        iAm: ({ callId }) => answerAfter(() => {
          oldNow = { ...oldNow, ask: oldNow.ask.filter((a) => a.callId !== callId) };
          return structuredClone(oldNow);
        }),
      }),
    }),
    list: () => answerAfter(() => ({
      people: [...people], loose: [...looseCalls],
      suggestion: looseCalls.some((c) => c.id === "loose-1") && people.some((p) => p.id === "ahmed") ? { personId: "ahmed", callIds: ["loose-1"], reason: "number" as const } : null,
    })),
    person: (id) => answerAfter(() => structuredClone(of(id).person)),
    teaching: (id) => answerAfter(() => ({ ...structuredClone(of(id).teaching), calls: [...looseCalls] })),
    add: (name, label) => answerAfter(() => {
      const id = `new-${++made}`;
      const row: PersonRow = { id, name, label, calls: 0, documents: 0, next: null, last: null, agreedLine: null, openLine: null, agreed: 0, open: 0, interview: label === "interview" ? { cv: false, stories: 0, ready: false } : null };
      people = [row, ...people];
      kept.set(id, blank(row));
      return id;
    }),
    rename: (id, name) => answerAfter(() => setRow(id, { name })),
    setLabel: (id, label) => answerAfter(() => setRow(id, { label })),
    setAuto: (id, on) => answerAfter(() => { of(id).person.auto = on; }),
    setWhere: (id, place) => answerAfter(() => {
      const kept = of(id);
      kept.person = { ...kept.person, where: place === null ? undefined : placeAt(place, l), where_guess: undefined };
    }),
    setForm: (id, name, form) => answerAfter(() => {
      const kept = of(id);
      kept.person = { ...kept.person, forms: kept.person.forms?.map((one) => (one.name === name ? { name, form } : one)) };
    }),
    file: (ids, personId) => answerAfter(() => {
      const moved = looseCalls.filter((c) => ids.includes(c.id));
      const before = looseCalls;
      const target = of(personId);
      const { sources } = target.teaching;
      target.teaching.sources = [...sources, ...moved.map((c) => added(c.title, "call", { at: c.at, ms: c.ms }))];
      looseCalls = looseCalls.filter((c) => !ids.includes(c.id));
      target.person.calls = [...moved.map((c) => ({ ...c, facts: 0 })), ...target.person.calls];
      setRow(personId, { calls: target.person.row.calls + moved.length });
      return () => answerAfter(() => {
        looseCalls = before;
        target.teaching.sources = sources;
        target.person.calls = target.person.calls.filter((c) => !ids.includes(c.id));
        setRow(personId, { calls: target.person.row.calls - moved.length });
      });
    }),
    addFiles: (id, files) => answerAfter(() => {
      const { person, teaching } = of(id);
      for (const file of files) {
        const name = typeof file === "string" ? file : file.name;
        teaching.sources.push(added(name, "document"));
        person.documents.unshift({ id: `d-${++made}`, name, pages: null, rows: null, addedAt: SAMPLE_NOW.toISOString(), usedIn: 0, state: "reading" });
      }
    }),
    addText: (id) => answerAfter(() => { of(id).teaching.sources.push(added((["Your text", "نصك", "آپ کا متن"] as const)[l], "text")); }),
    readRule: (_, text) => answerAfter(() => readSample(text)),
    addRule: (id, rule) => answerAfter(() => { rulesOf(id).push({ id: `r-${++made}`, text: rule.text, private: false, meaning: saved(rule) }); }),
    changeRule: (id, old, rule) => answerAfter(() => { const { person } = of(id); person.rules = rulesOf(id).map((r) => (r.id === old.id ? { ...r, text: rule.text, meaning: saved(rule) } : r)); }),
    deleteRule: (id, rule) => answerAfter(() => {
      const { person } = of(id);
      const before = rulesOf(id);
      person.rules = before.filter((r) => r.id !== rule.id);
      return () => answerAfter(() => { person.rules = before; });
    }),
    verdict: (id, factId, verdict) => answerAfter(() => {
      const { person, teaching } = of(id);
      teaching.toCheck = teaching.toCheck.filter((f) => f.id !== factId);
      person.twoWays = person.twoWays?.filter((t) => t.id !== factId);
      if (verdict.say === "not_important") person.topics = person.topics.filter((t) => t.id !== factId);
      if (verdict.say === "fixed") person.topics = person.topics.map((t): Topic => (t.id === factId ? { ...t, value: verdict.value, exact: verdict.value, state: "noted", quote: null, proofs: [{ kind: "user", opens: true, at: SAMPLE_NOW.toISOString(), ms: null, page: null, name: null }] } : t));
    }),
    choose: (id) => answerAfter(() => { of(id).teaching.choice = null; }),
    tryIt: (id, words) => answerAfter(() => (of(id), answer(words, l))),
    rateTry: (id, _, rating) => answerAfter(() => { if (!rating.good) of(id).teaching.sources.push(added(rating.text, "text")); }),
  };
  return source;
}
