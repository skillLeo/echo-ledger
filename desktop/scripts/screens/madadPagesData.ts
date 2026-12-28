// Sample data for the pictures of the pages before and after a call: the design's own words, not from any call.
import type { AfterData, BeforeData, CardSide, Person } from "../../src/madad/pages";
import type { WindowLang } from "../../src/madad/words";

type Pair = [string, string];
interface Words {
  me: string; them: string; initial: string; goal: string; checks: [string, string, string, string]; noSound: string; last: Pair; open: Pair; openAfter: Pair;
  steps: [Pair, Pair, Pair]; learned: [string, string, string][]; people: Pair[];
}

const W: Record<WindowLang, Words> = {
  en: {
    me: "K", them: "James", initial: "J", goal: "Agree on the first payment and the date", checks: ["Headset microphone", "Meet, Zoom, Teams, WhatsApp", "Arabic", "Auto. Last time: English"], noSound: "No sound from this microphone. Press here to pick another one.",
    last: ["Website: 5,000 SAR", "Call · Tue 1 Dec 2026 · minute 14:32"], open: ["Logo payment: “next week”, two times", "Calls · 8 Dec, 6:10 · 15 Dec, 3:44"], openAfter: ["Logo payment: “next week”, two times", "8 December and 15 December"],
    steps: [["Send the app price to James", "You promised it · minute 4:31"], ["Confirm VAT in writing", "You promised it · minute 7:34"], ["First payment of 50% from James", "James said today · minute 8:40"]],
    learned: [["First payment", "50% before the work starts", "James · minute 9:31"], ["Go live", "Thursday 14 January 2027", "Both said yes · minute 9:31"], ["James works from", "London time", "Heard in this call · minute 6:02"]],
    people: [["James · Harbor Foods", "Picked by itself from the meeting name"], ["Ahmed · Falcon Trading", "Supplier · last call yesterday"], ["Sara · Noor Clinic", "Client · 2 things still open"], ["Website team", "Developers · next meeting tomorrow"]],
  },
  ar: {
    me: "خ", them: "جيمس", initial: "ج", goal: "الاتفاق على الدفعة الأولى والموعد", checks: ["ميكروفون السماعة", "Meet وZoom وTeams وواتساب", "العربية", "تلقائي. آخر مرة: الإنجليزية"], noSound: "لا صوت من هذا الميكروفون. اضغط هنا لاختيار غيره.",
    last: ["الموقع: 5,000 ريال", "مكالمة · الثلاثاء 1 ديسمبر 2026 · الدقيقة 14:32"], open: ["دفعة الشعار: «الأسبوع القادم» مرتين", "مكالمتان · 8 ديسمبر، 6:10 · 15 ديسمبر، 3:44"], openAfter: ["دفعة الشعار: «الأسبوع القادم» مرتين", "8 ديسمبر و15 ديسمبر"],
    steps: [["أرسل سعر التطبيق إلى جيمس", "وعدت به · الدقيقة 4:31"], ["أكّد الضريبة كتابيًا", "وعدت به · الدقيقة 7:34"], ["الدفعة الأولى 50% من جيمس", "قال جيمس اليوم · الدقيقة 8:40"]],
    learned: [["الدفعة الأولى", "50% قبل بدء العمل", "جيمس · الدقيقة 9:31"], ["موعد الإطلاق", "الخميس 14 يناير 2027", "وافق الطرفان · الدقيقة 9:31"], ["يعمل جيمس", "بتوقيت لندن", "من هذه المكالمة · الدقيقة 6:02"]],
    people: [["جيمس · Harbor Foods", "اختير تلقائيًا من اسم الاجتماع"], ["أحمد · Falcon Trading", "مورّد · آخر مكالمة أمس"], ["سارة · Noor Clinic", "عميل · أمران ما زالا مفتوحين"], ["فريق الموقع", "مطوّرون · الاجتماع القادم غدًا"]],
  },
  ur: {
    me: "خ", them: "جیمز", initial: "ج", goal: "پہلی ادائیگی اور تاریخ طے کرنا", checks: ["ہیڈسیٹ مائیک", "Meet، Zoom، Teams، واٹس ایپ", "اردو", "خودکار۔ پچھلی بار: انگریزی"], noSound: "اس مائیک سے آواز نہیں آ رہی۔ دوسرا چننے کے لیے یہاں دبائیں۔",
    last: ["ویب سائٹ: 5,000 ریال", "کال · منگل 1 دسمبر 2026 · منٹ 14:32"], open: ["لوگو کی ادائیگی: دو بار «اگلے ہفتے»", "کالز · 8 دسمبر، 6:10 · 15 دسمبر، 3:44"], openAfter: ["لوگو کی ادائیگی: دو بار «اگلے ہفتے»", "8 دسمبر اور 15 دسمبر"],
    steps: [["جیمز کو ایپ کی قیمت بھیجیں", "آپ نے وعدہ کیا · منٹ 4:31"], ["VAT کی تحریری تصدیق کریں", "آپ نے وعدہ کیا · منٹ 7:34"], ["جیمز سے پہلی ادائیگی 50%", "جیمز نے آج کہا · منٹ 8:40"]],
    learned: [["پہلی ادائیگی", "کام سے پہلے 50%", "جیمز · منٹ 9:31"], ["لائیو ہونا", "جمعرات 14 جنوری 2027", "دونوں نے ہاں کہا · منٹ 9:31"], ["جیمز کا وقت", "لندن کا وقت", "اسی کال سے · منٹ 6:02"]],
    people: [["جیمز · Harbor Foods", "میٹنگ کے نام سے خود چنی گئی"], ["احمد · Falcon Trading", "سپلائر · آخری کال کل ہوئی"], ["سارہ · Noor Clinic", "کلائنٹ · 2 باتیں باقی ہیں"], ["ویب سائٹ ٹیم", "ڈویلپرز · اگلی میٹنگ کل"]],
  },
};

const SENTENCES: [string, string, string][] = [
  ["I use an assistant that records and translates this call. Is that okay?", "أستخدم مساعدًا يسجل هذه المكالمة ويترجمها. هل توافق؟", "میں ایک اسسٹنٹ استعمال کرتا ہوں جو کال ریکارڈ اور ترجمہ کرتا ہے۔ ٹھیک ہے؟"],
  ["How much would you like to pay first?", "كم تريد أن تدفع مقدمًا؟", "آپ پہلے کتنی ادائیگی کرنا چاہیں گے؟"],
  ["Which day should the website go live?", "في أي يوم تريد إطلاق الموقع؟", "ویب سائٹ کس دن لائیو ہونی چاہیے؟"],
];
const rows = (pairs: Pair[]) => pairs.map(([topic, value]) => ({ topic, value }));
const CARD: Record<"en" | "ar" | "ur", CardSide> = {
  en: { lang: "en", rows: rows([["Website", "5,000 SAR"], ["First payment", "50%"], ["Go live", "Thursday 14 January"], ["Mobile app", "Separate price"]]), yes: "James, 11:09 AM: “Yes, that’s right.”" },
  ar: { lang: "ar", rows: rows([["الموقع", "5,000 ريال"], ["الدفعة الأولى", "50%"], ["الإطلاق", "الخميس 14 يناير"], ["التطبيق", "سعر منفصل"]]), yes: "خالد، 11:09 ص: «صحيح؟»" },
  ur: { lang: "ur", rows: rows([["ویب سائٹ", "5,000 ریال"], ["پہلی ادائیگی", "50%"], ["لائیو", "جمعرات 14 جنوری"], ["ایپ", "الگ قیمت"]]), yes: "خالد، 11:09 AM: «ٹھیک ہے؟»" },
};
const HELLO = { ar: "مرحبًا جيمس. هذا ما اتفقنا عليه اليوم. افتح البطاقة واضغط «نعم، هذا صحيح».", ur: "ہیلو جیمز۔ یہ وہ باتیں ہیں جو آج طے ہوئیں۔ کارڈ کھول کر «ہاں، یہ درست ہے» دبا دیں۔" };

const PLACES: Record<WindowLang, [known: string, guess: string, ...found: string[]]> = {
  en: ["London", "London, United Kingdom", "Dubai, United Arab Emirates", "Karachi, Pakistan"], ar: ["لندن", "لندن، المملكة المتحدة", "دبي، الإمارات", "كراتشي، باكستان"], ur: ["لندن", "لندن، برطانیہ", "دبئی، متحدہ عرب امارات", "کراچی، پاکستان"],
};
export const places = (lang: WindowLang) => PLACES[lang].slice(1).map((name, n) => ({ id: ["london", "dubai", "karachi"][n], name }));

/** Two prices for one thing, and a yes nobody confirmed. */
const ASKED: Record<WindowLang, { topic: string; two: [Pair, Pair]; yes: [topic: string, text: string, from: string]; open: string }> = {
  en: { topic: "Website", two: [["5,000 SAR", "James · 1 Dec, minute 14:32"], ["4,500 SAR", "James · 15 Dec, minute 3:10"]], yes: ["First payment: James said yes. Is that right?", "50%", "James · 1 Dec, minute 9:31"], open: "First payment: 50%. James said yes. Right?" },
  ar: { topic: "الموقع", two: [["5,000 ريال", "جيمس · 1 ديسمبر، الدقيقة 14:32"], ["4,500 ريال", "جيمس · 15 ديسمبر، الدقيقة 3:10"]], yes: ["الدفعة الأولى: قال جيمس نعم. هل هذا صحيح؟", "50%", "جيمس · 1 ديسمبر، الدقيقة 9:31"], open: "الدفعة الأولى: 50%. قال جيمس نعم. صحيح؟" },
  ur: { topic: "ویب سائٹ", two: [["5,000 ریال", "جیمز · 1 دسمبر، منٹ 14:32"], ["4,500 ریال", "جیمز · 15 دسمبر، منٹ 3:10"]], yes: ["پہلی ادائیگی: جیمز نے ہاں کہا۔ کیا یہ درست ہے؟", "50%", "جیمز · 1 دسمبر، منٹ 9:31"], open: "پہلی ادائیگی: 50%۔ جیمز نے ہاں کہا۔ درست ہے؟" },
};

export type BeforeState = "ready" | "reading" | "nobody" | "no-sound" | "where" | "where-none" | "which" | "confirm" | "writing" | "no-sentences";
/** `state`: everything there · the file half read · nobody picked · a microphone without sound · asked where they are, with a guess and
 *  without one · asked which of two prices is right · asked whether a yes is right. */
export function before(lang: WindowLang, state: BeforeState): BeforeData {
  const w = W[lang];
  const kinds = ["my_voice", "their_voice", "my_language", "their_language"] as const;
  const mine = lang === "ur" ? 2 : 1;
  const half = state === "reading";
  const asked = ASKED[lang];
  const waits = state === "confirm" ? [{ id: "y1", topic: asked.yes[0], text: asked.yes[1], from: asked.yes[2] }] : [];
  return {
    me: { initial: w.me }, them: state === "nobody" ? null : { id: "f1", name: w.them, initial: w.initial }, where: state === "where" ? { state: "ask", guess: places(lang)[0] } : state === "where-none" ? { state: "ask" } : state === "ready" ? { state: "known", place: PLACES[lang][0], tz: "Europe/London" } : undefined, file: half ? { state: "reading", read: 3, of: 7 } : { state: "ready", read: 7, of: 7 },
    checks: kinds.map((kind, n) => (n === 0 && state === "no-sound" ? { kind, value: w.checks[n], state: "wrong", help: w.noSound } : { kind, value: w.checks[n], state: "ok" })),
    lastAgreed: { id: "a1", text: w.last[0], from: w.last[1] }, open: half ? [] : [...waits.map(({ id, from }) => ({ id, text: asked.open, from })), { id: "o1", text: w.open[0], from: w.open[1] }], confirm: waits,
    which: state === "which" ? [{ id: "website", topic: asked.topic, about: "price", options: asked.two.map(([text, from], n) => ({ id: `f${n}`, text, from })) }] : [],
    sentences: half ? null : state === "writing" ? "writing" : state === "no-sentences" ? [] : SENTENCES.map((s, n) => ({ id: `s${n}`, text: { lang: "en", text: s[0] }, meaning: { lang: lang === "ur" ? "ur" : "ar", text: s[mine] }, asksToRecord: n === 0 })),
  };
}
export const goal = (lang: WindowLang) => W[lang].goal;

/** `state`: everything there · still being read · points that not both sides said yes to · nothing at all · a call that was only read · one in a language that is not open. */
export function after(lang: WindowLang, state: "agreed" | "reading" | "said" | "nothing" | "kept-nothing" | "language"): AfterData {
  const w = W[lang];
  const second = lang === "ur" ? "ur" : "ar";
  const none = state === "nothing" || state === "reading" || state === "kept-nothing" || state === "language";
  const sides = [CARD.en, CARD[second]].map((side) => (state === "said" ? { ...side, yes: undefined } : side));
  return {
    them: { name: w.them }, reading: state === "reading", notReady: state === "language", keptNothing: state === "kept-nothing", steps: none ? [] : w.steps.map(([text, from], n) => ({ id: `t${n}`, text, from, done: false })), open: none && state !== "language" ? [] : [{ id: "o1", text: w.openAfter[0], from: w.openAfter[1] }],
    card: none ? { state: "none", sides: [] } : { state: state === "said" ? "said" : "agreed", sides },
    message: state === "agreed" ? { text: { lang: "en", text: "Hi James. This is what we agreed today. Please open it and tap “Yes, this is right”." }, meaning: { lang: second, text: HELLO[second] } } : null,
    learned: none ? [] : w.learned.map(([topic, text, from], n) => ({ id: `l${n}`, topic, text, from })),
  };
}

export const people = (lang: WindowLang): Person[] => W[lang].people.map(([name, about], n) => ({ id: `p${n}`, name, about, kind: n === 3 ? "team" : "person" }));
