// The cards of a call and the web page that follows one (flag md_window), for the pictures of MC-13a.
//   madadWeb.html?board=page&source=<address of a pretend call, or "long">&lang=…&theme=…[&file=none][&points=6]: the page itself. "long" is
//     a call of two hours made here; window.madadHand says "lost", "found", "over" and "refused" in the source's place
//   madadWeb.html?board=state&source=…: no page, only what it would know: window.madadState()
//   madadWeb.html?board=cards&lang=en|ar|ur&theme=dark|light&place=strip|side|row[&digits=local][&buttons=1]
//     strip: each card in the strip's height, beside a sentence to say, as small as it has to be there · side: one column, as high as
//     it needs · row: one line, which is a button
// The cards are the contract's own samples (docs/madad-samples), not from any call.
import React from "react";
import ReactDOM from "react-dom/client";
import "../../src/styles.css";
import { CheckCardView, SayCard, type AnyCard } from "../../src/madad/cards";
import type { Say } from "../../src/madad/store/events";
import { fastCall, snapshotParts } from "../../src/madad/store/testCall";
import { createLineStore } from "../../src/madad/store/lineStore";
import type { WindowLang } from "../../src/madad/words";
import { startCallPage } from "../../src/madad/web/start";
import { follow } from "../../src/madad/web/follow";
import { pretendCall, type CallListener, type CallSource } from "../../src/madad/web/source";
import { Coming } from "../../src/madad/strip/Coming";
import "../../src/madad/strip/strip.css";
import "./madadWeb.css";

const params = new URLSearchParams(location.search);
const pick = <T extends string>(name: string, all: readonly T[]): T => all.find((v) => v === params.get(name)) ?? all[0];
const lang = pick<WindowLang>("lang", ["en", "ar", "ur"]);
const board = pick("board", ["cards", "page", "state"] as const);
const theme = pick("theme", ["dark", "light"] as const);
const place = pick("place", ["strip", "side", "row"] as const);
const digits = pick("digits", ["latin", "local"] as const);
document.documentElement.dataset.theme = theme;
document.documentElement.style.colorScheme = theme;
document.documentElement.lang = lang;
document.documentElement.dir = lang === "en" ? "ltr" : "rtl";

const cards = Object.entries(import.meta.glob<{ data: { card: AnyCard } }>("../../../docs/madad-samples/cards/*.json", { eager: true, import: "default" })).map(([path, file]) => [path.replace(/^.*\/|\.json$/g, ""), file.data.card] as const);
const says = Object.values(import.meta.glob<{ data: Say }>("../../../docs/madad-samples/say.text*.json", { eager: true, import: "default" })).map((file) => file.data);
const example = await import("../../../docs/madad-samples/check.card.json");
const all: readonly (readonly [string, AnyCard])[] = [["check.card", (example.default as unknown as { data: { card: AnyCard } }).data.card], ...cards];
/** The two clocks once more, late in the evening: then it is another day in the other place. */
const late = cards.flatMap(([name, card]) => (name === "8-other-words-clock" && card.check === 8 && card.vars?.clock
  ? [["8-other-words-clock-two-days", { ...card, vars: { ...card.vars, clock: { me: { ...card.vars.clock.me, date: "2026-12-26", time: "00:30" }, them: { ...card.vars.clock.them, date: "2026-12-25", time: "21:30" } } } } as AnyCard] as const] : []));
const NAME = { en: "James", ar: "جيمس", ur: "جیمز" }[lang];
const button = (text: string) => <button type="button" className="mdt-button">{text}</button>;
const inPlace = (card: React.ReactNode) => (place === "strip" ? <Coming>{card}</Coming> : place === "row" ? <span className="mds-row" data-full><button type="button">{card}</button></span> : card);
const actions = params.has("buttons") ? { end: button("Not important"), proof: () => button("Hear it"), choices: <span className="mdt-choices">{button("15%")}{button("50%")}</span> } : undefined;

const here = document.getElementById("root")!;
const hands: Window & { madadHand?: (what: "lost" | "found" | "over" | "refused") => void; madadState?: () => unknown } = window;

/** Two hours of call, about 1,500 lines, in one answer. */
function longCall(): CallSource {
  const messages = fastCall({ minutes: 120, linesOnly: true });
  const store = createLineStore();
  messages.forEach(store.push);
  const lines = store.lists.all.ids().slice(-1_500).flatMap((id) => store.line(id)?.record ?? []);
  const { state } = store.call();
  if (!state) throw new Error("a call says how it stands");
  const parts = snapshotParts(lines, { call: state }, { seq: store.last(), at_ms: 7_200_000 });
  return { open: (_, listener) => (setTimeout(() => (performance.mark("sent"), parts.forEach((part) => listener.message(part)))), () => undefined) };
}

/** The same call with two more points in its deal than the strip draws at once. */
function morePoints(source: CallSource): CallSource {
  const more = <T extends { items: readonly { id: string }[] }>(agreed: T): T => ({ ...agreed, items: [...agreed.items, ...agreed.items.slice(0, 2).map((item) => ({ ...item, id: `${item.id}-more` }))] });
  return {
    open: (from, listener) => source.open(from, {
      ...listener,
      message: (message) => listener.message(message.type === "agreed.changed" ? { ...message, data: more(message.data) } : message.type === "call.snapshot" && message.data.agreed ? { ...message, data: { ...message.data, agreed: more(message.data.agreed) } } : message),
    }),
  };
}

/** The source with a hand on it: the test can say what a real line would say. */
function inHand(source: CallSource): CallSource {
  return {
    open(from, listener) {
      const open: CallListener = listener;
      hands.madadHand = (what) => open[what]();
      return source.open(from, listener);
    },
  };
}

if (board !== "cards") {
  const address = params.get("source") ?? "long";
  const call = address === "long" ? longCall() : pretendCall(address);
  const source = inHand(params.get("points") === "6" ? morePoints(call) : call);
  if (board === "state") {
    const follower = follow(source);
    hands.madadState = () => {
      const store = follower.store();
      const { state, agreed, card, say } = store.call();
      return { status: follower.now().status, seq: store.last(), call: state ?? null, agreed: agreed ?? null, card: card ?? null, say: say ?? null, lines: store.lists.all.ids().map((id) => store.line(id)?.record) };
    };
  } else {
    // Not in StrictMode: it would open the stream twice, and the check counts them.
    startCallPage(here, { source, lang, assistant: "Madad", file: params.get("file") === "none" ? null : { name: `${NAME} · Harbor Foods` }, links: { home: "/", file: "/people/1", recording: (id) => `/recordings/${encodeURIComponent(id)}` } });
  }
} else {
  ReactDOM.createRoot(here).render(
    <React.StrictMode>
      <main className="mdw mdt" data-place={place} data-lang={lang}>
        {[...all, ...late].map(([name, card], i) => (
          <section key={name} className="mdt-strip" data-shot={name}>
            <div className="mdt-card">{inPlace(<CheckCardView card={card} lang={lang} digits={digits} name={NAME} readings={["15%", "50%"]} spoken="en" row={place === "row"} actions={actions} />)}</div>
            <div className="mdt-say">{inPlace(<SayCard say={says[i % says.length]} lang={lang} digits={digits} row={place === "row"} actions={actions && { end: button("Copy"), source: () => button("Open") }} />)}</div>
          </section>
        ))}
      </main>
    </React.StrictMode>,
  );
}
