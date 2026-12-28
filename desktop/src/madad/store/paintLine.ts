// One stored line as CaptionLine.tsx paints it. The text is only cut at the places the record gives, and each piece wears
// what the record says of it; no word or number is read, made or changed here.
import type { Look, Note, PaintedLine, Row, Segment } from "../CaptionLine";
import type { WindowLang } from "../words";
import type { CallState, Fact, FactState, LineRecord, TextRange } from "./events";
import { columnOf, RED, type StoredLine } from "./lineStore";

/** What the window knows about a line that its record does not. */
export interface LineView {
  uiLang: WindowLang;
  /** Whether checks run, and the language of each side for a line that does not say its own. */
  call?: CallState;
  /** Not the newest line of its list any more. */
  old?: boolean;
  /** The name before the small row of your own newest line. */
  hearsName?: string;
  /** The user points at the line, so an unsure word says "Not heard clearly". */
  pointed?: boolean;
  /** Which rows the user wants: `yours` only the big one in your language, `spoken` only the words that were said. */
  rows?: Rows;
  smallFirst?: boolean;
  localDigits?: boolean;
}
export type Rows = "both" | "yours" | "spoken";

/** What is read of a fact. A moving line gives only its state and its places. */
type SeenFact = Pick<Fact, "id" | "state" | "in_shown" | "in_translation"> & Partial<Pick<Fact, "kind" | "ref" | "value" | "missing" | "question">>;

interface Place {
  at: TextRange;
  wears: Omit<Segment, "text">;
}

/** A spoken sentence up to this long stands whole in the note about its translation. */
const SHORT = 40;
const WHITE: Place["wears"] = {};
const GREY: Place["wears"] = { look: "moving" };
const UNSEEN: Place["wears"] = { unseen: true };
const LOOKS: Record<FactState, Look> = { held: "held", clear: "clear", checking: "checking", ask: "ask", unsure: "unsure", not_checked: "not_checked" };

/** "Let us meet at 4:15 or 4:50?.": the sentence's own full stop behind an open question. One mark is enough while it stands. */
const secondStops = (text: string, places: Place[]): Place[] =>
  places.flatMap(({ at: [, end] }) => (/^[?؟][.۔]$/.test(text.slice(end - 1, end + 1)) ? [{ at: [end, end + 1], wears: UNSEEN } as Place] : []));

/** The text in pieces. Where places meet, the first one given is seen. The rest is white, and grey from the word behind
 *  `stable` on. */
function cut(text: string, given: Place[], stable: number): Segment[] {
  const places = [...secondStops(text, given), ...given];
  // Never before a space: in Inter it stands nearer to the full stop or comma before it, but only within one piece, so the
  // word behind it would move by a pixel each time this place goes on.
  const grey = stable + (/^\s*/.exec(text.slice(stable))?.[0].length ?? 0);
  const edges = [grey, text.length, ...places.flatMap(({ at }) => at)].filter((edge) => edge > 0 && edge <= text.length);
  const out: Segment[] = [];
  let from = 0;
  let before: Place["wears"] | undefined;
  for (const to of edges.sort((a, b) => a - b)) {
    if (to === from) continue;
    const wears = places.find(({ at }) => at[0] <= from && at[1] >= to)?.wears ?? (from >= grey ? GREY : WHITE);
    // A place stays one piece, whatever else begins or ends inside it.
    if (wears === before) out[out.length - 1].text += text.slice(from, to);
    else out.push({ text: text.slice(from, to), ...wears });
    before = wears;
    from = to;
  }
  return out;
}

/** A number and the words beside it stay in one row: "5,000 ريال", "5:10 PM", "January 14". Only in an older line: in the newest one a
 *  number that was read would go to the next row when its unit comes. Each space becomes one other sign, so every place stays. */
const together = (text: string, places: Place[]): string =>
  places.reduce((all, { at: [from, to] }) => all.slice(0, from) + all.slice(from, to).replace(/(\p{Nd}) /gu, "$1\u00A0").replace(/ (?=\p{Nd})/gu, "\u00A0") + all.slice(to), text);

/** An older record does not say what the side spoke when the line began: then it is what the side speaks now. */
const langOf = (record: LineRecord, call?: CallState) => record.lang ?? record.side_lang ?? call?.sides[columnOf(record)]?.lang ?? "";
/** Empty and settled: the line is in the reader's own language. */
const isOwnLang = ({ translation }: LineRecord) => translation?.state === "settled" && translation.text === "";
/** Theirs is read in the translation, yours in your own words. */
export const readsSpoken = (record: LineRecord, rows?: Rows) => columnOf(record) === "me" || !record.translation || isOwnLang(record) || rows === "spoken";

/** Two rows. An older line in the reader's own language keeps no place for a second one that never comes. */
const hasSecondRow = (record: LineRecord, { rows = "both", old }: Pick<LineView, "rows" | "old">) => rows === "both" && !(old && isOwnLang(record));
const seesTranslation = (record: LineRecord, view: Pick<LineView, "rows" | "old">) => !readsSpoken(record, view.rows) || hasSecondRow(record, view);
/** Whether the line says what stood there before. Where nobody sees its translation, nobody has read the old one either. */
export const saysWas = ({ record, was }: StoredLine, view: Pick<LineView, "rows" | "old">) => was !== undefined && !!record.translation && seesTranslation(record, view);

/** The words of the big row and their language, for whoever hears them. */
export function bigWords(record: LineRecord, { call, rows }: Pick<LineView, "call" | "rows">): { lang: string; text: string } {
  return readsSpoken(record, rows) ? { lang: langOf(record, call), text: record.shown.text } : record.translation!;
}

const made = new WeakMap<StoredLine, { key: string; painted: PaintedLine }>();

/** The line to paint. The same object as long as neither the line nor the way it is seen changed, so memo skips it. */
export function paintLine(line: StoredLine, view: LineView): PaintedLine {
  const { record, marks, moments = [] } = line;
  const { shown, translation } = record;
  const { uiLang, rows = "both", smallFirst, localDigits } = view;
  const side = columnOf(record);
  // Never said after all: nothing is painted for it.
  const facts = (record.facts as SeenFact[]).filter((fact) => fact.value !== null);
  const has = (state: FactState) => facts.some((fact) => fact.state === state);

  // Of the view only what this line shows, so that no other change of the view draws it again.
  const old = view.old || undefined;
  const lang = langOf(record, view.call);
  // Half a sentence says so also while nobody checks: "we agree" may have gone on with "but not now".
  const isCut = record.state !== "moving" && record.cut === true;
  const quiet = !isCut && has("not_checked") && (view.call?.checks === "paused" || view.call?.checks === "off");
  const pointed = !old && view.pointed === true && has("unsure");
  // Its words are big, and the second row keeps its place.
  const ownLang = isOwnLang(record);
  const hearsName = side === "me" && !old && !ownLang && rows === "both" ? view.hearsName : undefined;
  const key = JSON.stringify([uiLang, old, lang, quiet, pointed, hearsName, rows, smallFirst, localDigits]);
  const last = made.get(line);
  if (last?.key === key) return last.painted;

  const corrected = moments.flatMap((moment) => (moment.kind === "corrected" ? moment.fact_id : []));
  const better = moments.flatMap((moment) => (moment.kind === "soft" ? moment.at : []));
  const inDoubt = facts.filter((fact) => RED.has(fact.state));
  const inOrder = [...inDoubt, ...facts.filter((fact) => !inDoubt.includes(fact))];

  /** The places of the facts in one text. */
  const placesOf = (text: "shown" | "translation", grey: number): Place[] =>
    inOrder.flatMap((fact) => {
      const at = fact[`in_${text}`];
      if (!at) return [];
      const look = quiet && fact.state === "not_checked" ? "clear" : (LOOKS[fact.state] ?? "held");
      // Behind `stable` a translation still says what is about to change: the old value, so it wears nothing new.
      if (look === "clear" && at[1] > grey) return [{ at, wears: GREY }];
      const isThere = look === "clear" && !fact.missing?.includes(text);
      const wears = {
        // Also a clear fact is a piece of its own, so the letters around it do not move when its red line goes.
        look,
        mark: look === "clear" ? marks?.[fact.id] : undefined,
        // Only a name of the list has a `ref`, and only what was checked is known.
        known: (isThere && fact.state === "clear" && fact.kind === "name" && fact.ref !== undefined) || undefined,
        corrected: (isThere && corrected.includes(fact.id)) || undefined,
        soft: (text === "shown" && better.some(([from, to]) => from < at[1] && to > at[0])) || undefined,
      };
      return [{ at, wears }];
    });

  const spokenGrey = record.state === "moving" ? (shown.stable ?? 0) : Infinity;
  const inSpoken = placesOf("shown", spokenGrey);
  const spoken: Row = { lang, segments: cut(old ? together(shown.text, inSpoken) : shown.text, [...inSpoken, ...better.map((at) => ({ at, wears: { soft: true } }))], spokenGrey) };

  const doubts = translation?.doubt ?? [];
  const translatedGrey = translation?.state === "moving" ? (translation.stable ?? 0) : Infinity;
  const inTranslated = placesOf("translation", translatedGrey);
  const translated: Row | undefined = translation && {
    lang: translation.lang,
    segments: cut(old ? together(translation.text, inTranslated) : translation.text, [...doubts.map(({ at }): Place => ({ at, wears: { look: "unsure" } })), ...inTranslated], translatedGrey),
  };
  const isSpoken = readsSpoken(record, rows);
  const hasSmall = hasSecondRow(record, { rows, old });

  /** The small words under the newest line: what the user can do first, then what runs, then what to be careful with. */
  const noteOf = (): Note | undefined => {
    const question = facts.find((fact) => fact.state === "ask" && fact.question)?.question;
    if (question) return { kind: "ask", question: question.meaning?.lang === uiLang ? question.meaning.text : question.text };
    if (has("checking")) return { kind: "listening" };
    if (pointed) return { kind: "notHeard" };
    if (doubts.length && seesTranslation(record, { rows, old })) {
      const about = doubts.map(({ fact_id }) => facts.find((fact) => fact.id === fact_id)?.in_shown).find(Boolean);
      return { kind: "translation", value: about ? shown.text.slice(...about) : shown.text.length <= SHORT ? shown.text : undefined };
    }
    if ((isCut || has("not_checked")) && !quiet) return { kind: "notChecked" };

    const cleared = moments.filter((moment) => moment.kind === "cleared").pop();
    const fact = facts.find(({ id, state }) => id === cleared?.fact_id && state === "clear");
    if (!cleared || !fact) return undefined;
    if (!cleared.changed) return { kind: "clear" };
    // "Clear. Now 9,000": the new words of the big row. Nothing until that row has them, never the old ones.
    const at = isSpoken ? fact.in_shown : fact.in_translation;
    if (!at || fact.missing?.includes(isSpoken ? "shown" : "translation") || (!isSpoken && translation?.state !== "settled")) return undefined;
    return { kind: "clear", value: (isSpoken ? shown.text : translation!.text).slice(...at) };
  };

  const painted: PaintedLine = {
    side,
    old,
    gone: line.gone,
    uiLang,
    small: hasSmall ? (isSpoken ? translated : spoken) : undefined,
    big: isSpoken ? spoken : translated!,
    note: old ? undefined : noteOf(),
    // On older lines too: whoever has said the old words needs to know it, also when the talk went on.
    was: saysWas(line, { rows, old }) ? { lang: translation!.lang, segments: [{ text: line.was! }] } : undefined,
    hearsName,
    smallFirst,
    localDigits,
  };
  made.set(line, { key, painted });
  return painted;
}
