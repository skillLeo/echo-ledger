// "Add this name" (docs/MADAD_API.md, MX-44): the word as it was heard in a field, so the person can write it right, and one press puts
// it on the list of the person or project the call is with. It lies over the captions at one place while the lines go on under it, and
// no line that is there already is written anew.
import { useEffect, useLayoutEffect, useRef, useState, type FormEvent, type RefObject, type SyntheticEvent } from "react";
import { createPortal } from "react-dom";
import type { AddedName } from "../../lib/ipc";
import { CaptionIcon } from "../captions/icons";
import { Said } from "../cards/Said";
import { menuProps } from "../frame/menuText";
import { PopUp } from "../frame/PopUp";
import { useCallState } from "../store/hooks";
import { word, type WindowLang, type WordKey } from "../words";

export interface Adds {
  /** Whose list it goes to: the file the call is with now. Null: nobody was picked, so there is no list. */
  to: string | null;
  /** Gives the name as the list has it. A refusal says why in its `code`. */
  name: (name: string) => Promise<AddedName>;
}

/** So long the card says that the name is on the list. */
export const KNOWN_MS = 3000;
/** A name is no sentence. */
const LETTERS = 100;

const WHY: Record<string, WordKey> = { name_is_number: "names.number", validation_failed: "names.short", names_full: "names.full", not_picked: "names.person", call_over: "names.over" };
const whyNot = (error: unknown): WordKey => WHY[String((error as { code?: unknown } | null)?.code)] ?? "names.failed";

/** What happens in the card stays there: for React it is a child of the whole call window. */
export const stays = (event: SyntheticEvent) => event.stopPropagation();

/** The place of the card: over the line, where only older lines are, so the newest words stay free. Under it when there is more room. */
export function placeIn(all: Element, line: Element) {
  const [box, at, column] = [all, line, line.closest(".mdb-column") ?? all].map((one) => one.getBoundingClientRect());
  const [over, under] = [at.top - box.top, box.bottom - at.bottom];
  const free = Math.max(0, over >= under ? box.bottom - at.top : at.bottom - box.top);
  return { left: column.left - box.left, inlineSize: column.width, ...(over >= under ? { bottom: free } : { top: free }) };
}

interface AddNameProps {
  lang: WindowLang;
  /** The word as it was heard; empty when it was reached with the keyboard. */
  said: string;
  adds: Adds;
  localDigits?: boolean;
  /** The button it came from, inside the line. */
  from: RefObject<HTMLElement | null>;
  onClose: (added: boolean) => void;
}

export function AddName({ lang, said, adds: now, localDigits, from, onClose }: AddNameProps) {
  /** Something listens for the names now. */
  const listens = useCallState()?.checks === "on";
  // Whoever is picked while it is written: the name was meant for the person it began with.
  const [adds] = useState(now);
  const [text, setText] = useState(said);
  const [is, setIs] = useState<"open" | "going" | { known: AddedName } | { why: WordKey }>(adds.to === null ? { why: "names.person" } : "open");
  const field = useRef<HTMLInputElement>(null);
  const holder = useRef<HTMLSpanElement>(null);
  // Where it was opened: the line may be gone from the page a moment later.
  const [{ line, all }] = useState(() => {
    const at = from.current?.closest(".mdw-line");
    return { line: at, all: at?.closest(".mdb") };
  });
  const known = typeof is === "object" && "known" in is ? is.known : undefined;
  const why = typeof is === "object" && "why" in is ? is.why : undefined;
  const close = useRef(onClose);
  useEffect(() => void (close.current = onClose));

  // Before it is seen. After that it stays where it is, whatever comes under it.
  useLayoutEffect(() => {
    if (!all || !line || !holder.current) return;
    for (const [name, px] of Object.entries(placeIn(all, line))) holder.current.style.setProperty(name === "inlineSize" ? "inline-size" : name, `${px}px`);
    field.current?.focus({ preventScroll: true });
    field.current?.select();
  }, [all, line]);
  useEffect(() => {
    if (known === undefined) return;
    const end = setTimeout(() => close.current(true), KNOWN_MS);
    return () => clearTimeout(end);
  }, [known]);
  const lives = useRef(true);
  useEffect(() => {
    lives.current = true;
    return () => void (lives.current = false);
  }, []);

  const send = (event: FormEvent) => {
    event.preventDefault();
    if (is === "going") return;
    const name = text.trim();
    if (!name) return setIs({ why: "pick.typeName" });
    setIs("going");
    adds.name(name).then((kept) => lives.current && setIs({ known: kept }), (error: unknown) => {
      if (!lives.current) return;
      setIs({ why: whyNot(error) });
      field.current?.focus({ preventScroll: true });
    });
  };
  if (!all) return null;
  const say = (words: string) => <Said text={words} lang={lang} digits={localDigits ? "local" : "latin"} own />;
  return createPortal(
    <span ref={holder} className="mdg-over" onClick={stays} onKeyDown={stays} onPointerDown={stays}>
      <PopUp id="mdg-name-card" label={word("names.empty", lang)} from={from} onClose={() => onClose(false)} className="mdg-card">
        <div {...menuProps(lang)}>
          {known !== undefined ? (
            <p className="mdg-says" role="status" data-known=""><CaptionIcon name="check" /><span>{say(word(listens && known.in_call ? "names.known" : "names.listed", lang, { name: known.name }))}</span></p>
          ) : adds.to === null ? (
            <p className="mdg-says" role="status">{word("names.person", lang)}</p>
          ) : (
            <form onSubmit={send} noValidate>
              <label className="mdg-label"><span>{word("names.write", lang)}</span>
                {/* The computer must not write another word in the place of a name. */}
                <input ref={field} type="text" dir="auto" value={text} maxLength={LETTERS} autoComplete="off" autoCorrect="off" autoCapitalize="off" spellCheck={false} aria-invalid={why ? true : undefined} aria-describedby={why && "mdg-why"} onChange={(e) => { setText(e.target.value); if (why) setIs("open"); }} />
              </label>
              <button type="submit" className="mdg-do" aria-busy={is === "going" || undefined}>{word("names.add", lang)}</button>
              <button type="button" className="mdg-do mdg-do--quiet" onClick={() => onClose(false)}>{word("after.cancel", lang)}</button>
              {why && <p className="mdg-says" id="mdg-why" role="alert">{word(why, lang)}</p>}
            </form>
          )}
        </div>
      </PopUp>
    </span>,
    all,
  );
}
