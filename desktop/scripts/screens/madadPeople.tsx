// People & projects (flag md_people) on the design's invented people, for the pictures of MC-10 and for trying it by hand.
//   madadPeople.html?page=list|person|teach|first&tab=facts|calls|documents|rules&lang=en|ar|ur&theme=dark|light
//     &platform=macos|windows&state=loading|failed|offline
//     &only=calls (there are calls, and nobody yet) &only=server (what the server cannot do yet is missing, as in the app)
//     &only=try (as in the app, where a sentence can be tried: 4,000 a card, 4,200 a rule, 1 January a day off, "later" nobody could look)
//     &old=price|part|little|dearer|going|held|failed|again (earlier calls nobody read: the offer, credits for some or for none, a price that rose,
//      half read, waiting for credits, some that could not be read, one that is read again for a price when a voice is named)
//     &two=dates|prices (two engines heard one statement differently: both readings, and which one is right)
//     &paper=page|failed|offline (what "Open" beside a paper shows: its page, or why there is none)
// The side bar is only the app's place around the page: nothing in it does anything here.
import React from "react";
import ReactDOM from "react-dom/client";
import "../../src/styles.css";
import conf from "../../src-tauri/tauri.conf.json";
import { applyTitlebar, titlebarMode } from "../../src/lib/titlebar";
import { setLanguage } from "../../src/i18n";
import { Icons, NavItem, Sidebar } from "../../src/v2/components";
import { People, type PeopleView } from "../../src/v2/people/People";
import type { PersonTab } from "../../src/v2/people/PersonPage";
import { SAMPLE_NOW, sampleSource } from "../../src/v2/people/sample";
import { PeopleError } from "../../src/v2/people/data";
import type { OldCalls } from "../../src/v2/people/useOldCalls";
import { triedFrom, type Tried } from "../../src/v2/people/tried";
import { wordsOf, type PeopleLang } from "../../src/v2/people/words";

const params = new URLSearchParams(location.search);
const one = <T extends string>(name: string, all: readonly T[], dflt: T): T => (all as readonly string[]).includes(params.get(name) ?? "") ? (params.get(name) as T) : dflt;
const lang = one<PeopleLang>("lang", ["en", "ar", "ur"], "en");
const theme = one("theme", ["dark", "light"], "dark");
const platform = one("platform", ["macos", "windows"], "macos");
const page = one("page", ["list", "person", "teach", "first"], "list");
const tab = one<PersonTab>("tab", ["facts", "calls", "documents", "rules"], "facts");
const state = one("state", ["ready", "loading", "failed", "offline"], "ready");
const old = one("old", ["none", "price", "part", "little", "dearer", "going", "held", "failed", "again"], "none");
const NONE = { calls: 0, minutes: 0, usd: 0 };
const OLD = {
  none: null, price: {}, dearer: {}, going: { price: NONE, offer: null, done: 5, waiting: 7, asked: true }, held: { price: NONE, offer: null, done: 5, waiting: 7, asked: true, waitsFor: "credits" },
  part: { offer: { calls: 8, minutes: 250, usd: 1.67 }, creditsLeft: 1.7, leftOut: 2 }, little: { offer: null, creditsLeft: 0.04 },
  again: { price: NONE, offer: null, done: 12 },
  failed: { price: { calls: 1, minutes: 31, usd: 0.21 }, offer: { calls: 1, minutes: 31, usd: 0.21 }, done: 9, ask: [], failed: [{ why: "refused", calls: 2 }, { why: "try_again", calls: 1 }] },
} satisfies Record<string, Partial<OldCalls> | null>;
const root = document.documentElement;
root.dataset.theme = theme;
root.style.colorScheme = theme;
root.dataset.platform = platform;
applyTitlebar(titlebarMode(platform, false));
if (platform === "macos") {
  const { x, y } = conf.app.windows[0].trafficLightPosition;
  const strip = document.createElement("div");
  strip.style.cssText = `position: fixed; left: ${x + 1}px; top: ${y - 4}px; z-index: 2147483647; pointer-events: none; display: flex; gap: 8px; direction: ltr;`;
  for (const colour of ["#ff5f57", "#febc2e", "#28c840"]) {
    const light = document.createElement("span");
    light.style.cssText = `width: 12px; height: 12px; border-radius: 50%; background: ${colour};`;
    strip.append(light);
  }
  document.body.append(strip);
}

const NAV: Record<PeopleLang, string[]> = {
  en: ["Record", "Library", "", "Live captions", "Assistant", "Ask", "Activity"],
  ar: ["تسجيل", "المكتبة", "", "الترجمة المباشرة", "المساعد", "اسأل", "النشاط"],
  ur: ["ریکارڈ", "لائبریری", "", "لائیو کیپشنز", "اسسٹنٹ", "پوچھیں", "سرگرمی"],
};
const ICONS = [Icons.RecordIcon, Icons.LibraryIcon, Icons.UsersIcon, Icons.CaptionsIcon, Icons.HeadsetIcon, Icons.AskIcon, Icons.BellIcon];
const source = sampleSource(lang, { empty: page === "first", wait: state === "loading", fail: state === "failed" || state === "offline" ? state : null, old: OLD[old] });
if (old === "dearer" && source.oldCalls) {
  const way = source.oldCalls("james");
  source.oldCalls = () => ({ ...way, read: async () => ({ dearer: true, calls: { ...(await way.look())!, price: { calls: 13, minutes: 420, usd: 2.8 }, offer: { calls: 13, minutes: 420, usd: 2.8 } } }) });
}
// The call that asks "Which one is you?" was read already: the answer reads it once more, for a price.
if (old === "again" && source.oldCalls) {
  const way = source.oldCalls("james");
  source.oldCalls = () => ({ ...way, look: async () => { const calls = (await way.look())!; return { ...calls, ask: calls.ask.map((one) => ({ ...one, usd: 0.2 })) }; } });
}
const only = one("only", ["all", "calls", "server", "try"], "all");
if (only === "calls") {
  const all = await source.list();
  source.list = async () => ({ people: [], loose: all.loose, suggestion: null });
}
if (only === "server") {
  delete source.tryIt;
  delete source.addText;
}
if (only === "try") {
  const { person, teaching } = source;
  source.person = async (id) => ({ ...(await person(id)), tries: [] });
  source.teaching = async (id) => ({ ...(await teaching(id)), examples: [] });
  // Cards as the relay sends them.
  const sar = (value: number) => ({ kind: "amount" as const, value, unit: "SAR" });
  const card = { id: "card-them-1-1", why: { line_id: "them-1" }, since_ms: 0, level: "amber" as const };
  const call = { kind: "call" as const, recording_id: "rec-12-1", at: "2026-12-01T15:12:00+03:00", playable: true, start_ms: 872_000, end_ms: 875_000, said_by: "them" as const, quote: "Five thousand for the website is fine.", quote_lang: "en" };
  const changed = { ...card, check: 1 as const, title_key: "check.price_changed" as const, proof: [call], vars: { agreed: sar(5000), now: sar(4000), difference: sar(1000) } };
  const cards: [string, Tried][] = [
    ["4,000", { answer: "card", card: changed }],
    // The same for a person of our trial, and for one who has this kind of card not yet.
    ["4,001", { answer: "card", card: { ...changed, trial: true } }],
    ["4,002", { answer: "off", card: null }],
    ["4,200", { answer: "card", card: { ...card, check: 6, title_key: "check.your_rule", proof: [{ kind: "rule", rule_id: "1", text: "Do not go below 4,500 SAR." }], vars: { op: "at_least", limit: sar(4500), now: sar(4200) } } }],
    ["1", { answer: "card", card: { ...card, check: 4, title_key: "check.day_off", proof: [{ kind: "calendar", country: "SA", date: "2027-01-01", source: "Calendar" }], vars: { date: "2027-01-01", country: "SA", reason: "weekend", better: "2027-01-03" } } }],
  ];
  source.tryIt = async (_, said) => {
    if (said.includes("later")) throw new PeopleError("not_checked");
    return triedFrom(cards.find(([words]) => said.includes(words))?.[1] ?? { answer: "quiet", card: null }, { name: "James", rules: ["1"] }, wordsOf(lang));
  };
}
const two = one("two", ["none", "dates", "prices"], "none");
if (two !== "none") {
  const { person, verdict } = source;
  const reading = (value: string, text: string) => ({ value, quote: { text: `“${text}”`, lang } });
  const readings = {
    dates: {
      en: [reading("by Monday 21 December", "I will pay for the logo by 21 December."), reading("by Friday 25 December", "I will pay for the logo by 25 December.")],
      ar: [reading("الموعد: الإثنين 21 ديسمبر", "سأدفع ثمن الشعار يوم 21 ديسمبر."), reading("الموعد: الجمعة 25 ديسمبر", "سأدفع ثمن الشعار يوم 25 ديسمبر.")],
      ur: [reading("پیر 21 دسمبر تک", "میں لوگو کی رقم 21 دسمبر تک دے دوں گا۔"), reading("جمعہ 25 دسمبر تک", "میں لوگو کی رقم 25 دسمبر تک دے دوں گا۔")],
    },
    prices: {
      en: [reading("5,000 SAR", "The website is 5,000 riyals."), reading("9,000 SAR", "The website is 9,000 riyals.")],
      ar: [reading("5,000 ريال", "الموقع 5000 ريال."), reading("9,000 ريال", "الموقع 9000 ريال.")],
      ur: [reading("5,000 ریال", "ویب سائٹ 5000 ریال کی ہے۔"), reading("9,000 ریال", "ویب سائٹ 9000 ریال کی ہے۔")],
    },
  }[two][lang];
  let taken: "first" | "second" | "neither" | null = null;
  source.person = async (id) => {
    const answer = await person(id);
    const at = answer.topics.find((t) => t.id === (two === "prices" ? "price" : "logo")) ?? answer.topics[0];
    const [first, second] = readings;
    if (taken === null) return { ...answer, twoWays: [{ id: "two", name: at.name, at: at.id, asks: two, first, second, yes: null, proofs: at.proofs.slice(0, 1) }] };
    const right = { first, second, neither: null }[taken];
    return right === null ? answer : { ...answer, topics: answer.topics.map((t) => (t === at ? { ...t, value: right.value, exact: right.value, quote: right.quote, proofs: at.proofs.slice(0, 1) } : t)) };
  };
  source.verdict = async (id, fact, say) => {
    if (fact !== "two" || (say.say !== "first" && say.say !== "second" && say.say !== "neither")) return verdict(id, fact, say);
    taken = say.say;
  };
}
const paper = one("paper", ["none", "page", "failed", "offline"], "none");
if (paper !== "none") {
  const line = (y: number, text: string, size = 30) => `<text x="120" y="${y}" font-family="Georgia, serif" font-size="${size}" fill="#222">${text}</text>`;
  const sheet = `<svg xmlns="http://www.w3.org/2000/svg" width="1108" height="1568"><rect width="1108" height="1568" fill="#fff"/>${line(180, "Quotation", 56)}${line(250, "Harbor Foods, version 2")}${line(400, "Website, five pages: 5,000 SAR")}${line(460, "Mobile app: 12,000 SAR")}${line(520, "Delivery: six weeks after the first payment")}${line(1480, "Page 2 of 4", 24)}</svg>`;
  source.pagePicture = async () => {
    if (paper !== "page") throw new PeopleError(paper);
    return `data:image/svg+xml,${encodeURIComponent(sheet)}`;
  };
}
const start: PeopleView = page === "person" || page === "teach" ? { page, id: params.get("id") ?? "james" } : { page: "list" };
const said = (what: string) => console.info(`people: ${what}`);

// The app's own menus know English and Urdu; an Arabic page stands in an English app until that is decided.
void setLanguage(lang === "ur" ? "ur" : "en").then(() => {
  root.lang = lang;
  root.dir = lang === "en" ? "ltr" : "rtl";
  ReactDOM.createRoot(document.getElementById("root")!).render(
    <React.StrictMode>
      <div className="el-root" lang={lang} dir={root.dir} data-ready="true" style={{ display: "flex", height: "100vh" }}>
        <div style={{ paddingTop: 40, display: "flex" }}>
          <Sidebar label="App" rail={innerWidth < 1100}>{NAV[lang].map((name, i) => <NavItem key={i} icon={ICONS[i]} label={name || wordsOf(lang).w("title")} current={i === 2} />)}</Sidebar>
        </div>
        <main style={{ flex: 1, minWidth: 0, overflow: "auto", padding: "28px 32px" }}>
          <People lang={lang} source={source} start={start} startTab={tab} now={() => SAMPLE_NOW} onOpenCall={() => said("call window")} onTalk={() => said("talk")}
            onOpenRecording={() => said("recording")} onOpenFile={() => said("file")} />
        </main>
      </div>
    </React.StrictMode>,
  );
});
