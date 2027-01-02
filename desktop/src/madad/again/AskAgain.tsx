// "Listen again" by hand: a quiet button in the place of the small note, on the line a person points at or reaches with the
// keyboard. Beside it, in a line that was cut, "Right: 15%": a press on the grey number names it, one tap on the button says it.
// Both send a wish and nothing else. "Ask again" stands behind them on a line of the other side that stays unclear: it opens a ready
// sentence to read out or to copy (askThem.ts), and sends nothing at all. A press on a word that is no value offers "Add this name" beside "Listen again" (AddName.tsx): one
// menu for all that a person can do with a word. Without <AgainProvider> there is none. The web page, which only reads, gives one without
// a way to send: there only "Ask again" is offered.
import { createContext, useCallback, useContext, useEffect, useLayoutEffect, useMemo, useRef, useState, useSyncExternalStore, type ComponentProps, type KeyboardEvent, type ReactNode } from "react";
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
import { AddName, type Adds } from "./AddName";
import { AskCard } from "./AskCard";
import { askThem } from "./askThem";
import { placeAt } from "./pressed";
import { rightsOf, type Right } from "./right";
import { askStandsBeside, canAddName, canAskAgain, isListening, isName, STILL_HEARD_MS, standsBeside, wordsOf } from "./rule";
import "./again.css";

export interface Again {
  /** `line.listen_again` of the contract. `at`: a place in the line's shown text; without it the core chooses. */
  ask?: (line_id: string, at?: TextRange) => void;
  /** `fact.pick` of the contract, for a value with one reading: our user says that it is right. */
  right?: (line_id: string, fact_id: string) => void;
  /** The time of the call, also while nobody speaks. */
  now: () => number;
  /** Older lines too: the relay can hear them out of this app's own recording (`useHearsOlder` in older.ts). */
  older?: boolean;
  /** "Add this name". Without it no word offers it, and a press on a word asks for that word at once. */
  add?: Adds;
}
const AgainContext = createContext<Again | null>(null);

/** What stands over the lines: the card in which a name is written, or the sentence for the other side. */
type Card = ({ is: "name" } & ComponentProps<typeof AddName>) | ({ is: "ask" } & ComponentProps<typeof AskCard>);
const CardContext = createContext<(card?: Card) => void>(() => {});

/** The card stands here and not in its line: where only the last line is seen, that one goes while the person still writes. */
export function AgainProvider({ value, children }: { value: Again | null; children?: ReactNode }) {
  const [card, open] = useState<Card>();
  return (
    <AgainContext.Provider value={value}>
      <CardContext.Provider value={open}>{children}</CardContext.Provider>
      {card?.is === "name" && <AddName {...card} onClose={(added) => { open(undefined); card.onClose(added); }} />}
      {card?.is === "ask" && <AskCard {...card} onClose={() => { open(undefined); card.onClose(); }} />}
    </AgainContext.Provider>
  );
}

/** For the captions: the card goes with them, and not with one of their lines. */
export function useCardGoesToo() {
  const open = useContext(CardContext);
  useEffect(() => () => open(undefined), [open]);
}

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
  const all = [...(box?.querySelectorAll<HTMLElement>(".mdg-again, .mdg-name") ?? [])];
  const asks = all.filter((button) => !button.matches(".mdg-right, .mdg-name, .mdg-ask"));
  const here = all.find((button) => button === document.activeElement) ?? asks[asks.length - 1] ?? all[all.length - 1];
  for (const button of all) button.tabIndex = button === here ? 0 : -1;
  return all;
}

/** Whether this is the last thing the other side said. Draws again only when that changes. The function says how it is at this moment. */
function useIsTheirNewest(id: string): [boolean, () => boolean] {
  const store = useLineStore();
  const { subscribe, ids } = store.lists.them;
  const now = useCallback(() => {
    const all = ids();
    let at = all.length - 1;
    // One that was taken back keeps its place for a while, and nobody said it.
    while (at >= 0 && store.line(all[at])?.gone) at -= 1;
    return all[at] === id;
  }, [store, ids, id]);
  return [useSyncExternalStore(subscribe, now), now];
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
  /** The word that was pressed and is no value: as it stands there, and its place in what was said. */
  const [named, setNamed] = useState<{ text: string; at?: TextRange }>();
  const [writes, setWrites] = useState(false);
  const openCard = useContext(CardContext);
  const nameButton = useRef<HTMLSpanElement>(null);
  const { record } = line;
  const { id, start_ms } = record;
  const { uiLang, note } = painted;
  const listening = isListening(record);
  const rights = useMemo(() => (again.right ? rightsOf(line, call, uiLang) : NONE), [line, call, uiLang, again.right]);
  const [isTheirNewest, newestNow] = useIsTheirNewest(id);
  const sentence = useMemo(() => askThem(line, call, isTheirNewest, uiLang), [line, call, isTheirNewest, uiLang]);
  const asksThem = sentence && (!note || askStandsBeside(note)) ? sentence : undefined;
  const askButton = useRef<HTMLSpanElement>(null);
  const [asking, setAsking] = useState(false);
  const sayBeside = standsBeside(note, rights.length > 0);
  const beside = sayBeside || (note !== undefined && asksThem !== undefined);
  const offered = note && !sayBeside ? NONE : rights;
  const mayAsk = () => again.ask !== undefined && canAskAgain(line, note, call, again.now(), again.older, rights.length > 0 || asksThem !== undefined);
  const can = mayAsk();
  const adds = again.add && canAddName(line, call) ? again.add : undefined;
  const pressed = offered.find(({ id }) => id === chosen);
  const seen = named ? undefined : pressed ?? offered[0];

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
    // While the name is written, its card says when it goes.
    if ((!chosen && !named) || writes) return;
    const leave = (event: Event) => {
      // The card with the field belongs to the word, though it stands outside of the line. It takes the keyboard before this ends.
      if ((event.target as Element).closest?.(".mdg-over")) return;
      if (event instanceof KeyboardEvent ? event.key === "Escape" : !place.current?.closest(".mdw-line")?.contains(event.target as Node)) {
        choose(undefined);
        setNamed(undefined);
      }
    };
    // "focusin": the keyboard has gone on to something else.
    const ways = ["pointerdown", "keydown", "focusin"];
    for (const way of ways) document.addEventListener(way, leave);
    return () => {
      for (const way of ways) document.removeEventListener(way, leave);
    };
  }, [chosen, named, writes]);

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
  }, [can, offered, adds === undefined, asksThem === undefined]);

  // An open question ends where "Ask again" begins: the note gives way, and nothing lies on it.
  const askedNote = note?.kind === "ask" && asksThem ? note : undefined;
  useLayoutEffect(() => {
    const button = askButton.current?.querySelector("button");
    const question = place.current?.parentElement?.querySelector<HTMLElement>(":scope > .mdw-note--ask");
    if (!askedNote || !button || !question) return;
    const fit = () => question.style.setProperty("--mdg-ask-wide", `${button.offsetWidth}px`);
    fit();
    // In a narrow list the button is only its sign.
    const watch = typeof ResizeObserver === "undefined" ? undefined : new ResizeObserver(fit);
    watch?.observe(button);
    return () => {
      watch?.disconnect();
      question.style.removeProperty("--mdg-ask-wide");
    };
  }, [askedNote, named === undefined, uiLang]);

  const ask = (at?: TextRange) => {
    // Asked at the moment of the press: the sound may have gone since the line was drawn.
    if (asked || !mayAsk()) return;
    setAsked(true);
    again.ask?.(id, at);
  };
  const press = useRef(ask);
  useEffect(() => void (press.current = ask));

  const say = (fact_id: string) => {
    // The line as it is at the moment of the press: it may have gone, or another ear heard another number, and nothing of it is drawn yet.
    const now = store.line(id);
    if (saying === fact_id || !now || !rightsOf(now, store.call().state, uiLang).some((right) => right.id === fact_id)) return;
    setSaying(fact_id);
    again.right?.(id, fact_id);
  };

  // A press on a word means that word. The words belong to the caption line, so it is listened to from here.
  useEffect(() => {
    const here = can || offered.length || adds ? place.current?.closest<HTMLElement>(".mdw-line") : null;
    if (!here) return;
    const spokenIsBig = textOf(painted.big) === sameSpaces(record.shown.text);
    const facts = record.facts as Fact[];
    /** A word that can be a name is offered as one. */
    const offers = (text: string, at?: TextRange) => {
      if (!adds || !isName(text)) return false;
      choose(undefined);
      setNamed({ text, at });
      return true;
    };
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
      if (right) {
        setNamed(undefined);
        return choose(right.id);
      }
      if (isSpoken) {
        const values = facts.flatMap(({ in_shown }) => (in_shown ? [in_shown] : []));
        const at = placeAt(row, [...values, ...wordsOf(record.shown.text)], x, y);
        if (at && (values.includes(at) || !offers(record.shown.text.slice(...at), at)) && can) press.current(at);
        return;
      }
      // A translated word has no place in what was said, a value has.
      const fact = facts.find(({ in_shown, in_translation: at }) => in_shown && at && placeAt(row, [at], x, y));
      if (fact) return can ? press.current(fact.in_shown) : undefined;
      const { text } = record.translation ?? { text: "" };
      const at = placeAt(row, wordsOf(text), x, y);
      if (at) offers(text.slice(...at));
    };
    here.addEventListener("click", onClick);
    if (can) here.dataset.again = spokenIsBig ? "big" : "small";
    if (offered.length) here.dataset.rights = "";
    if (adds) here.dataset.names = "";
    // The sign of the mouse says which words can be pressed (pointers.css). Where a press opens the whole line, the line says it.
    const pressed = [can && (spokenIsBig ? ".mdw-big" : ".mdw-small, .mdw-w[data-look]"), offered.length > 0 && ".mdw-w[data-look=not_checked]", adds && ".mdw-big, .mdw-small"];
    const words = here.dataset.opens === undefined ? [...here.querySelectorAll<HTMLElement>(pressed.filter(Boolean).join())] : [];
    for (const one of words) one.dataset.ptr = "click";
    return () => {
      for (const one of words) delete one.dataset.ptr;
      here.removeEventListener("click", onClick);
      delete here.dataset.again;
      delete here.dataset.rights;
      delete here.dataset.names;
    };
  }, [can, offered, painted, record, adds === undefined]);

  const write = (to: Adds) => {
    setWrites(true);
    openCard({
      is: "name", lang: uiLang, said: named?.text ?? "", adds: to, localDigits: painted.localDigits, from: nameButton,
      onClose: (added) => {
        setWrites(false);
        if (added) setNamed(undefined);
      },
    });
  };

  const showSentence = () => {
    // The line as it is at the moment of the press: what is clear now, or was taken back, is not asked for any more.
    const now = store.line(id);
    const says = now && askThem(now, store.call().state, newestNow(), uiLang);
    // A newer line that is not drawn yet can make it another question than the one in the note beside it.
    if (!says || says.text !== askThem(now, store.call().state, isTheirNewest, uiLang)?.text) return;
    setAsking(true);
    openCard({ is: "ask", lang: uiLang, says, from: askButton, onClose: () => setAsking(false) });
  };

  if (!can && !seen && !adds && !asksThem) return null;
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
  const at: TextRange | undefined = named ? named.at : places.length ? [Math.min(...places.map(([from]) => from)), Math.max(...places.map(([, to]) => to))] : undefined;
  return (
    <span ref={place} className="mdg-place" data-beside={beside || undefined} data-rights={seen && ""} data-pinned={pressed || named ? "" : undefined} data-over={named && note && !beside ? "" : undefined} {...menuProps(uiLang)}>
      {/* As wide as the note, in its letters: the button begins where the note ends. */}
      {beside && <span className="mdg-note-room" {...langProps(uiLang)} data-signed={note!.kind === "ask" ? "" : undefined} data-words={note!.kind === "ask" ? `${word("line.ask", uiLang)} ${note!.question}` : word(note!.kind === "notChecked" ? "line.notChecked" : "line.notHeard", uiLang)} />}
      {can && (
        <button type="button" className="mdg-again" aria-busy={asked || undefined} aria-label={word("again.askFor", uiLang, { words: at ? record.shown.text.slice(...at) : record.shown.text })} onKeyDown={onKeyDown} onClick={() => ask(at)}>
          <Drawn d={EAR} name="listen-again" className="mdg-icon" />
          <span>{word("again.ask", uiLang)}</span>
        </button>
      )}
      {offered.map(({ id: fact_id, text }) => (
        <button key={fact_id} type="button" className="mdg-again mdg-right" data-seen={fact_id === seen?.id ? "" : undefined} aria-busy={saying === fact_id || undefined} onKeyDown={onKeyDown} onFocus={() => { setNamed(undefined); choose(fact_id); }} onClick={() => say(fact_id)}>
          <CaptionIcon name="check" />
          <Said text={word("again.right", uiLang, { value: text })} lang={uiLang} digits={painted.localDigits ? "local" : "latin"} own />
        </button>
      ))}
      {asksThem && !named && (
        <span ref={askButton} className="mdg-ask-of">
          <button type="button" className="mdg-again mdg-ask" data-stays={note && note.kind !== "notHeard" ? "" : undefined} aria-haspopup="dialog" aria-expanded={asking} aria-label={word("again.askThem", uiLang)} onKeyDown={onKeyDown} onClick={showSentence}>
            <CaptionIcon name="ask" />
            <span>{word("again.askThem", uiLang)}</span>
          </button>
        </span>
      )}
      {adds && (
        <span ref={nameButton} className="mdg-name-of">
          <button type="button" className="mdg-name" data-seen={named && ""} aria-haspopup="dialog" aria-expanded={writes} aria-label={named ? word("names.offer", uiLang, { name: named.text }) : word("names.empty", uiLang)} onKeyDown={onKeyDown} onClick={() => write(adds)}>
            <CaptionIcon name="person" />
            {named ? <Said text={word("names.offer", uiLang, { name: named.text })} lang={uiLang} digits={painted.localDigits ? "local" : "latin"} own /> : <span>{word("names.empty", uiLang)}</span>}
          </button>
        </span>
      )}
    </span>
  );
}
