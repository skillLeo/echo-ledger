// "Listen again" by hand: a quiet button in the place of the small note, on the line a person points at or reaches with the
// keyboard. It sends a wish and nothing else. Without <AgainProvider> (the web page, which only reads) there is none.
import { createContext, useContext, useEffect, useRef, useState, type KeyboardEvent } from "react";
import type { PaintedLine, Row } from "../CaptionLine";
import { langProps } from "../bidi";
import { Drawn } from "../frame/icons";
import { menuProps } from "../frame/menuText";
import { useCallState } from "../store/hooks";
import type { Fact, TextRange } from "../store/events";
import type { StoredLine } from "../store/lineStore";
import { word } from "../words";
import { placeAt } from "./pressed";
import { canAskAgain, isListening, STILL_HEARD_MS, standsBeside, wordsOf } from "./rule";
import "./again.css";

export interface Again {
  /** `line.listen_again` of the contract. `at`: a place in the line's shown text; without it the core chooses. */
  ask: (line_id: string, at?: TextRange) => void;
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

const textOf = (row: Row | undefined) => row?.segments.map(({ text }) => text).join("");

/** Of all buttons of a column only the newest is a stop of the Tab key; the arrow keys go on from there. */
function oneStop(box: Element | null | undefined) {
  const all = [...(box?.querySelectorAll<HTMLElement>(".mdg-again") ?? [])];
  const here = all.find((button) => button === document.activeElement) ?? all[all.length - 1];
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
  const call = useCallState();
  const button = useRef<HTMLButtonElement>(null);
  const [asked, setAsked] = useState(false);
  const [, setTooOld] = useState(false);
  const { record } = line;
  const { id, start_ms } = record;
  const listening = isListening(record);
  const can = canAskAgain(line, painted.note, call, again.now(), again.older);

  // The wish has arrived, or nothing has answered.
  useEffect(() => {
    if (!asked) return;
    if (listening) return setAsked(false);
    const end = setTimeout(() => setAsked(false), PRESS_AGAIN_MS);
    return () => clearTimeout(end);
  }, [asked, listening]);

  // The button goes when the line is too old, also when no message comes.
  useEffect(() => {
    if (!can || again.older) return;
    const end = setTimeout(() => setTooOld((n) => !n), Math.max(0, start_ms + STILL_HEARD_MS - again.now()) + 50);
    return () => clearTimeout(end);
  }, [again, can, start_ms]);

  useEffect(() => {
    const box = button.current?.closest(".mdb-box");
    oneStop(box);
    return () => void oneStop(box);
  }, [can]);

  const ask = (at?: TextRange) => {
    // Asked at the moment of the press: the sound may have gone since the line was drawn.
    if (asked || !canAskAgain(line, painted.note, call, again.now(), again.older)) return;
    setAsked(true);
    again.ask(id, at);
  };
  const press = useRef(ask);
  useEffect(() => void (press.current = ask));

  // A press on a word means that word. The words belong to the caption line, so it is listened to from here.
  useEffect(() => {
    const here = can ? button.current?.closest<HTMLElement>(".mdw-line") : null;
    if (!here) return;
    const spokenIsBig = textOf(painted.big) === record.shown.text;
    const facts = record.facts as Fact[];
    const onClick = ({ target, clientX: x, clientY: y }: MouseEvent) => {
      const row = (target as Element).closest(".mdw-big, .mdw-small");
      // Words that were marked to be copied were not pressed, and where a press opens the whole line it does only that.
      if (!row || here.dataset.opens !== undefined || window.getSelection()?.isCollapsed === false) return;
      if (row.classList.contains("mdw-big") === spokenIsBig) {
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
    here.dataset.again = spokenIsBig ? "big" : "small";
    return () => {
      here.removeEventListener("click", onClick);
      delete here.dataset.again;
    };
  }, [can, painted, record]);

  if (!can) return null;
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
  const { uiLang } = painted;
  return (
    <span className="mdg-place" data-beside={standsBeside(painted.note) || undefined} {...menuProps(uiLang)}>
      {/* As wide as the note, in its letters: the button begins where the note ends. */}
      {standsBeside(painted.note) && <span className="mdg-note-room" {...langProps(uiLang)} data-words={word("line.notHeard", uiLang)} />}
      <button ref={button} type="button" className="mdg-again" aria-busy={asked || undefined} aria-label={word("again.askFor", uiLang, { words: record.shown.text })} onKeyDown={onKeyDown} onClick={() => ask()}>
        <Drawn d={EAR} name="listen-again" className="mdg-icon" />
        <span>{word("again.ask", uiLang)}</span>
      </button>
    </span>
  );
}
