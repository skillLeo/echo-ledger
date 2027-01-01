// The deal so far in small tiles: what it is about, its value, and who said it. At most four; all points stand in the side panel.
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
  /** The same in its two parts, when the state is what somebody asks for now: a long name gives way, a number never. */
  asks?: readonly [who: string, value: string];
  /** What they ask for is a day of another year, which needs a line of its own. */
  long?: boolean;
  /** The day in the state, which stays in one piece. */
  day?: string;
  icon: FrameIconName;
  tone?: "good" | "care";
}

/** The day of a value that is a whole date, "2027-01-15". */
function dayOf(value: CardValue): string | undefined {
  if (value.kind !== "date" || !value.value.year || typeof value.value.month !== "number") return undefined;
  const { day, month, year } = value.value;
  return [year, month, day].map((part) => String(part).padStart(2, "0")).join("-");
}

/** A tile is small, so a day stands in it as people say it: with the weekday only where that has a short name, and with its year, in
 *  place of the weekday, only when that is not this one. */
function shortly(value: CardValue, lang: WindowLang) {
  const day = dayOf(value);
  return (day && dayText(day, lang, { short: true, weekday: lang === "en" && !isOtherYear(day), year: isOtherYear(day) })) ?? valueText(value, lang);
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
      const day = dayOf(offer.value);
      return { value, state: asks.join(" "), asks, ...(day && isOtherYear(day) && { long: true }), icon: "say", tone: "care" };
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

export function DealTiles({ items, lang, digits, name }: { items: readonly AgreedItem[]; lang: WindowLang; digits: Digits; /** The other side's name. */ name: string }) {
  // Who said it goes the way of the window, also when the name is written in other letters.
  const { dir } = langProps(lang);
  return (
    <ul className="mds-tiles">
      {items.slice(0, TILES).map((item) => {
        const { value, state, asks, long, day, icon, tone } = tileOf(item, lang, name);
        const [before, after] = day ? state.split(day) : [];
        return (
          <li key={item.id} className="mds-tile" data-tone={tone}>
            <span className="mds-tile-about">{item.topic.names[lang]}</span>
            <bdi className="mds-tile-value">{value ? inDigits(value, lang, digits) : "…"}</bdi>
            <span className="mds-tile-state"><FrameIcon name={icon} />{asks ? <bdi dir={dir} className="mds-asks" data-long={long}><span>{asks[0]}</span>{" "}<span>{inDigits(asks[1], lang, digits)}</span></bdi> : <bdi dir={dir}>{icon === "doc" ? word("strip.document", lang) : day ? <>{before}<span className="mds-tile-day">{inDigits(day, lang, digits)}</span>{after}</> : inDigits(state, lang, digits)}</bdi>}</span>
          </li>
        );
      })}
    </ul>
  );
}
