// "Listen again" by hand: a quiet button in the place of the small note, on the line a person points at or reaches with the
// keyboard. Beside it, in a line that was cut, "Right: 15%": a press on the grey number names it, one tap on the button says it.
// Both send a wish and nothing else. Without <AgainProvider> (the web page, which only reads) there is none.
import { createContext, useContext, useEffect, useMemo, useRef, useState, type KeyboardEvent } from "react";
import type { PaintedLine, Row } from "../CaptionLine";
import { langProps } from "../bidi";
import { CaptionIcon } from "../captions/icons";
import { Said } from "../cards/Said";
import { Drawn } from "../frame/icons";
import { menuProps } from "../frame/menuText";
import { useCallState, useLineStore } from "../store/hooks";
import type { Fact, TextRange } from "../store/events";
import type { StoredLine } from "../store/lineStore";
import { word } from "../words";
import { placeAt } from "./pressed";
import { rightsOf, type Right } from "./right";
import { canAskAgain, isListening, STILL_HEARD_MS, standsBeside, wordsOf } from "./rule";
import "./again.css";

export interface Again {
  /** `line.listen_again` of the contract. `at`: a place in the line's shown text; without it the core chooses. */
  ask: (line_id: string, at?: TextRange) => void;
  /** `fact.pick` of the contract, for a value with one reading: our user says that it is right. */
  right: (line_id: string, fact_id: string) => void;
  /** The time of the call, also while nobody speaks. */
  now: () => number;
  /** Older lines too: the relay can hear them out of this app's own recording (`useHearsOlder` in older.ts). */
  older?: boolean;
}
const AgainContext = createContext<Again | null>(null);
export const AgainProvider = AgainContext.Provider;

/** Sound inside an arrow that goes back. */
const EAR = "M4 12a8 8 0 1 0 2.600-5.900M4 4.500v4h4M9.500 11v2M12 9.500v5M14.500 11v2";

/** When nothing answers a press for so long, it can be pressed again. */
export const PRESS_AGAIN_MS = 5000;

const NONE: readonly Right[] = [];

/** An older line keeps a number and its word together with a space that does not break (paintLine.ts): the same words, sign for sign. */
const sameSpaces = (text: string) => text.replace(/\u00A0/g, " ");
const textOf = (row: Row | undefined) => sameSpaces(row?.segments.map(({ text }) => text).join("") ?? "");

/** Of all buttons of a column only the newest is a stop of the Tab key; the arrow keys go on from there. It is one that asks
 *  again, if there is any: that makes nothing clear. */
function oneStop(box: Element | null | undefined) {
  const all = [...(box?.querySelectorAll<HTMLElement>(".mdg-again") ?? [])];
  const asks = all.filter((button) => !button.classList.contains("mdg-right"));
  const here = all.find((button) => button === document.activeElement) ?? asks[asks.length - 1] ?? all[all.length - 1];
  for (const button of all) button.tabIndex = button === here ? 0 : -1;
  return all;
}

interface AskAgainProps {
  line: StoredLine;
  painted: PaintedLine;
}

export function AskAgain(props: AskAgainProps) {
  const again = useContext(AgainContext);
  return again && <Ask again={again} {...props} />;
}

function Ask({ again, line, painted }: AskAgainProps & { again: Again }) {
  const store = useLineStore();
  const call = useCallState();
  const place = useRef<HTMLSpanElement>(null);
  const [asked, setAsked] = useState(false);
  /** The value that was pressed, or whose button has the keyboard: its button is the one that is seen. */
  const [chosen, choose] = useState<string>();
  /** The value of which our user has just said that it is right. */
  const [saying, setSaying] = useState<string>();
  const [, setTooOld] = useState(false);
  const { record } = line;
  const { id, start_ms } = record;
  const { uiLang, note } = painted;
  const listening = isListening(record);
  const rights = useMemo(() => rightsOf(line, call, uiLang), [line, call, uiLang]);
  const beside = standsBeside(note, rights.length > 0);
  const offered = note && !beside ? NONE : rights;
  const can = canAskAgain(line, note, call, again.now(), again.older, rights.length > 0);
  const pressed = offered.find(({ id }) => id === chosen);
  const seen = pressed ?? offered[0];

  // The wish has arrived, or nothing has answered.
  useEffect(() => {
    if (!asked) return;
    if (listening) return setAsked(false);
    const end = setTimeout(() => setAsked(false), PRESS_AGAIN_MS);
    return () => clearTimeout(end);
  }, [asked, listening]);

  // The record has answered, or nothing has.
  useEffect(() => {
    if (!saying) return;
    const end = setTimeout(() => setSaying(undefined), PRESS_AGAIN_MS);
    return () => clearTimeout(end);
  }, [saying]);

  // The offer stays where the number was pressed until the person goes on somewhere else.
  useEffect(() => {
    if (!chosen) return;
    const leave = (event: Event) => {
      if (event instanceof KeyboardEvent ? event.key === "Escape" : !place.current?.closest(".mdw-line")?.contains(event.target as Node)) choose(undefined);
    };
    // "focusin": the keyboard has gone on to something else.
    const ways = ["pointerdown", "keydown", "focusin"];
    for (const way of ways) document.addEventListener(way, leave);
    return () => {
      for (const way of ways) document.removeEventListener(way, leave);
    };
  }, [chosen]);

  // The button goes when the line is too old, also when no message comes.
  useEffect(() => {
    if (!can || again.older) return;
    const end = setTimeout(() => setTooOld((n) => !n), Math.max(0, start_ms + STILL_HEARD_MS - again.now()) + 50);
    return () => clearTimeout(end);
  }, [again, can, start_ms]);

  useEffect(() => {
    const box = place.current?.closest(".mdb-box");
    oneStop(box);
    return () => void oneStop(box);
  }, [can, offered]);

  const ask = (at?: TextRange) => {
    // Asked at the moment of the press: the sound may have gone since the line was drawn.
    if (asked || !canAskAgain(line, note, call, again.now(), again.older, rights.length > 0)) return;
    setAsked(true);
    again.ask(id, at);
  };
  const press = useRef(ask);
  useEffect(() => void (press.current = ask));

  const say = (fact_id: string) => {
    // The line as it is at the moment of the press: it may have gone, or another ear heard another number, and nothing of it is drawn yet.
    const now = store.line(id);
    if (saying === fact_id || !now || !rightsOf(now, store.call().state, uiLang).some((right) => right.id === fact_id)) return;
    setSaying(fact_id);
    again.right(id, fact_id);
  };

  // A press on a word means that word. The words belong to the caption line, so it is listened to from here.
  useEffect(() => {
    const here = can || offered.length ? place.current?.closest<HTMLElement>(".mdw-line") : null;
    if (!here) return;
    const spokenIsBig = textOf(painted.big) === sameSpaces(record.shown.text);
    const facts = record.facts as Fact[];
    const onClick = ({ target, clientX: x, clientY: y }: MouseEvent) => {
      const row = (target as Element).closest(".mdw-big, .mdw-small");
      // Words that were marked to be copied were not pressed, and where a press opens the whole line it does only that.
      if (!row || here.dataset.opens !== undefined || window.getSelection()?.isCollapsed === false) return;
      const isSpoken = row.classList.contains("mdw-big") === spokenIsBig;
      const isPressed = (fact_id: string) => {
        const at = facts.find((fact) => fact.id === fact_id)?.[isSpoken ? "in_shown" : "in_translation"];
        return at && placeAt(row, [at], x, y);
      };
      // It is not heard again at once: the person first says what they want.
      const right = offered.find(({ covers }) => covers.some(isPressed));
      if (right) return choose(right.id);
      if (!can) return;
      if (isSpoken) {
        const places = [...facts.flatMap(({ in_shown }) => (in_shown ? [in_shown] : [])), ...wordsOf(record.shown.text)];
        const at = placeAt(row, places, x, y);
        if (at) press.current(at);
        return;
      }
      // A translated word has no place in what was said, a value has.
      const fact = facts.find(({ in_shown, in_translation: at }) => in_shown && at && placeAt(row, [at], x, y));
      if (fact) press.current(fact.in_shown);
    };
    here.addEventListener("click", onClick);
    if (can) here.dataset.again = spokenIsBig ? "big" : "small";
    if (offered.length) here.dataset.rights = "";
    return () => {
      here.removeEventListener("click", onClick);
      delete here.dataset.again;
      delete here.dataset.rights;
    };
  }, [can, offered, painted, record]);

  if (!can && !seen) return null;
  const onKeyDown = (event: KeyboardEvent<HTMLButtonElement>) => {
    const step = { ArrowUp: -1, ArrowDown: 1 }[event.key];
    if (!step) return;
    const all = oneStop(event.currentTarget.closest(".mdb-box"));
    const next = all[all.indexOf(event.currentTarget) + step];
    // Past the last button the key belongs to the box again: it scrolls, or opens the whole line.
    if (!next) return;
    event.preventDefault();
    next.focus();
    oneStop(next.closest(".mdb-box"));
  };
  // A value that was pressed is what is heard again, and what the button is named with.
  const places = record.facts.flatMap(({ id, in_shown }) => (pressed?.covers.includes(id) ? [in_shown] : []));
  const at: TextRange | undefined = places.length ? [Math.min(...places.map(([from]) => from)), Math.max(...places.map(([, to]) => to))] : undefined;
  return (
    <span ref={place} className="mdg-place" data-beside={beside || undefined} data-rights={seen && ""} data-pinned={pressed && ""} {...menuProps(uiLang)}>
      {/* As wide as the note, in its letters: the button begins where the note ends. */}
      {beside && <span className="mdg-note-room" {...langProps(uiLang)} data-words={word(note!.kind === "notChecked" ? "line.notChecked" : "line.notHeard", uiLang)} />}
      {can && (
        <button type="button" className="mdg-again" aria-busy={asked || undefined} aria-label={word("again.askFor", uiLang, { words: at ? record.shown.text.slice(...at) : record.shown.text })} onKeyDown={onKeyDown} onClick={() => ask(at)}>
          <Drawn d={EAR} name="listen-again" className="mdg-icon" />
          <span>{word("again.ask", uiLang)}</span>
        </button>
      )}
      {offered.map(({ id: fact_id, text }) => (
        <button key={fact_id} type="button" className="mdg-again mdg-right" data-seen={fact_id === seen?.id ? "" : undefined} aria-busy={saying === fact_id || undefined} onKeyDown={onKeyDown} onFocus={() => choose(fact_id)} onClick={() => say(fact_id)}>
          <CaptionIcon name="check" />
          <Said text={word("again.right", uiLang, { value: text })} lang={uiLang} digits={painted.localDigits ? "local" : "latin"} own />
        </button>
      ))}
    </span>
  );
}
