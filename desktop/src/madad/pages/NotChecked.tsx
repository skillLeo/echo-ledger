// "Not checked yet": what a program read in a finished call, a voice note or a paper, and nobody has looked at. The mark stands at the
// value itself, in the quiet tone of the captions and in words, so no colour is needed to see it. A press puts the question in its place:
// Right, Fix or Not important, with the minute or the page. Once it is answered the mark is gone.
import { useLayoutEffect, useRef, useState, type ReactNode, type RefObject } from "react";
import { word, type WindowLang } from "../words";
import type { Known } from "./data";
import { LearnedCard, type LearnedAnswer } from "./LearnedCards";
import { useTyped } from "./typed";

export type Answers = ((id: string, answer: LearnedAnswer) => void) | null;

/** Without `onPress` it is only read: the question stands beside it already, or nobody can answer here. */
export function NotChecked({ lang, about, onPress }: { lang: WindowLang; about?: string; onPress?: () => void }) {
  const says = word("fact.notChecked", lang);
  return onPress ? <button type="button" className="mdp-mark" aria-label={about ? `${says}: ${about}` : undefined} onClick={onPress}><span>{says}</span></button> : <span className="mdp-mark">{says}</span>;
}

/** One thing that is known, drawn by `children` with the mark at its value, or without one when somebody looked at it. */
export function Looked({ lang, known, onAnswer, heading, children }: { lang: WindowLang; known: Known; onAnswer: Answers; /** Where the keyboard goes on when this one leaves its place. */ heading?: RefObject<HTMLElement | null>; children: (mark: ReactNode) => ReactNode }) {
  const box = useRef<HTMLDivElement>(null);
  const { look } = known;
  const typed = useTyped();
  // Words that were typed here before something else had the place: the question is open again, and the keyboard belongs to its field.
  const [open, setOpen] = useState<"pressed" | "typed" | null>(() => (look && typed.text(look.id) !== undefined ? "typed" : null));
  const asks = Boolean(look && onAnswer && (open || look.answer || look.failed));
  // The mark that was pressed is gone: the keyboard goes on at its question.
  useLayoutEffect(() => { if (open === "pressed" && asks) box.current?.querySelector<HTMLElement>("button")?.focus(); }, [open, asks]);
  useLayoutEffect(() => {
    const own = box.current!;
    return () => { if (own.contains(document.activeElement)) heading?.current?.focus(); };
  }, [heading]);
  return (
    <div ref={box} className="mdp-looked" data-unchecked={(look && !look.answer) || undefined}>
      {look && asks ? <LearnedCard lang={lang} learned={look} onAnswer={(answer) => onAnswer!(look.id, answer)} />
        : children(look && <NotChecked lang={lang} about={known.text} onPress={onAnswer ? () => setOpen("pressed") : undefined} />)}
    </div>
  );
}
