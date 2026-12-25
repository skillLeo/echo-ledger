// The deal of a call (flag md_agreed), for the pictures of MC-11a.
//   madadAgreed.html?board=window|panel|picture&lang=en|ar|ur&theme=dark|light
//     window:  the whole window of a saved pretend call at one moment (window.__saved, given by the script): picture 10
//     panel:   every state of the side panel's page, each at the panel's width
//     picture: what goes to WhatsApp, beside the card of the page after a call: pictures 30 and 03
// The words are the pretend call's and the contract's samples, not from any call.
import React, { useEffect, useState } from "react";
import ReactDOM from "react-dom/client";
import "../../src/styles.css";
import { AgreedPanel, BothYes, cardOf, CardPicture, ClientAnswer, drawCard, makeHandover, type AgreedPanelProps, type Handover, type PageAnswer } from "../../src/madad/agreed";
import { CaptionLine } from "../../src/madad/CaptionLine";
import { SayCard } from "../../src/madad/cards";
import { FrameView, SideHead } from "../../src/madad/frame";
import { AgreementCard } from "../../src/madad/pages/AgreementCard";
import "../../src/madad/pages/pages.css";
import type { Agreed, AgreedItem, CallEvent, CheckCard, Say } from "../../src/madad/store/events";
import type { WindowLang } from "../../src/madad/words";
import { readStory, type Saved } from "./madadStory";
import "./madadFrame.css";
import "./madadAgreed.css";

const params = new URLSearchParams(location.search);
const pick = <T extends string>(name: string, all: readonly T[]): T => all.find((v) => v === params.get(name)) ?? all[0];
const lang = pick<WindowLang>("lang", ["en", "ar", "ur"]);
const theme = pick("theme", ["dark", "light"] as const);
document.documentElement.dataset.theme = theme;
document.documentElement.style.colorScheme = theme;
document.documentElement.dataset.platform = "windows";
document.documentElement.lang = lang;
document.documentElement.dir = lang === "en" ? "ltr" : "rtl";

const { __saved: saved, __whole: whole } = window as unknown as { __saved: Saved; __whole: CallEvent[] };
const NAME = { en: "James", ar: "جيمس", ur: "جیمز" }[lang];
const nothing = () => {};

/** The newest deal, sentence and green card among the messages. */
function newest(events: readonly CallEvent[]) {
  const all: { agreed: Agreed; say?: Say; card?: CheckCard } = { agreed: { state: "none", items: [] } };
  for (const e of events) {
    if (e.type === "agreed.changed") all.agreed = e.data;
    else if (e.type === "say.text") all.say = e.data;
    else if (e.type === "check.card" && e.data.card.check === 9) all.card = e.data.card as CheckCard;
  }
  return all;
}

function WindowBoard() {
  const story = readStory(saved);
  const { agreed, say, card } = newest(saved.events);
  const side = (who: "me" | "them") => (
    <div className="plain-side" style={who === "me" ? { flex: "0 0 36%" } : undefined}>
      <SideHead lang={lang} side={who} name={who === "me" ? story.me : NAME} speaks={story.state.sides[who].lang} talking={who === "them"} />
      <div className="plain-lines"><div className={`mdw-lines${who === "me" ? " mdw-lines--me" : ""}`}>{story.lines(who, { uiLang: lang, hearsName: NAME, smallFirst: false, localDigits: false, rows: "both" }).map((line, n) => <CaptionLine key={n} line={line} />)}</div></div>
    </div>
  );
  return (
    <FrameView lang={lang} moment="live" time={{ ms: story.at_ms, running: false }} assistant="Madad" file={{ name: NAME }} them={NAME} app={story.state.app} privacy="private" layout="split" onLayout={nothing} onAction={nothing} captionsOn talking="them" ownButtons
      strip={(as) => <>{card && <div className="mda-card"><BothYes card={card} agreed={agreed} lang={lang} name={NAME} row={as === "row"} proof={() => <button type="button" className="mda-hear">▷</button>} /></div>}{say && <div className="mda-say"><SayCard say={say} lang={lang} row={as === "row"} /></div>}</>}
      panel={(tab) => (tab === "agreed" ? <AgreedPanel agreed={agreed} say={say} lang={lang} name={NAME} file={NAME} assistant="Madad" readBack onRemove={nothing} onSaidIt={nothing} onSendCard={nothing} onStop={nothing} /> : null)}>
      <div className="plain-middle">{side("me")}{side("them")}</div>
    </FrameView>
  );
}

function PanelBoard() {
  const at = (state: Agreed["state"], n = 0) => newest(whole.slice(0, whole.findIndex((e, i) => i >= n && e.type === "agreed.changed" && e.data.state === state) + 2));
  const draft = whole.flatMap((e) => (e.type === "agreed.changed" && e.data.state === "draft" ? [e.data] : []));
  const [reading, waiting, done] = [at("reading_back"), at("waiting_them"), at("agreed")];
  const two = draft.find(({ items }) => items.some(({ deal, offer }) => deal && offer))!;
  const long: AgreedItem = { ...two.items[0], id: "long", topic: { id: "long", names: { en: "The new website for all three shops, with the blog, the newsletter and 12 product pages", ar: "الموقع الجديد للمتاجر الثلاثة مع المدونة والنشرة و12 صفحة منتجات Harbor Foods", ur: "تینوں دکانوں کی نئی ویب سائٹ، بلاگ، نیوز لیٹر اور Harbor Foods کے 12 صفحات کے ساتھ" } } };
  const byYou: Agreed = { ...done.agreed, items: done.agreed.items.map((item) => ({ ...item, deal: item.deal && { ...item.deal, proof: [...item.deal.proof.slice(0, -1), { kind: "user", text: "", at: done.agreed.agreed_at! }] } })) };
  const base: Omit<AgreedPanelProps, "agreed"> = { lang, name: NAME, file: NAME, assistant: "Madad", readBack: true, onRemove: nothing, onSaidIt: nothing, onSendCard: nothing, onStop: nothing, onHeardYes: nothing };
  const when = "2027-01-05T08:14:00+03:00";
  const answers: PageAnswer[] = [{ state: "sent", version: 1, at: when }, { state: "yes", version: 1, at: when }, { state: "different", version: 1, at: when, words: "The first payment was 40%, not 50%.\n<b>Please</b> check." }, { state: "taken_back" }, { state: "ended" }];
  const shown: [string, React.ReactNode][] = [
    ["first", <AgreedPanel {...base} agreed={draft[0]} />],
    ["two-values", <AgreedPanel {...base} agreed={two} />],
    ["not-agreed", <AgreedPanel {...base} agreed={draft[draft.length - 1]} notAgreed={{ why: "value", value: { kind: "amount", value: 4000, unit: "SAR" } }} />],
    ["reading", <AgreedPanel {...base} {...reading} />],
    ["waiting", <AgreedPanel {...base} {...waiting} />],
    ["waiting-cannot-hear", <AgreedPanel {...base} {...waiting} cannotHear />],
    ["agreed", <AgreedPanel {...base} agreed={done.agreed} />],
    ["agreed-by-you", <AgreedPanel {...base} agreed={byYou} />],
    ["long", <AgreedPanel {...base} agreed={{ ...two, items: [long, ...two.items.slice(1)] }} name="عبدالرحمن بن عبدالعزيز Al-Harbor" />],
    ["no-commands", <AgreedPanel agreed={two} lang={lang} name={NAME} assistant="Madad" />],
    ["nothing", <AgreedPanel {...base} agreed={{ state: "none", items: [] }} />],
    ["answers", <>{answers.map((answer) => <ClientAnswer key={answer.state} answer={answer} lang={lang} onTakeBack={nothing} onSendAgain={nothing} />)}</>],
  ];
  return <main className="mdw mda-board">{shown.map(([name, page]) => <section key={name} className="mda-panel" data-shot={name}>{page}</section>)}</main>;
}

function PictureBoard() {
  const [made, setMade] = useState<Handover>();
  const { agreed } = newest(whole);
  const theirs = saved.events.flatMap((e) => (e.type === "call.state" ? [e.data] : []))[0].sides;
  const [mine, other] = [theirs.me.lang, theirs.them.lang];
  useEffect(() => { void makeHandover(agreed, { mine, theirs: other, name: NAME, link: "https://transcript.example/a/3fk2…" }, drawCard).then(setMade); }, []);
  const card = cardOf(agreed, mine, other);
  return (
    <main className="mdw mda-board" data-ready={made ? "" : undefined}>
      <section className="mda-chat">{made && <><CardPicture picture={made.picture} lang={lang} /><p lang={other} dir="auto">{made.text}</p></>}</section>
      <section className="mdp mda-chat">{card && <AgreementCard card={card} />}</section>
      <section className="mda-chat"><CardPicture picture={null} lang={lang} /></section>
    </main>
  );
}

const board = pick("board", ["window", "panel", "picture"] as const);
ReactDOM.createRoot(document.getElementById("root")!).render(<React.StrictMode>{board === "window" ? <WindowBoard /> : board === "panel" ? <PanelBoard /> : <PictureBoard />}</React.StrictMode>);
