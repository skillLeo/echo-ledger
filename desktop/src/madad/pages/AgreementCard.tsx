// The card both sides can read: English from the left, Arabic or Urdu from the right, the same points in the same order. Its words come
// with it, because the client reads this card, not the window: they do not change with the window's language.
import { langProps } from "../bidi";
import { FrameIcon } from "../frame/icons";
import { word, type WindowLang } from "../words";
import type { AfterData } from "./data";

const asWindowLang = (lang: string): WindowLang => (lang === "ar" || lang === "ur" ? lang : "en");

export function AgreementCard({ card }: { card: AfterData["card"] }) {
  const agreed = card.state === "agreed";
  return (
    <div className="mdp-card" data-agreed={agreed || undefined}>
      {card.sides.map((side) => (
        <div key={side.lang} className="mdp-card-side" {...langProps(side.lang)}>
          <h3><FrameIcon name={agreed ? "readBack" : "clock"} />{word(agreed ? "after.cardAgreed" : "after.cardSaid", asWindowLang(side.lang))}</h3>
          <dl>{side.rows.map((r) => <div key={r.topic}><dt>{r.topic}</dt><dd><bdi>{r.value}</bdi></dd></div>)}</dl>
          {side.yes && <p className="mdp-quiet">{side.yes}</p>}
        </div>
      ))}
    </div>
  );
}
