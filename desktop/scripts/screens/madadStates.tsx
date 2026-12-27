// Every look of a caption line in the call window (flag md_window), for the pictures of MC-01.
//   madadStates.html?board=moments|looks|wave&lang=en|ar|ur&theme=dark|light&platform=macos|windows
// board=moments is design picture 04 (the four moments of the red line, English, Arabic and Urdu side by side).
// board=looks is every state of section 1 of the captions plan and the two marks, at the window's own sizes, in one
// language. board=wave is the red wave under the letters that reach deepest, at every caption size, in one language:
// madadShots measures there that the wave touches no letter. The lines are drawn by the window's own painter (src/madad/CaptionLine.tsx) and styles; the sample
// words are the design's (design/source Red-line and Main, table TURNS), not from any call.
import React from "react";
import ReactDOM from "react-dom/client";
import "../../src/styles.css";
import "../../src/madad/styles";
import "./madadStates.css";
import { CaptionLine, type PaintedLine, type Segment } from "../../src/madad/CaptionLine";
import type { WindowLang } from "../../src/madad/words";

const params = new URLSearchParams(location.search);
const theme = params.get("theme") === "light" ? "light" : "dark";
const board = (["looks", "wave"].includes(params.get("board") ?? "") ? params.get("board") : "moments") as "moments" | "looks" | "wave";
const lang = (["en", "ar", "ur"].includes(params.get("lang") ?? "") ? params.get("lang") : "ar") as WindowLang;
document.documentElement.dataset.theme = theme;
document.documentElement.style.colorScheme = theme;
document.documentElement.dataset.platform = params.get("platform") === "windows" ? "windows" : "macos";

/** "I can pay {r:fifteen} percent first." → segments; r = checking, a = ask, u = unsure, h = held, n = not checked,
 *  m = moving, w = different from the deal, g = agreed, k = hint, c = corrected. */
function seg(text: string): Segment[] {
  const out: Segment[] = [];
  const re = /\{([a-z]):([^}]*)\}/g;
  let at = 0;
  for (const m of text.matchAll(re)) {
    if ((m.index ?? 0) > at) out.push({ text: text.slice(at, m.index) });
    const k = m[1];
    const s: Segment = { text: m[2] };
    if (k === "r") s.look = "checking";
    if (k === "a") s.look = "ask";
    if (k === "u") s.look = "unsure";
    if (k === "h") s.look = "held";
    if (k === "n") s.look = "not_checked";
    if (k === "m") s.look = "moving";
    if (k === "w") s.mark = "diff";
    if (k === "g") s.mark = "agreed";
    if (k === "k") s.mark = "hint";
    if (k === "c") s.corrected = true;
    out.push(s);
    at = (m.index ?? 0) + m[0].length;
  }
  if (at < text.length) out.push({ text: text.slice(at) });
  return out;
}

const big = (l: string, text: string) => ({ lang: l, segments: seg(text) });

// Board 1: design picture 04, word for word (design/source/Red-line.dc.html).
const MOMENTS: { n: number; title: string; time: string; about: string; frame?: "doubt" | "agreed"; lines: Record<WindowLang, Omit<PaintedLine, "uiLang" | "side">> }[] = [
  {
    n: 1, title: "Heard", time: "under 1 second", about: "The words show at once.",
    lines: {
      en: { big: big("en", "I can pay fifteen {m:percent first.}") },
      ar: { big: big("ar", "الإيجار 7,000 {m:درهم في الشهر.}") },
      ur: { big: big("ur", "کل خرچہ 7,000 {m:روپے ہوگا۔}") },
    },
  },
  {
    n: 2, title: "Not sure", time: "1 to 6 seconds", about: "A red line, and up to 3 slower tries in the background.", frame: "doubt",
    lines: {
      en: { big: big("en", "I can pay {r:fifteen} percent first."), note: { kind: "listening" } },
      ar: { big: big("ar", "الإيجار {r:7,000} درهم في الشهر."), note: { kind: "listening" } },
      ur: { big: big("ur", "کل خرچہ {r:7,000} روپے ہوگا۔"), note: { kind: "listening" } },
    },
  },
  {
    n: 3, title: "Clear", time: "", about: "The red line goes away. A wrong word changes once.", frame: "agreed",
    lines: {
      en: { big: big("en", "I can pay fifteen percent first."), note: { kind: "clear" } },
      ar: { big: big("ar", "الإيجار 9,000 درهم في الشهر."), note: { kind: "clear", value: "9,000" } },
      ur: { big: big("ur", "کل خرچہ 60,000 روپے ہوگا۔"), note: { kind: "clear", value: "60,000" } },
    },
  },
  {
    n: 4, title: "Still not clear", time: "after try 3", about: "Both readings, and one short question to ask.", frame: "doubt",
    lines: {
      en: { big: big("en", "I can pay {a:15% or 50%?} first."), note: { kind: "ask", question: "“One-five or five-zero?”" } },
      ar: { big: big("ar", "الإيجار {a:7,000 أو 9,000؟} درهم."), note: { kind: "ask", question: "«سبعة أو تسعة؟»" } },
      ur: { big: big("ur", "کل خرچہ {a:7,000 یا 60,000؟} روپے ہوگا۔"), note: { kind: "ask", question: "”سات یا ساٹھ ہزار؟“" } },
    },
  },
];

function Moments() {
  return (
    <main className="mdb">
      <header className="mdb-head">
        <h1>The red line: Madad listens again by itself</h1>
        <p>Prices, dates, names and yes or no get a red line at once. Any other word is checked quietly first. You keep talking. Madad uses the word only when it is clear.</p>
      </header>
      <div className="mdb-moments">
        {MOMENTS.map((m) => (
          <section key={m.n} className={`mdb-moment${m.frame ? ` mdb-moment--${m.frame}` : ""}`}>
            <div className="mdb-moment-head">
              <span className="mdb-num" aria-hidden="true">{m.n}</span>
              <h2>{m.title}</h2>
              <span>{m.time}</span>
            </div>
            <p>{m.about}</p>
            {(["en", "ar", "ur"] as WindowLang[]).map((l) => (
              <div key={l} className="mdb-box mdw" lang={l} dir={l === "en" ? "ltr" : "rtl"}>
                <CaptionLine line={{ side: "them", uiLang: l, ...m.lines[l] }} />
              </div>
            ))}
          </section>
        ))}
      </div>
      <footer className="mdb-legend mdw">
        <span><span className="mdw-line"><span className="mdw-w" data-look="moving">words</span></span><span>Still listening</span></span>
        <span><span className="mdw-line"><span className="mdw-w">words</span></span><span>Settled. It will not jump</span></span>
        <span><span className="mdw-line"><span className="mdw-w" data-look="checking">words</span></span><span>Not sure</span></span>
        <span><span className="mdw-line"><span className="mdw-w" data-mark="diff">words</span></span><span>Different from the file</span></span>
        <span><span className="mdw-line"><CaptionWord /></span><span>Both agreed</span></span>
      </footer>
    </main>
  );
}

/** The legend's green word with its double tick, drawn as in a caption. */
function CaptionWord() {
  return (
    <span className="mdw-w" data-mark="agreed">
      <svg className="mdw-tick" viewBox="0 0 24 24" aria-hidden="true"><path d="M2.500 12.500 7 17l8.500-8.500M12.500 16l1 1L22 8.500" /></svg>
      words
    </span>
  );
}

// Board 2: the design's sample call (Main.dc.html, table TURNS). For an Arabic or Urdu reader the other side speaks
// English; for an English reader it speaks Arabic. A mark stays on an older line as long as the core sends it.
type Pair = Record<WindowLang, string>;
const T = {
  money: { en: "Perfect. Then let’s talk about the money.", ar: "ممتاز. لنتحدث إذن عن المبلغ.", ur: "بہترین۔ تو اب پیسوں کی بات کر لیتے ہیں۔" },
  team: { en: "It looks very good. My team likes it.", ar: "يبدو رائعًا. وقد أعجب فريقي.", ur: "بہت اچھا لگ رہا ہے۔ میری ٹیم کو بھی پسند آیا۔" },
  photos: { en: "We will add the new photos this week.", ar: "سنضيف الصور الجديدة هذا الأسبوع.", ur: "ہم نئی تصویریں اسی ہفتے لگا دیں گے۔" },
};
const LOOKS: { title: string; state: string; why: string; them: Pair; small?: Partial<Pair>; note?: Record<WindowLang, PaintedLine["note"]> }[] = [
  {
    title: "First words", state: "moving, no translation yet", why: "Both rows have their place from the first word: the translation fills in and nothing moves.",
    them: { en: "", ar: "", ur: "" },
    small: { en: "إذن {m:أربعة آلاف}", ar: "So it’s {m:four thousand}", ur: "So it’s {m:four thousand}" },
  },
  {
    title: "Moving", state: "moving", why: "The last words are grey: they may still change.",
    them: { en: "So it’s four thousand for everything, the website {m:and the app, right?}", ar: "إذن 4,000 ريال لكل شيء، الموقع {m:والتطبيق، صحيح؟}", ur: "تو سب کچھ 4,000 ریال میں، ویب سائٹ اور ایپ دونوں، {m:ٹھیک ہے نا؟}" },
  },
  {
    title: "Held", state: "held", why: "A price waits for the second ear: grey a little longer.",
    them: { en: "So it’s {h:four thousand} for everything, the website and the app, right?", ar: "إذن {h:4,000} ريال لكل شيء، الموقع والتطبيق، صحيح؟", ur: "تو سب کچھ {h:4,000} ریال میں، ویب سائٹ اور ایپ دونوں، ٹھیک ہے نا؟" },
  },
  {
    title: "Clear", state: "clear", why: "White and still.",
    them: { en: "Ah yes, you’re right. Five thousand.", ar: "نعم، معك حق. 5,000.", ur: "جی ہاں، آپ ٹھیک کہہ رہے ہیں۔ 5,000۔" },
  },
  {
    title: "Not sure", state: "checking", why: "Red and wavy while Madad listens again.",
    them: { en: "I can pay {r:fifteen} percent first.", ar: "أستطيع دفع {r:15%} أولًا.", ur: "میں پہلے {r:15%} دے سکتا ہوں۔" },
    note: { en: { kind: "listening" }, ar: { kind: "listening" }, ur: { kind: "listening" } },
  },
  {
    title: "Clear, no change", state: "clear after checking", why: "The red goes away; “Clear” for 1.5 s.",
    them: { en: "I can pay fifteen percent first.", ar: "أستطيع دفع 15% أولًا.", ur: "میں پہلے 15% دے سکتا ہوں۔" },
    note: { en: { kind: "clear" }, ar: { kind: "clear" }, ur: { kind: "clear" } },
  },
  {
    title: "Clear, changed once", state: "fact.clear, changed", why: "The word changes once, softly, and never again.",
    them: { en: "I can pay {c:fifty} percent first.", ar: "أستطيع دفع {c:50%} أولًا.", ur: "میں پہلے {c:50%} دے سکتا ہوں۔" },
    note: { en: { kind: "clear", value: "50%" }, ar: { kind: "clear", value: "50%" }, ur: { kind: "clear", value: "50%" } },
  },
  {
    title: "Ask", state: "ask", why: "Both readings stay, with one short question.",
    // The design has this moment as three separate sentences; each reader gets the pair that belongs together.
    them: { en: "The rent is {a:7,000 or 9,000?} dirhams.", ar: "الإيجار {a:7,000 أو 9,000؟} درهم.", ur: "کل خرچہ {a:7,000 یا 60,000؟} روپے ہوگا۔" },
    small: { en: "الإيجار {a:7,000 أو 9,000؟} درهم.", ar: "The rent is {a:7,000 or 9,000?} dirhams.", ur: "The total is {a:7,000 or 60,000?} rupees." },
    note: { en: { kind: "ask", question: "“Seven or nine?”" }, ar: { kind: "ask", question: "«سبعة أو تسعة؟»" }, ur: { kind: "ask", question: "”سات یا ساٹھ ہزار؟“" } },
  },
  {
    title: "Unsure", state: "unsure", why: "An ordinary word that stayed open. Its words show when you point at it.",
    them: { en: "It looks very good. My {u:team} likes it.", ar: "يبدو رائعًا. وقد أعجب {u:فريقي}.", ur: "بہت اچھا لگ رہا ہے۔ میری {u:ٹیم} کو بھی پسند آیا۔" },
    note: { en: { kind: "notHeard" }, ar: { kind: "notHeard" }, ur: { kind: "notHeard" } },
  },
  {
    title: "Not checked", state: "not_checked", why: "Only one engine heard a price that sounds like another one: grey, and it says so.",
    them: { en: "I can pay {n:fifteen} percent first.", ar: "أستطيع دفع {n:15%} أولًا.", ur: "میں پہلے {n:15%} دے سکتا ہوں۔" },
    note: { en: { kind: "notChecked" }, ar: { kind: "notChecked" }, ur: { kind: "notChecked" } },
  },
  {
    title: "Translation may be wrong", state: "translation.doubt", why: "The words are clear, the translation says another number: red, with what was said beside it.",
    them: { en: "I can pay {u:15%} first.", ar: "أستطيع دفع {u:15%} أولًا.", ur: "میں پہلے {u:15%} دے سکتا ہوں۔" },
    small: { en: "أستطيع دفع 50% أولًا.", ar: "I can pay fifty percent first.", ur: "I can pay fifty percent first." },
    note: { en: { kind: "translation", value: "50%" }, ar: { kind: "translation", value: "fifty percent" }, ur: { kind: "translation", value: "fifty percent" } },
  },
  {
    title: "Different from the deal", state: "mark: diff", why: "Heard well, but not what was agreed: amber, one straight line.",
    them: { en: "So it’s {w:four thousand} for everything, the website and the app, right?", ar: "إذن {w:4,000} ريال لكل شيء، الموقع والتطبيق، صحيح؟", ur: "تو سب کچھ {w:4,000} ریال میں، ویب سائٹ اور ایپ دونوں، ٹھیک ہے نا؟" },
  },
  {
    title: "A hint", state: "mark: hint", why: "Words the other side may not know: teal, one thin straight line.",
    them: { en: "Let’s talk again today {k:after Maghrib}.", ar: "ونتكلم اليوم مرة ثانية {k:بعد المغرب}.", ur: "آج {k:مغرب کے بعد} دوبارہ بات کرتے ہیں۔" },
    small: { ar: "Let’s talk again today {k:after Maghrib}.", en: "ونتكلم اليوم مرة ثانية {k:بعد المغرب}.", ur: "Let’s talk again today {k:after Maghrib}." },
  },
  {
    title: "Both agreed", state: "mark: agreed", why: "Both said yes: green with a double tick.",
    them: { en: "Sorry, yes. {g:Fifty.}", ar: "عفوًا، نعم. {g:50%}.", ur: "معاف کیجیے، جی ہاں۔ {g:50%}۔" },
  },
];

/** Their words, in the language the other side speaks to this reader. */
const theirLang = (reader: WindowLang): string => (reader === "en" ? "ar" : "en");
function themLine(look: (typeof LOOKS)[number]): PaintedLine {
  const other = theirLang(lang);
  // The original row: the same sentence in the other side's language, with the same marks (small sizes).
  const small = look.small?.[lang] ?? (other === "en" ? look.them.en : look.them.ar);
  return { side: "them", uiLang: lang, small: big(other, small), big: big(lang, look.them[lang]), note: look.note?.[lang] };
}

function Looks() {
  const other = theirLang(lang);
  const older: PaintedLine[] = [
    { side: "them", old: true, uiLang: lang, small: big(other, T.team[other as WindowLang]), big: big(lang, T.team[lang]) },
    { side: "them", old: true, uiLang: lang, small: big(other, T.money[other as WindowLang]), big: big(lang, T.money[lang]) },
  ];
  const mine: PaintedLine[] = [
    { side: "me", old: true, uiLang: lang, big: big(lang, T.photos[lang]), small: big(other, T.photos[other as WindowLang]) },
    {
      side: "me", uiLang: lang, hearsName: "James",
      big: big(lang, { en: "Thursday 14 January is better for us. Let’s talk again today {k:after 5:20 PM in Riyadh}.", ar: "الخميس 14 يناير أنسب لنا. ونتكلم اليوم مرة ثانية {k:بعد المغرب}.", ur: "ہمارے لیے جمعرات 14 جنوری بہتر ہے۔ آج {k:مغرب کے بعد} دوبارہ بات کرتے ہیں۔" }[lang]),
      small: big(other, other === "en" ? "Thursday 14 January is better for us. Let’s talk again today after 5:20 PM in Riyadh, 2:20 PM in London." : "الخميس 14 يناير أنسب لنا. ونتكلم اليوم مرة ثانية بعد المغرب."),
    },
  ];
  return (
    <main className="mdb">
      <header className="mdb-head">
        <h1>Every look of a caption line, at the window’s sizes</h1>
        <p>{lang === "en" ? "English captions; the other side speaks Arabic." : lang === "ar" ? "Arabic captions; the other side speaks English." : "Urdu captions; the other side speaks English."} Their newest line is 30 px ({lang === "ur" ? "26 px in Urdu" : "Urdu 26 px"}), older lines 18 px, your own 72%.</p>
      </header>
      <div className="mdb-looks" dir={lang === "en" ? "ltr" : "rtl"}>
        {LOOKS.map((look) => (
          <section key={look.title} className="mdb-look" dir="ltr">
            <div>
              <h2>{look.title}</h2>
              <code>{look.state}</code>
              <p className="mdb-why">{look.why}</p>
            </div>
            <div className="mdw">
              <CaptionLine line={themLine(look)} />
            </div>
          </section>
        ))}
        <section className="mdb-look mdb-look--wide" dir="ltr">
          <div>
            <h2>Older lines and yours</h2>
            <code>old · me</code>
            <p className="mdb-why">Older lines 18 px at 78%. Your words big on top, what they hear below, with a hint in teal.</p>
          </div>
          <div className="mdw" dir={lang === "en" ? "ltr" : "rtl"}>
            <section>
              <p className="mdb-side">Them</p>
              <div className="mdw-lines">
                {older.map((l, i) => <CaptionLine key={i} line={l} />)}
              </div>
            </section>
            <section>
              <p className="mdb-side">You</p>
              <div className="mdw-lines mdw-lines--me">
                {mine.map((l, i) => <CaptionLine key={i} line={l} />)}
              </div>
            </section>
          </div>
        </section>
      </div>
    </main>
  );
}

// Board 3: the red wave at every size a caption can have: the newest line from the smallest pick (22) to the largest (44)
// and the largest of "Only the last line" (44 + 14), yours at 72% of it, older lines and the small rows. Every word in
// doubt ends in a letter that reaches deep (ي in Arabic, م in Urdu) or has dots or a hook under it, and one is a number; the
// words of the second row are tall ones, so the wave is also seen against what stands under it.
const WAVE_SIZES = [22, 26, 30, 36, 44, 58];
const DEEP: Record<WindowLang, { worn: string; tall: string; small: string; hears: string }> = {
  ar: { worn: "{u:فريقي} {r:شيء} {u:شخصي} {u:على} {r:المبلغ} {u:صحيح} {u:7,000}", tall: "كل الإيجار لا كما قال أحمد الآن", small: "My team, a thing, personal, on the amount, right, 7,000", hears: "James" },
  ur: { worn: "{u:ٹیم} {r:کام} {u:پیچھے} {r:لڑکی} {u:چاہیے} {u:7,000}", tall: "کل کا خرچہ ٹھیک لگا تھا اور", small: "Team, work, behind, girl, wanted, 7,000", hears: "James" },
  en: { worn: "{u:pay} {r:fifty} {u:agency} {r:(page)} {u:7,000}", tall: "But the rent had to be lower", small: "My team, a thing, right, 7,000", hears: "James" },
};

function Wave() {
  const l = lang;
  const { worn, tall, small, hears } = DEEP[l];
  const en = { lang: "en", segments: seg(small) };
  const two = big(l, `${worn}\n${tall}`);
  const listening = { kind: "listening" } as const;
  const rows: { name: string; size?: number; line: PaintedLine }[] = [
    ...WAVE_SIZES.flatMap((size) => [
      { name: `them ${size}`, size, line: { side: "them", uiLang: l, small: en, big: big(l, worn), note: listening } as PaintedLine },
      { name: `them ${size}, two rows`, size, line: { side: "them", uiLang: l, small: en, big: two } as PaintedLine },
      { name: `me ${size}`, size, line: { side: "me", uiLang: l, hearsName: hears, small: en, big: big(l, worn), note: listening } as PaintedLine },
    ]),
    { name: "them older", line: { side: "them", old: true, uiLang: l, small: en, big: two } },
    { name: "me older", line: { side: "me", old: true, uiLang: l, small: en, big: big(l, worn) } },
    { name: "small row", line: { side: "them", uiLang: l, small: big(l, worn), big: big(l, tall) } },
    { name: "small row, two rows", line: { side: "them", uiLang: l, small: two, big: big(l, tall) } },
    { name: "small row older", line: { side: "them", old: true, uiLang: l, small: big(l, worn), big: big(l, tall) } },
  ];
  return (
    <main className="mdb">
      <header className="mdb-head">
        <h1>The red wave under the deepest letters, at every caption size</h1>
        <p>It touches no letter of its own words and not the small note under them. Where a second row follows, tall letters of that row can reach into it.</p>
      </header>
      <div className="mdb-waves" dir={l === "en" ? "ltr" : "rtl"}>
        {rows.map(({ name, size, line }) => (
          <section key={name} className="mdb-wave" data-wave={name} data-wide={(size ?? 0) > 30 || undefined}>
            <code dir="ltr">{name}</code>
            <div className="mdw" style={size ? ({ "--mdw-size": `${size}px` } as React.CSSProperties) : undefined}>
              <CaptionLine line={line} />
            </div>
          </section>
        ))}
      </div>
    </main>
  );
}

const Board = { moments: Moments, looks: Looks, wave: Wave }[board];
ReactDOM.createRoot(document.getElementById("root")!).render(<React.StrictMode><Board /></React.StrictMode>);
