// The tab Ask: what our user asked in this call, and each answer with its source. What to say stands apart from what is only for our
// user, so nobody reads a hint aloud.
import { useEffect, useId, useRef } from "react";
import { Proofs } from "../cards/Proofs";
import { Said, type Digits } from "../cards/Said";
import { FrameIcon } from "../frame/icons";
import { menuProps } from "../frame/menuText";
import type { PrivacyKind } from "../frame/privacy";
import type { Proof, Say } from "../store/events";
import { ASK_LETTERS, ProofButton, sayFor } from "../strip";
import { word, type WindowLang } from "../words";
import type { Question } from "./questions";

export interface AskPanelProps {
  lang: WindowLang;
  digits?: Digits;
  assistant: string;
  questions: readonly Question[];
  /** An answer that leans on a rule of the user stands only in a window nobody else sees. */
  privacy: PrivacyKind;
  /** What is being written. It stays outside, so a look at another page loses nothing. */
  text: string;
  onText: (text: string) => void;
  /** Says if the question went off: while one is on its way, no other does. Null: nobody can be asked now. */
  onAsk: ((text: string) => boolean) | null;
  /** Why nobody can be asked now. */
  why: string;
  onHear: ((proof: Proof) => void) | null;
  onOpen: ((proof: Proof) => void) | null;
}

/** An answer that leans on a rule goes together with its question: "Is 4,500 too low?" says as much as the rule does. */
const heldBack = ({ say }: Question, privacy: PrivacyKind) => !!sayFor(say, "private") && !sayFor(say, privacy);

export function AskPanel({ lang, digits, assistant, questions, privacy, text, onText, onAsk, why, onHear, onOpen }: AskPanelProps) {
  const list = useRef<HTMLDivElement>(null);
  const noAsk = useId();
  const last = questions[questions.length - 1];
  // The newest question and its answer are what is looked for.
  useEffect(() => { list.current?.lastElementChild?.lastElementChild?.scrollIntoView?.({ block: "nearest" }); }, [last?.id, last?.state]);
  const place = word("L.askPh", lang, { assistant });
  const send = () => { if (text.trim() && onAsk?.(text.trim())) onText(""); };
  return (
    <div className="mdx mdx-ask" {...menuProps(lang)}>
      <div ref={list} className="mdx-list" role="group" aria-label={word("side.questions", lang)} tabIndex={0}>
        {questions.length === 0 ? <p className="mdx-quiet"><Said own text={word("window.emptyAsk", lang)} lang={lang} /></p> : (
          <ol>
            {questions.map((one) => heldBack(one, privacy) ? (
              <li key={one.id} className="mdx-question"><p className="mdx-quiet mdx-held"><FrameIcon name="lock" /><Said own text={word("side.privateOnly", lang)} lang={lang} /></p></li>
            ) : (
              <li key={one.id} className="mdx-question">
                {one.text !== undefined && <p className="mdx-asked"><span className="mdf-only-heard">{word("side.youAsked", lang)}: </span><Said own text={one.text} lang="" /></p>}
                {one.state === "looking" && <p className="mdx-quiet mdx-looking" role="status"><FrameIcon name="again" /><Said own text={word("side.looking", lang)} lang={lang} /></p>}
                {(one.state === "used_up" || one.state === "resting") && <p className="mdx-quiet"><Said own text={word(one.state === "resting" ? "strip.resting" : "strip.usedUp", lang)} lang={lang} /></p>}
                {one.state === "unsure" && <Hint text={word("side.unsure", lang)} said={lang} lang={lang} />}
                {one.state === "answered" && <Answer say={one.say} privacy={privacy} lang={lang} digits={digits} onHear={onHear} onOpen={onOpen} />}
              </li>
            ))}
          </ol>
        )}
      </div>
      <form onSubmit={(e) => { e.preventDefault(); send(); }}>
        {!onAsk && <p id={noAsk} className="mdx-quiet"><Said own text={why} lang={lang} /></p>}
        <input type="text" enterKeyHint="send" aria-label={place} placeholder={place} value={text} maxLength={ASK_LETTERS} dir={text ? "auto" : undefined} disabled={!onAsk} aria-describedby={onAsk ? undefined : noAsk} onChange={(e) => onText(e.target.value)} />
      </form>
    </div>
  );
}

const Hint = ({ text, said, lang }: { text: string; said: string; lang: WindowLang }) => (
  <div className="mdx-hint"><span className="mdx-quiet"><FrameIcon name="eye" />{word("side.onlyYou", lang)}</span><Said own as="p" text={text} lang={said} /></div>
);

function Answer({ say: given, privacy, lang, digits, onHear, onOpen }: { say: Say | undefined; lang: WindowLang; digits?: Digits } & Pick<AskPanelProps, "privacy" | "onHear" | "onOpen">) {
  const say = sayFor(given, privacy);
  if (!say) return null;
  return (
    <>
      {say.note && <Hint text={say.note.text} said={say.note.lang} lang={lang} />}
      {say.text !== undefined && (
        <div className="mdx-say">
          <span className="mdx-say-title"><FrameIcon name="say" />{word("L.sayT", lang)}</span>
          <Said as="p" className="mdx-sentence" text={say.text} lang={say.lang} />
          {say.meaning && <Said as="p" className="mdx-quiet" text={say.meaning.text} lang={say.meaning.lang} digits={digits} />}
        </div>
      )}
      {say.sources && <div className="mdc mdx-sources" {...menuProps(lang)}><Proofs proofs={say.sources} lang={lang} digits={digits} action={(n) => <ProofButton proof={say.sources![n]} lang={lang} onHear={onHear} onOpen={onOpen} />} /></div>}
    </>
  );
}
