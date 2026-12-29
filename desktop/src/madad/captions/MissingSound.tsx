// Where the computer lost the other side's sound for some seconds: a row of its own between two lines, with the length, so that
// nobody takes the place for a silence. Which places these are says the core (`missing` in call.state).
// And the place from which a simpler translator goes on alone (`translator_used_up_ms`): one calm sentence, at one place at a time.
import { localDigits, langProps } from "../bidi";
import type { CallState, MissingSound } from "../store/events";
import type { ListName, LineStore } from "../store/lineStore";
import { word, type WindowLang } from "../words";
import { CaptionIcon } from "./icons";

const NONE: readonly MissingSound[] = [];

export interface Simpler {
  side: "both";
  start_ms: number;
  isSimpler: true;
}

/** Where a simpler translator goes on alone, in a column with translations. */
export const simplerIn = (call: CallState | undefined, list: ListName, rows?: string): Simpler | undefined =>
  call?.translator_used_up_ms === undefined || list === "me" || rows === "spoken" ? undefined : { side: "both", start_ms: call.translator_used_up_ms, isSimpler: true };

/** Everything that stands between the lines of a column, in its order. */
export function betweenIn(call: CallState | undefined, list: ListName, rows?: string): readonly (MissingSound | Simpler)[] {
  const [missing, simpler] = [missingIn(call?.missing, list), simplerIn(call, list, rows)];
  return simpler ? [...missing, simpler].sort((a, b) => a.start_ms - b.start_ms) : missing;
}

/** "The computer's sound was missing for 8 seconds". One that is only as long as it can be is never told too short. */
export function missingWords({ start_ms, end_ms, maybe }: MissingSound, uiLang: WindowLang, local?: boolean): string {
  const seconds = (end_ms - start_ms) / 1000;
  const n = maybe ? Math.max(2, Math.ceil(seconds)) : Math.max(1, Math.round(seconds));
  const text = n === 1 ? word("missing.soundOne", uiLang) : word(maybe ? "missing.maybe" : "missing.sound", uiLang, { n });
  return local ? localDigits(text, langProps(uiLang)["data-face"]) : text;
}

/** The places that belong to a column: in the one of a side only its own. */
export const missingIn = (all: readonly MissingSound[] | undefined, list: ListName): readonly MissingSound[] =>
  all?.length ? (list === "all" ? all : all.filter(({ side }) => side === list || (side === "both" && list === "them"))) : NONE;

/** Under which of these lines each place stands: the last one that began before it. Under "" stands what came before the first
 *  line of the call. A place whose line is not in the page is not drawn either. `ids`: every line of the column. */
export function missingUnder<T extends { start_ms: number }>(missing: readonly T[], ids: readonly string[], drawn: readonly string[], store: LineStore): ReadonlyMap<string, readonly T[]> {
  const under = new Map<string, T[]>();
  if (!missing.length) return under;
  const startOf = (id: string | undefined) => (id === undefined ? Infinity : (store.line(id)?.record.start_ms ?? Infinity));
  const put = (id: string, from: number, to: number) => {
    const here = missing.filter(({ start_ms }) => start_ms >= from && start_ms < to);
    if (here.length) under.set(id, here);
  };
  if (drawn[0] === ids[0]) put("", -Infinity, startOf(ids[0]));
  const first = Math.max(0, ids.indexOf(drawn[0]));
  drawn.forEach((id, i) => put(id, startOf(id), startOf(ids[first + i + 1])));
  return under;
}

export function MissingRow({ at, uiLang, local }: { at: MissingSound; uiLang: WindowLang; local?: boolean }) {
  return (
    <p className="mdb-missing" {...langProps(uiLang)}>
      <CaptionIcon name="noSound" />
      <span>{missingWords(at, uiLang, local)}</span>
    </p>
  );
}

export function SimplerRow({ uiLang }: { uiLang: WindowLang }) {
  return (
    <p className="mdb-missing mdb-simpler" {...langProps(uiLang)}>
      <span>{word("line.simpler", uiLang)}</span>
    </p>
  );
}
