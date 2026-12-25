// The cards of a call and the web page that follows one (flag md_window), for the pictures of MC-13a.
//   madadWeb.html?board=cards&lang=en|ar|ur&theme=dark|light&place=strip|side|row[&digits=local][&buttons=1]
//     strip: each card in the strip's height, beside a sentence to say · side: one column, as high as it needs · row: one line
// The cards are the contract's own samples (docs/madad-samples), not from any call.
import React from "react";
import ReactDOM from "react-dom/client";
import "../../src/styles.css";
import { CheckCardView, SayCard, type AnyCard } from "../../src/madad/cards";
import type { Say } from "../../src/madad/store/events";
import type { WindowLang } from "../../src/madad/words";
import "./madadWeb.css";

const params = new URLSearchParams(location.search);
const pick = <T extends string>(name: string, all: readonly T[]): T => all.find((v) => v === params.get(name)) ?? all[0];
const lang = pick<WindowLang>("lang", ["en", "ar", "ur"]);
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
const NAME = { en: "James", ar: "جيمس", ur: "جیمز" }[lang];
const button = (text: string) => <button type="button" className="mdt-button">{text}</button>;
const actions = params.has("buttons") ? { end: button("Not important"), proof: () => button("Hear it"), choices: <span className="mdt-choices">{button("15%")}{button("50%")}</span> } : undefined;

ReactDOM.createRoot(document.getElementById("root")!).render(
  <React.StrictMode>
    <main className="mdw mdt" data-place={place} data-lang={lang}>
      {all.map(([name, card], i) => (
        <section key={name} className="mdt-strip" data-shot={name}>
          <div className="mdt-card"><CheckCardView card={card} lang={lang} digits={digits} name={NAME} readings={["15%", "50%"]} row={place === "row"} actions={actions} /></div>
          <div className="mdt-say"><SayCard say={says[i % says.length]} lang={lang} digits={digits} row={place === "row"} actions={actions && { end: button("Copy"), source: () => button("Open") }} /></div>
        </section>
      ))}
    </main>
  </React.StrictMode>,
);
