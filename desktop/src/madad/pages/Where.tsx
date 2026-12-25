// Where the other side is: the days off and the time there depend on it. Only what our user says with a tap counts. A guess is a question,
// and it is asked once; what comes of the answer is outside.
import { useEffect, useState } from "react";
import { timeText } from "../cards";
import { FrameIcon } from "../frame/icons";
import { word, type WindowLang, type WordKey } from "../words";
import { Act } from "./Act";
import type { Place } from "./data";
import { Words } from "./Words";

/** The time of day in another place, "16:20". Nothing for a time zone this computer does not know. */
export function clockIn(tz: string, now: number): string | undefined {
  try {
    return new Intl.DateTimeFormat("en-GB", { timeZone: tz, hour: "2-digit", minute: "2-digit", hourCycle: "h23" }).format(now);
  } catch {
    return undefined;
  }
}

/** Changes with each minute of the clock. */
function useMinute(): number {
  const [now, setNow] = useState(Date.now);
  useEffect(() => {
    const next = setTimeout(() => setNow(Date.now()), 60_000 - (Date.now() % 60_000));
    return () => clearTimeout(next);
  }, [now]);
  return now;
}

/** "Karachi, 4:20 PM there". */
export function There({ lang, place, tz }: { lang: WindowLang; place: string; tz?: string }) {
  const now = useMinute();
  const time = tz && timeText(clockIn(tz, now) ?? "", lang);
  return <span className="mdp-there"><FrameIcon name="clock" /><span><Words lang={lang}>{time ? word("before.there", lang, { place, time }) : place}</Words></span></span>;
}

export interface WhereAskProps {
  lang: WindowLang;
  name: string;
  /** What the phone number or an earlier file lets us think. */
  guess?: Place;
  /** The places with this name, the likeliest first. Null: nobody can look one up yet. */
  find: ((typed: string) => readonly Place[]) | null;
  /** The id of the place, or "never ask for this person again". */
  onWhere: (answer: { place: string } | "skip") => void;
}

/** So many places stand under the field. */
const FOUND = 5;

export function WhereAsk({ lang, name, guess, find, onWhere }: WhereAskProps) {
  const [choosing, setChoosing] = useState(!guess);
  const [typed, setTyped] = useState("");
  const w = (key: WordKey, fill?: Record<string, string>) => word(key, lang, fill);
  // Nothing to say yes to and nothing to look for: then there is no question.
  if (!guess && !find) return null;
  const asks = guess ? w("before.whereIs", { name, place: guess.name }) : w("before.whereAny", { name });
  const words = typed.trim();
  const found = words && find ? find(words).slice(0, FOUND) : [];
  return (
    <section className="mdp-where" aria-label={asks}>
      <FrameIcon name="clock" />
      <span className="mdp-words"><strong><Words lang={lang}>{asks}</Words></strong><span className="mdp-quiet">{w("before.whereWhy")}</span></span>
      <span className="mdp-where-acts">
        {guess && <Act look="tint" onPress={() => onWhere({ place: guess.id })}>{w("before.whereYes")}</Act>}
        {!choosing && <Act look="outlined" reason={find ? null : w("after.notYet")} onPress={() => setChoosing(true)}>{w("before.whereOther")}</Act>}
        <Act look="quiet" onPress={() => onWhere("skip")}>{w("before.whereSkip")}</Act>
      </span>
      {choosing && (
        <span className="mdp-where-find">
          {/* It comes with a press on "Another place", so the keyboard goes on in it. Without a guess it stands there from the start and takes nothing. */}
          <input type="search" autoFocus={!!guess} autoComplete="off" aria-label={w("before.whereFind")} placeholder={w("before.whereFind")} dir={typed ? "auto" : undefined} value={typed} onChange={(e) => setTyped(e.target.value)} />
          {found.map((place) => <button key={place.id} type="button" className="mdp-where-place" onClick={() => onWhere({ place: place.id })}><Words lang={lang}>{place.name}</Words></button>)}
          {words && found.length === 0 && <span className="mdp-quiet" role="status">{w("before.whereNone", { name: words })}</span>}
        </span>
      )}
    </section>
  );
}
