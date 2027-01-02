// The deal so far in small tiles: what it is about, its value, and who said it. At most four; all points stand in the side panel.
import { Fragment } from "react";
import { langProps } from "../bidi";
import { dayText, isOtherYear, valueText } from "../cards";
import { FrameIcon, type FrameIconName } from "../frame/icons";
import type { AgreedItem, CardValue, Proof } from "../store/events";
import { word, type WindowLang } from "../words";
import { inDigits, type Digits } from "./shown";

export const TILES = 4;

export interface Tile {
  value?: string;
  state: string;
  /** The same in its two parts, when the state is what somebody asks for now: the value goes to the next line whole. */
  asks?: readonly [who: string, value: string];
  /** The day in the state, which stays in one piece. */
  day?: string;
  icon: FrameIconName;
  tone?: "good" | "care";
}

/** A tile is small, so a day stands in it as people say it: with the weekday only where that has a short name, and with its year, in
 *  place of the weekday, only when that is not this one. */
function shortly(value: CardValue, lang: WindowLang) {
  if (value.kind === "date" && value.value.year && typeof value.value.month === "number") {
    const { day, month, year } = value.value;
    const iso = [year, month, day].map((part) => String(part).padStart(2, "0")).join("-");
    const short = dayText(iso, lang, { short: true, weekday: lang === "en" && !isOtherYear(iso), year: isOtherYear(iso) });
    if (short) return short;
  }
  return valueText(value, lang);
}

/** In full words, so two days that only look alike in a tile are not taken for the same. */
const isSame = (one: CardValue, other: CardValue) => { const text = valueText(one, "en"); return text !== undefined && text === valueText(other, "en"); };

const isPaper = ([first]: readonly Proof[]) => first?.kind === "document";

/** The value of a point and where it is from, in few words. */
export function tileOf({ deal, offer }: Pick<AgreedItem, "deal" | "offer">, lang: WindowLang, name: string): Tile {
  const who = offer && (offer.by === "me" ? word("L.you", lang) : name);
  if (deal) {
    const value = shortly(deal.value, lang);
    // What one side wants now never takes the place of what both said yes to.
    if (offer && !isSame(deal.value, offer.value)) {
      const asks = [`${who}:`, shortly(offer.value, lang) ?? "…"] as const;
      return { value, state: asks.join(" "), asks, icon: "say", tone: "care" };
    }
    // They say what both sides agreed on: that is no other wish, and while it is read back it waits like every other point.
    if (offer && offer.state !== "proposed") return { value, state: word("W.wait", lang), icon: "clock" };
    const [proof] = deal.proof;
    if (isPaper(deal.proof)) return { value, state: word("W.doc", lang), icon: "doc" };
    const day = proof && "at" in proof && proof.at ? dayText(proof.at.slice(0, 10), lang, { short: true, weekday: false, year: isOtherYear(proof.at) }) : undefined;
    return { value, state: day ? word("strip.agreedOn", lang, { date: day }) : word("W.agreed", lang), ...(day && { day }), icon: "check", tone: "good" };
  }
  if (!offer) return { state: word("W.later", lang), icon: "clock" };
  const value = shortly(offer.value, lang);
  if (offer.state !== "proposed") return { value, state: word("W.wait", lang), icon: "clock" };
  // Nobody said it: it stands in a quotation or a contract.
  if (isPaper(offer.proof)) return { value, state: word("W.doc", lang), icon: "doc" };
  return { value, state: offer.by === "me" ? word("W.youS", lang) : word("W.he", lang, { name }), icon: "say" };
}

/** A number as the eye takes it: with its sign, its commas and its point, the colon of a time and its percent sign. */
const NUMBER = /([-−+]?\p{Nd}(?:[\p{Nd}.,:/\u066b\u066c]*\p{Nd})?[%\u066a]?)/u;
/** A day or a time is one piece as a whole: without its year or its "pm" it is another one. */
const isWhole = (value: CardValue | undefined) => value?.kind === "date" || value?.kind === "time";

/** A value in its pieces: each number, and the words around it. A number that is longer than its tile goes on in the next line after one
 *  of its commas: cut, or broken between two other digits, it would be read as another number. In the short list, where a point has one
 *  line, it is never cut: the words beside it give way (strip.css). */
const inPieces = (text: string, value: CardValue | undefined) => (isWhole(value) ? ["", text] : text.split(NUMBER)).map((part, n) => part && (n % 2 === 0
  ? <span key={n} className="mds-rest">{part}</span>
  : <span key={n} className="mds-number">{part.split(/(?<=\p{Nd}[,\u066c])(?=\p{Nd})/u).map((group, k) => <Fragment key={k}>{k > 0 && <wbr />}{group}</Fragment>)}</span>));

export function DealTiles({ items, lang, digits, name }: { items: readonly AgreedItem[]; lang: WindowLang; digits: Digits; /** The other side's name. */ name: string }) {
  // Who said it goes the way of the window, also when the name is written in other letters.
  const { dir } = langProps(lang);
  const tiles = items.slice(0, TILES).map((item) => [item, tileOf(item, lang, name)] as const);
  return (
    <ul className="mds-tiles" data-asks={tiles.filter(([, { asks }]) => asks).length}>
      {tiles.map(([item, { value, state, asks, day, icon, tone }]) => {
        const [before, after] = day ? state.split(day) : [];
        return (
          <li key={item.id} className="mds-tile" data-tone={tone}>
            <span className="mds-tile-about">{item.topic.names[lang]}</span>
            <bdi className="mds-tile-value">{inPieces(inDigits(value ?? "…", lang, digits), (item.deal ?? item.offer)?.value)}</bdi>
            <span className="mds-tile-state"><FrameIcon name={icon} />{asks ? <bdi dir={dir} className="mds-asks"><span>{asks[0]}</span>{" "}<span>{inPieces(inDigits(asks[1], lang, digits), item.offer?.value)}</span></bdi> : <bdi dir={dir}>{icon === "doc" ? word("strip.document", lang) : day ? <>{before}<span className="mds-tile-day">{inDigits(day, lang, digits)}</span>{after}</> : inDigits(state, lang, digits)}</bdi>}</span>
          </li>
        );
      })}
    </ul>
  );
}
