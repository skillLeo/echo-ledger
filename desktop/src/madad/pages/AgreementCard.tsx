// The card both sides can read: English from the left, Arabic or Urdu from the right, the same points in the same order. Its words come
// with it, because the client reads this card, not the window: they do not change with the window's language.
import { langProps } from "../bidi";
import { FrameIcon } from "../frame/icons";
import { word, type WindowLang } from "../words";
import type { AfterData } from "./data";
import { Words } from "./Words";

const asWindowLang = (lang: string): WindowLang => (lang === "ar" || lang === "ur" ? lang : "en");

export function AgreementCard({ card }: { card: AfterData["card"] }) {
  const agreed = card.state === "agreed";
  return (
    <div className="mdp-card" data-agreed={agreed || undefined}>
      {/* By place: two goods can both be called "Price", and nothing in these lists remembers anything. */}
      {card.sides.map((side, s) => (
        <div key={s} className="mdp-card-side" {...langProps(side.lang)}>
          <h3><FrameIcon name={agreed ? "readBack" : "clock"} />{word(agreed ? "after.cardAgreed" : "after.cardSaid", asWindowLang(side.lang))}</h3>
          <dl>{side.rows.map((r, n) => <div key={n}><dt><Words lang={side.lang}>{r.topic}</Words></dt><dd><bdi><Words lang={side.lang}>{r.value}</Words></bdi></dd></div>)}</dl>
          {side.yes && <p className="mdp-quiet"><Words lang={side.lang}>{side.yes}</Words></p>}
        </div>
      ))}
    </div>
  );
}
