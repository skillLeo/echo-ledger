// One card of a check: its title, the two values, one sentence and the proof. It has no button of its own: whoever puts it
// on the screen gives them their places. A web page that only follows gives none.
import type { ReactNode } from "react";
import { langProps, localDigits } from "../bidi";
import type { CheckCard } from "../store/events";
import { menuProps } from "../frame/menuText";
import { word, type WindowLang } from "../words";
import { CardIcon, type CardIconName } from "./CardIcon";
import { clockOf, isHidden, noteOf, pairOf, saidBy, sentenceOf, titleOf, trialOf, type AnyCard, type Around, type Side } from "./cardText";
import { Proofs } from "./Proofs";
import { Said, type Digits } from "./Said";
import { dayText } from "./valueText";
import "../styles";
import "./cards.css";

export interface CheckCardViewProps extends Around {
  card: AnyCard;
  lang: WindowLang;
  digits?: Digits;
  /** One line only: the icon, the title and the sentence. */
  row?: boolean;
  /** Check 9: the points both said yes to. */
  deal?: ReactNode;
  actions?: {
    /** At the end of the title row. */
    end?: ReactNode;
    /** Under the sentence of check 7. */
    choices?: ReactNode;
    /** At the end of a proof, by its place in the card's list. */
    proof?: (n: number) => ReactNode;
    /** Check 4: a day of the week was chosen. A day that is off cannot be. */
    day?: (date: string) => void;
  };
}

const ICONS: Partial<Record<CheckCard["check"], CardIconName>> = { 4: "calendar", 7: "unsure", 8: "sun", 9: "agreed" };
const LEVELS: readonly string[] = ["amber", "red", "teal", "green"] satisfies CheckCard["level"][];

export function CheckCardView({ card, lang, digits, row = false, deal, actions, name, readings, spoken }: CheckCardViewProps) {
  const title = titleOf(card, lang, name);
  // A check of a newer version: nothing, rather than a card nobody can read.
  if (!title) return null;
  const sentence = sentenceOf(card, lang, { name, readings });
  const trial = trialOf(card, lang);
  // The one line stands in a button of the strip: only words and pictures may be in it.
  const Row = row ? "span" : "div";
  const head = (
    <Row className="mdc-head">
      <CardIcon name={ICONS[card.check] ?? "warn"} />
      <Said own className="mdc-title" as="strong" text={title} lang={lang} digits={digits} />
      {trial && <Said own className="mdc-trial" text={trial} lang={lang} />}
      {row && sentence && <Said own className="mdc-line" text={sentence} lang={lang} digits={digits} />}
      {actions?.end && <span className="mdc-end">{actions.end}</span>}
    </Row>
  );
  const box = { className: "mdc", "data-tone": LEVELS.includes(card.level) ? card.level : "amber", "data-check": card.check, ...menuProps(lang) };
  if (row) return <span {...box} data-row="">{head}</span>;

  const pair = pairOf(card, lang);
  const note = noteOf(card, lang, { readings, spoken });
  return (
    <div {...box}>
      {head}
      {!isHidden(card) && (
        <div className="mdc-body">
          {pair && (
            <dl className="mdc-pair">
              {pair.map((side, i) => <Value key={side.label} side={side} lang={lang} digits={digits} now={i === 1} />)}
            </dl>
          )}
          <div className="mdc-main">
            {sentence && <Said own className="mdc-sentence" as="p" text={sentence} lang={lang} digits={digits} />}
            {note && <Said own className="mdc-note" as="p" text={note} lang={lang} digits={digits} />}
            {card.check === 7 && actions?.choices}
            {card.check === 4 && <Week days={card.vars.days} asked={card.vars.date} better={card.vars.better} lang={lang} digits={digits} onDay={actions?.day} />}
            {card.check === 8 && card.vars.clock && <Clocks label={saidBy(card.why.line_id, lang, name)} said={card.vars.said} clock={card.vars.clock} lang={lang} digits={digits} />}
            {card.check === 9 && deal}
            <Proofs proofs={card.proof} lang={lang} digits={digits} action={actions?.proof} />
          </div>
        </div>
      )}
    </div>
  );
}

function Value({ side: { label, value, words, under }, lang, digits, now }: { side: Side; lang: WindowLang; digits?: Digits; now: boolean }) {
  return (
    <div className="mdc-side" data-now={now ? "" : undefined} data-words={words ? "" : undefined}>
      <dt><Said own className="mdc-small" text={label} lang={lang} /></dt>
      <dd><Said own className="mdc-value" text={value} lang={lang} digits={digits} /></dd>
      {under && <dd><Said own className="mdc-small mdc-under" text={under} lang={lang} digits={digits} /></dd>}
    </div>
  );
}

type DayOff = Extract<CheckCard, { check: 4 }>["vars"];

/** The seven days around the day: which are off, and which one is better. */
function Week({ days, asked, better, lang, digits, onDay }: { days: DayOff["days"]; asked: string; better?: string; lang: WindowLang; digits?: Digits; onDay?: (date: string) => void }) {
  if (!days?.length) return null;
  return (
    <ol className="mdc-week">
      {days.slice(0, 7).map(({ date, off }) => {
        const [name, number] = (dayText(date, lang, { short: true }) ?? "").split(" ");
        if (!number) return null;
        const good = !off && date === better;
        const says = (
          <>
            <Said own className="mdc-small" text={name} lang={lang} />{" "}
            <Said own className="mdc-day-number" text={number} lang={lang} digits={digits} />{" "}
            {/* Its row stays when there is nothing to say, so the numbers stand on one line. */}
            <Said own className="mdc-small" text={off ? word("card.isOff", lang) : good ? word("card.isGood", lang) : "\u00A0"} lang={lang} />
          </>
        );
        // Its name begins with what stands on it, with the same spaces, so "click Tue 23" finds it.
        const pick = [[name, digits === "local" ? localDigits(number, langProps(lang)["data-face"]) : number, good && word("card.isGood", lang)].filter(Boolean).join(" "), word("card.pickDay", lang, { day: dayText(date, lang) ?? "" })].join(lang === "en" ? ", " : "، ");
        const look = { className: "mdc-day", "data-off": off ? "" : undefined, "data-good": good ? "" : undefined, "data-asked": date === asked ? "" : undefined };
        return (
          <li key={date}>
            {onDay && !off ? <button type="button" {...look} aria-pressed={good} aria-label={pick} onClick={() => onDay(date)}>{says}</button> : <div {...look}>{says}</div>}
          </li>
        );
      })}
    </ol>
  );
}

type Clock = NonNullable<Extract<CheckCard, { check: 8 }>["vars"]["clock"]>;

/** What was said, and the same moment on both clocks. */
function Clocks({ label, said, clock, lang, digits }: { label: string; said: string; clock: Clock; lang: WindowLang; digits?: Digits }) {
  const tiles = (["me", "them"] as const).flatMap((side) => {
    const { time, ...place } = clockOf(clock[side], clock[side === "me" ? "them" : "me"], lang);
    return time ? [{ side, time, ...place }] : [];
  });
  return (
    <dl className="mdc-tiles">
      <div className="mdc-tile"><dt><Said own className="mdc-small" text={label} lang={lang} /></dt><dd><Said className="mdc-tile-value" text={said} lang="" /></dd></div>
      {tiles.map(({ side, city, inLang, time, day }) => (
        <div key={side} className="mdc-tile" data-them={side === "them" ? "" : undefined}>
          <dt><Said own className="mdc-small" text={city} lang={inLang ? lang : ""} /></dt>
          <dd><Said own className="mdc-tile-value" text={time} lang={lang} digits={digits} />{day && <Said own className="mdc-small" text={day} lang={lang} digits={digits} />}</dd>
        </div>
      ))}
    </dl>
  );
}
