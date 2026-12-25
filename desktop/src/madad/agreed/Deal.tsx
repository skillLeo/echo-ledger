// The side panel's page "Agreed": the deal so far, point by point, with one state in words for each. Every press is given from outside;
// a page that only follows the call gives none, and then nothing here speaks of a button.
import type { ReactNode } from "react";
import { menuProps } from "../frame/menuText";
import { Said, type Digits } from "../cards/Said";
import { FrameIcon } from "../frame/icons";
import type { Agreed } from "../store/events";
import { word, type WindowLang } from "../words";
import { clockOf, heardByYou, nameOf, notAgreedText, pointOf, type NotAgreed, type PartOfPoint } from "./points";
import "../styles";
import "./agreed.css";

export interface DealProps {
  agreed: Agreed;
  lang: WindowLang;
  /** The other side's name, and the name of the file it is saved in. */
  name?: string;
  file?: string;
  digits?: Digits;
  /** Why the last read back ended without a yes. */
  notAgreed?: NotAgreed;
  /** This window has the button "Read back": then the note under the points names it. */
  readBack?: boolean;
  /** Takes a point out. Not while a read back runs: its points stand still. */
  onRemove?: (item: string) => void;
}

const ICONS = { agreed: "check", said: "chat", open: "clock" } as const;

/** "Both sides said yes at 5:29 PM. Saved in the file of James." */
export const savedText = (time: string, lang: WindowLang, file?: string) => [word("agreed.both", lang, { time }), file && word("agreed.saved", lang, { name: nameOf(file, lang) })].filter(Boolean).join(" ");

export function Deal({ agreed, lang, name, file, digits, notAgreed, readBack = false, onRemove }: DealProps) {
  const points = agreed.items.map((item) => pointOf(item, lang, name));
  if (!points.length) return <p className="mdg mdg-quiet" {...menuProps(lang)}>{word("window.emptyAgreed", lang)}</p>;
  const done = agreed.state === "agreed";
  const time = clockOf(agreed.agreed_at, lang);
  return (
    <section className="mdg" aria-label={word("L.agTitle", lang)} {...menuProps(lang)}>
      <h2 className="mdg-title">{word("L.agTitle", lang)}</h2>
      {notAgreed && agreed.state === "draft" && <p className="mdg-why"><FrameIcon name="warn" /><Said text={notAgreedText(notAgreed, lang, name)} lang={lang} digits={digits} own /></p>}
      <ul className="mdg-points">
        {points.map(({ id, topic, parts }) => (
          <li key={id} className="mdg-point" data-parts={parts.length}>
            {parts.map((part, n) => (
              <Part key={n} part={part} topic={n === 0 ? topic : undefined} lang={lang} digits={digits} quiet={done}
                end={n === 0 && onRemove && agreed.state === "draft" && (
                  <button type="button" className="mdg-out" aria-label={word("agreed.takeOut", lang, { topic })} onClick={() => onRemove(id)}><FrameIcon name="close" /></button>
                )} />
            ))}
          </li>
        ))}
      </ul>
      {done && time && (
        <p className="mdg-quiet mdg-saved">
          <Said text={savedText(time, lang, file)} lang={lang} digits={digits} own />
          {agreed.items.some(({ deal }) => heardByYou(deal?.proof)) && <Said className="mdg-by-you" text={word("agreed.heardByYou", lang)} lang={lang} own />}
        </p>
      )}
      {!done && readBack && <p className="mdg-quiet"><Said text={word("L.agNote", lang)} lang={lang} own /></p>}
    </section>
  );
}

/** One value of a point and who stands behind it. Once both said yes, their two sentences stand on the green card. */
function Part({ part, topic, lang, digits, quiet, end }: { part: PartOfPoint; topic?: string; lang: WindowLang; digits?: Digits; quiet: boolean; end?: ReactNode }) {
  // A value of a newer version: the words it was said with stand in its place.
  const said = part.value === undefined ? part.proof?.quote : undefined;
  return (
    <div className="mdg-part" data-tone={part.tone}>
      <FrameIcon name={ICONS[part.tone]} />
      <span className="mdg-words">
        {topic && <Said className="mdg-topic" text={topic} lang={lang} own />}
        {part.value !== undefined && <Said className="mdg-value" text={part.value} lang={lang} digits={digits} own />}
        {said && <Said className="mdg-value" text={said.text} lang={said.lang} />}
        {!quiet && !said && part.proof?.quote && <Said className="mdg-proof" text={part.proof.quote.text} lang={part.proof.quote.lang} />}
      </span>
      <Said className="mdg-state" text={part.state} lang={lang} digits={digits} own />
      {end}
    </div>
  );
}
