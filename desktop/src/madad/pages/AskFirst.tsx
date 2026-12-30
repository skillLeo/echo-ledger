// What has to be cleared up before a call, one question at a time: two values for one thing, a yes that nobody confirmed, where the
// other side is. An answered question goes and the next one takes its place, so for a moment that one takes no press.
import { useId, useRef, type MouseEvent, type ReactNode } from "react";
import { word, type WindowLang, type WordKey } from "../words";
import { Act } from "./Act";
import type { Which } from "./data";
import { NotChecked } from "./NotChecked";
import { Words } from "./Words";

/** The second click of a double click must not answer a question nobody has read. */
export const FRESH_MS = 500;

/** Give it a key for each question. */
export function Fresh({ children }: { children: ReactNode }) {
  const since = useRef(Date.now());
  // Enter and Space come as a click without a position (detail 0): a key goes to what has the focus, never to what slid under it.
  const early = (e: MouseEvent) => { if (e.detail > 0 && Date.now() - since.current < FRESH_MS) { e.preventDefault(); e.stopPropagation(); } };
  return <div className="mdp-first" onClickCapture={early}>{children}</div>;
}

const ASKS: Record<Which["about"], WordKey> = { price: "before.twoPrices", date: "before.twoDates", other: "before.twoAnswers" };

export function WhichOne({ lang, which, onWhich }: { lang: WindowLang; which: Which; onWhich: (answer: { fact: string } | "later") => void }) {
  const id = useId();
  return (
    <section className="mdp-which" aria-labelledby={id}>
      <span className="mdp-words"><span className="mdp-quiet"><Words lang={lang}>{which.topic}</Words></span><strong id={id}>{word(ASKS[which.about], lang)}</strong></span>
      <Act look="outlined" onPress={() => onWhich("later")}>{word("before.later", lang)}</Act>
      <div className="mdp-which-two">
        {which.options.map((one) => (
          <button key={one.id} type="button" className="mdp-which-one" data-unchecked={one.look ? true : undefined} onClick={() => onWhich({ fact: one.id })}>
            <strong><Words lang={lang}>{one.text}</Words></strong>{one.look && <NotChecked lang={lang} />}<span className="mdp-quiet"><Words lang={lang}>{one.from}</Words></span>
          </button>
        ))}
      </div>
    </section>
  );
}
