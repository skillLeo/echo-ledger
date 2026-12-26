// Sample data for the pictures of the side panel: what no message of a call brings yet (how many of each there are, the open points, the
// lines of an old call around a quote, how loud a sound is) and the user's own questions. The design's own words, not from any call.
import type { Proof, Say } from "../../src/madad/store/events";
import type { Around, FileCounts, Question } from "../../src/madad/side";
import { factsFrom } from "../../src/madad/pages";
import type { WindowLang } from "../../src/madad/words";

export const levels = [30, 52, 78, 44, 90, 66, 38, 84, 58, 96, 62, 34, 72, 48, 80, 54, 28, 64, 40, 74, 50, 36, 68, 44, 60, 32, 56, 42, 70, 30].map((level) => level / 100);

const NAME: Record<WindowLang, string> = { en: "James · Harbor Foods", ar: "جيمس · Harbor Foods", ur: "جیمز · Harbor Foods" };
/** What the server says about the file of the call, through the window's own reading of it. How many rules there are it does not say yet. */
export function file(lang: WindowLang) {
  const facts = factsFrom({
    file: { id: "p_james", name: NAME[lang], kind: "client" }, where: null, where_guess: null, where_ask: false, read: { done: 10, of: 10 }, counts: { calls: 7, voice_notes: 0, documents: 3 },
    last_agreed: { id: "k1", topic: { id: "t-website", names: { en: "Website", ar: "الموقع", ur: "ویب سائٹ" } }, by: "them", value: { kind: "amount", value: 5000, unit: "SAR" }, proof: [PROOFS.call] },
    open: [
      { what: "offer", id: "k2", topic: { id: "t-app", names: { en: "Mobile app", ar: "التطبيق", ur: "موبائل ایپ" } }, value: { kind: "text", value: { en: "Separate price", ar: "سعر منفصل", ur: "الگ قیمت" }[lang] }, proof: [PROOFS.document] },
      { what: "promise", id: "k3", topic: { id: "t-logo", names: { en: "Logo payment", ar: "دفعة الشعار", ur: "لوگو کی ادائیگی" } }, by: "them", times: 2, proof: [PROOFS.call] },
    ],
  }, lang);
  return { name: NAME[lang], about: facts.about, facts: facts.facts, counts: { ...facts.counts, rules: 2 } satisfies FileCounts };
}

/** One of each kind of the contract. */
export const PROOFS = {
  call: { kind: "call", recording_id: "r_1dec", start_ms: 872_000, end_ms: 878_000, said_by: "them", quote: "Five thousand for the website is fine.", quote_lang: "en", at: "2026-12-01T15:12:00+03:00", playable: true },
  voice_note: { kind: "voice_note", recording_id: "r_9dec", start_ms: 4_000, end_ms: 11_000, said_by: "me", quote: "أرسل لك الصور الجديدة يوم الأحد إن شاء الله.", quote_lang: "ar", at: "2026-12-09T18:40:00+03:00", playable: false },
  document: { kind: "document", file_id: "f_q2", name: "Quotation-v2.pdf", page: 2, quote: "Mobile app: separate price.", quote_lang: "en", at: "2026-11-28T10:00:00+03:00" },
  calendar: { kind: "calendar", country: "SA", date: "2027-02-22", names: { en: "Founding Day", ar: "يوم التأسيس", ur: "یومِ تاسیس" }, source: "Ministry of Human Resources" },
  web: { kind: "web", url: "https://zatca.gov.sa/en/vat", title: "VAT guide, Article 33", quote: "The standard rate is 15%. Services to a customer outside the GCC can be zero-rated.", checked_at: "2026-12-25T11:09:41+03:00" },
  user: { kind: "user", text: "I heard their yes", at: "2026-12-25T11:11:52+03:00", said_by: "them" },
  rule: { kind: "rule", rule_id: "rule-1", text: "Never under 4,500 riyals" },
} satisfies Record<string, Proof>;
export type Opened = keyof typeof PROOFS | "this_call";

export const around: Around = {
  before: { said_by: "me", start_ms: 860_000, text: "So the website is five thousand riyals. Is that okay?", lang: "en" },
  after: { said_by: "them", start_ms: 881_000, text: "The app we can price later.", lang: "en" },
};

const say = (id: string, sources: Proof[], rest: object) => ({ id, purpose: "answer", why: { line_id: "them-1" }, sources, ...rest }) as Say;
const ASKED: Record<WindowLang, [logo: string, paid: string, vat: string, late: string]> = {
  en: ["When will James pay for the logo?", "James said “next week” two times. It is still not paid.", "Does James pay Saudi VAT?", "What did we say about late payment?"],
  ar: ["متى سيدفع جيمس مقابل الشعار؟", "قال «الأسبوع القادم» مرتين، ولم يدفع حتى الآن.", "هل يدفع جيمس ضريبة القيمة المضافة السعودية؟", "ماذا قلنا عن التأخر في الدفع؟"],
  ur: ["جیمز لوگو کے پیسے کب دیں گے؟", "انہوں نے دو بار «اگلے ہفتے» کہا۔ ادائیگی ابھی باقی ہے۔", "کیا جیمز سعودی VAT دیں گے؟", "دیر سے ادائیگی کے بارے میں کیا طے ہوا تھا؟"],
};
const MEANS: Record<WindowLang, string> = { en: "In Saudi Arabia VAT is 15%. For a customer outside the Gulf it can be 0%.", ar: "الضريبة في السعودية 15%، وقد تكون 0% لعميل خارج الخليج.", ur: "سعودی عرب میں VAT 15% ہے۔ خلیج سے باہر کے گاہک کے لیے 0% ہو سکتا ہے۔" };
const next = (at: string, start_ms: number): Proof => ({ kind: "call", recording_id: at, start_ms, end_ms: start_ms + 3000, said_by: "them", quote: "Next week, I promise.", quote_lang: "en", at, playable: true });

export function questions(lang: WindowLang): Question[] {
  const [logo, paid, vat, late] = ASKED[lang];
  return [
    { id: "q1", text: logo, state: "answered", say: say("a1", [next("2026-12-08T11:00:00+03:00", 370_000), next("2026-12-15T11:00:00+03:00", 224_000)], { note: { lang, text: paid } }) },
    { id: "q2", text: vat, state: "answered", say: say("a2", [PROOFS.web], { lang: "en", text: MEANS.en, meaning: { lang, text: MEANS[lang] } }) },
    { id: "q3", text: late, state: "unsure" },
    { id: "q4", text: logo, state: "looking" },
  ];
}

/** One plain answer, and one that leans on a rule: only a private window has the second, and its question. */
export const leaning = (lang: WindowLang): Question[] => [
  questions(lang)[1],
  { id: "q5", text: LEAST[lang], state: "answered", say: say("a5", [PROOFS.rule], { note: { lang, text: STAY[lang] } }) },
];
const LEAST: Record<WindowLang, string> = { en: "Is 4,500 too low for the website?", ar: "هل 4,500 أقل من اللازم للموقع؟", ur: "کیا ویب سائٹ کے لیے 4,500 بہت کم ہے؟" };
const STAY: Record<WindowLang, string> = { en: "Yes. Stay above it.", ar: "نعم. ابقَ فوق ذلك.", ur: "جی ہاں۔ اس سے اوپر رہیں۔" };
