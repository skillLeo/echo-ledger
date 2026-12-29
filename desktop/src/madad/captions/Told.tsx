// What people who listen to the screen are told: each sentence once, as soon as no word of it will change any more, and
// once more when listening again put another number, date, name or "not" into it. This looks at the lines of the call and
// not at those that are drawn: a line may be corrected long after it left the page.
import { useEffect, useRef } from "react";
import { langProps } from "../bidi";
import { useLineStore } from "../store/hooks";
import { columnOf, type LineStore, type Moment, type StoredLine } from "../store/lineStore";
import { bigWords, readsSpoken } from "../store/paintLine";
import { word } from "../words";
import type { BoxView } from "./Column";
import { missingWords, simplerIn } from "./MissingSound";
import { nameOf } from "./people";

/** Sentences that a screen reader may still be reading. */
const TOLD = 4;

const isMoving = ({ record }: StoredLine) => record.state === "moving" || record.translation?.state === "moving";

/** What was corrected after the line was told: what was heard, or only the translation. */
export type Corrected = boolean | "translation";

/** Calls `tell` for each line that is finished, and again for one that was corrected after that. Whoever opens the window
 *  late does not hear the whole call again: a line that was finished by then is only told when it is corrected.
 *  `forget`: this line was taken back, or without an id: another call began. Nothing of it may be read any more. */
export function followLines(store: LineStore, tell: (line: StoredLine, isCorrected: Corrected) => void, forget: (id?: string) => void): () => void {
  const newest = () => {
    const ids = store.lists.all.ids();
    return ids.length ? store.line(ids[ids.length - 1])!.record.start_ms : undefined;
  };
  const known = new Set<string>();
  /** Finished before the window opened: what began until then. */
  let opened = newest();
  /** Not told yet. Says whether it was told before with other words. */
  const waits = new Map<string, Corrected>();
  /** What stood in a translation before, as far as it is known here. */
  const wases = new Map<string, string | undefined>();
  const seen = new WeakSet<Moment>();
  const look = (id: string) => {
    const line = store.line(id);
    if (!line || line.gone) {
      waits.delete(id);
      if (!line) {
        known.delete(id);
        wases.delete(id);
      }
      forget(id);
      return;
    }
    if (!known.has(id) && (isMoving(line) || line.record.start_ms > opened!)) waits.set(id, false);
    // Not told yet: then it is told once, with the right words.
    if (known.has(id) && line.record.translation?.was !== wases.get(id) && !waits.has(id)) waits.set(id, "translation");
    known.add(id);
    wases.set(id, line.record.translation?.was);
    for (const moment of line.moments ?? []) {
      if (moment.kind !== "corrected" || seen.has(moment)) continue;
      seen.add(moment);
      if (waits.get(id) !== false) waits.set(id, true);
    }
    const isCorrected = waits.get(id);
    if (isCorrected === undefined || isMoving(line)) return;
    waits.delete(id);
    tell(line, isCorrected);
  };
  let call = store.callId();
  store.lists.all.ids().forEach(look);
  return store.subscribeLines((ids) => {
    if (store.callId() !== call) {
      // Its lines count from 0 again, and may have the same ids.
      call = store.callId();
      opened = undefined;
      known.clear();
      wases.clear();
      waits.clear();
      forget();
    }
    opened ??= newest();
    ids.forEach(look);
  });
}

function add(log: HTMLElement | null, p: HTMLElement) {
  log?.append(p);
  while (log && log.children.length > TOLD) log.firstElementChild!.remove();
}

export function Told({ view }: { view: BoxView }) {
  const store = useLineStore();
  const log = useRef<HTMLDivElement>(null);
  const now = useRef(view);
  useEffect(() => void (now.current = view), [view]);
  const { missing } = view.call ?? {};
  const isKnown = view.call !== undefined;
  /** The places without sound that were there when the window opened, or that were told, of this call. */
  const told = useRef<{ call?: string; upTo: number; simplerFrom?: number }>(undefined);
  const simplerFrom = simplerIn(view.call, "all", view.rows)?.start_ms;
  useEffect(() => {
    if (!isKnown) return;
    const [call, before] = [store.callId(), told.current];
    const [upTo, knows] = before?.call === call ? [before!.upTo, before!.simplerFrom] : [-1, undefined];
    // By its end: one that turns out to be longer takes the place of the one that was told.
    const fresh = (missing ?? []).filter(({ end_ms }) => end_ms > upTo);
    told.current = { call, upTo: Math.max(upTo, ...fresh.map(({ end_ms }) => end_ms)), simplerFrom: simplerFrom ?? knows };
    if (!before) return;
    const { uiLang } = now.current;
    const news = [...fresh.map((one) => missingWords(one, uiLang)), ...(simplerFrom !== undefined && simplerFrom !== knows ? [word("line.simpler", uiLang)] : [])];
    for (const textContent of news) add(log.current, Object.assign(document.createElement("p"), { ...langProps(uiLang), textContent }));
  }, [store, isKnown, missing, simplerFrom]);
  useEffect(() => followLines(store, ({ record }, isCorrected) => {
    const { uiLang, call, myName } = now.current;
    // They read the words that were said, and those have not changed.
    if (isCorrected === "translation" && readsSpoken(record, now.current.rows)) return;
    const p = document.createElement("p");
    p.dataset.of = record.id;
    // A translation that kept the old number is not read out: then it is what was said.
    const isWrong = isCorrected && record.translation?.doubt?.length;
    const { lang, text } = bigWords(record, isWrong ? { call, rows: "spoken" } : now.current);
    const { lang: code, dir } = langProps(lang);
    if (isCorrected) {
      const name = columnOf(record) === "them" ? nameOf(record, call, uiLang, myName).name : undefined;
      const words = document.createElement("span");
      Object.assign(words, { lang: code, dir, textContent: text });
      p.append(`${name ? word("line.correctedOf", uiLang, { name }) : word("line.corrected", uiLang)} `, words);
    } else Object.assign(p, { lang: code, dir, textContent: text });
    add(log.current, p);
  }, (id) => {
    for (const p of [...(log.current?.children ?? [])] as HTMLElement[]) if (id === undefined || p.dataset.of === id) p.remove();
  }), [store]);
  return <div ref={log} className="mdb-told" role="log" />;
}
