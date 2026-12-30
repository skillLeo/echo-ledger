// The strip on the pages before and after a call: its places keep their size, only what stands in them is different.
import { useCallback, useId, useState } from "react";
import { EmptyStrip } from "../frame/FrameView";
import { FrameIcon } from "../frame/icons";
import type { FrameSize } from "../frame/size";
import { word, type WindowLang } from "../words";
import { Act } from "./Act";
import type { AfterData } from "./data";
import { LearnedCards, type LearnedCardsProps } from "./LearnedCards";
import { Words } from "./Words";

/** Before: where the checks and the answers will come, and a call to practise with. `asks`: the page waits for an answer that comes first,
 *  so the button is a quiet one, and where there is little room the empty places leave it to the question. */
export function BeforeStrip({ lang, as, onPractice, asks = false }: { lang: WindowLang; as: FrameSize["strip"]; onPractice: (() => void) | null; asks?: boolean }) {
  const alone = asks && as !== "cards";
  return (
    <>
      {!alone && <EmptyStrip lang={lang} as={as} />}
      <div className="mdp-practice" data-alone={alone || undefined}><Act look={asks ? "outlined" : "main"} reason={onPractice ? null : word("after.notYet", lang)} onPress={() => onPractice?.()}>{word("L.practice", lang)}</Act>{as !== "row" && !alone && <p className="mdp-quiet">{word("L.wake", lang)}</p>}</div>
    </>
  );
}

const learnedText = (lang: WindowLang, assistant: string, data: AfterData) => {
  const left = data.learned.slice(0, 5).filter((l) => !l.answer).length;
  if (data.reading && data.learned.length === 0) return word("before.notReadYet", lang);
  if (data.notReady && left === 0) return word("after.notRead", lang);
  return left === 0 ? word("after.nothingToCheck", lang) : left === 1 ? word("after.learnedOne", lang, { assistant }) : word("X.learned", lang, { assistant, count: left });
};

/** After: what the strip's head says beside the assistant's name. In a low window the question after it is only heard: it would be cut in half. */
export function AfterStripHead({ lang, assistant, data }: { lang: WindowLang; assistant: string; data: AfterData }) {
  const [, says, asks] = /^(.*?[.۔]) (.*)$/su.exec(learnedText(lang, assistant, data)) ?? [, learnedText(lang, assistant, data)];
  return <span className="mdf-strip-note" role="status"><span><Words lang={lang}>{says ?? ""}</Words></span>{asks && <span className="mdp-asks"> <Words lang={lang}>{asks}</Words></span>}</span>;
}

/** After: what was learned. In a low window the cards stand in the page; the side view has no head, so the question stands above them. Over an
 *  agreement it is one line there that opens them: with the cards open nothing of the agreement was left in sight. */
export function AfterStrip({ lang, as, assistant, data, onAnswer }: { as: FrameSize["strip"]; assistant: string; data: AfterData } & Omit<LearnedCardsProps, "learned">) {
  const id = useId();
  const [open, setOpen] = useState(false);
  const [fixing, setFixing] = useState<string[]>([]);
  const onFixing = useCallback((of: string, isOpen: boolean) => setFixing((now) => (isOpen ? [...now, of] : now.filter((one) => one !== of))), []);
  const isLine = as === "stack" && data.card.state !== "none";
  // What somebody is typing and what could not be saved comes into sight by itself, whatever changes around it. A press can still put it away.
  const needs = isLine ? [...fixing, ...data.learned.filter((l) => l.failed && !l.answer).map((l) => `${l.id} failed`)].join() : "";
  const [seen, setSeen] = useState("");
  if (needs !== seen) { setSeen(needs); if (needs) setOpen(true); }
  if (as === "row") return null;
  const says = learnedText(lang, assistant, data);
  return (
    <>
      {as === "stack" && (isLine ? (
        <>
          <button type="button" className="mdp-fold" aria-expanded={open} aria-controls={id} onClick={() => setOpen(!open)}><span><Words lang={lang}>{says}</Words></span><FrameIcon name="down" /></button>
          <span className="mdf-only-heard" role="status"><Words lang={lang}>{says}</Words></span>
        </>
      ) : <AfterStripHead lang={lang} assistant={assistant} data={data} />)}
      {/* The cards stand at one place in every window and beside every page, and closed they are only hidden: nothing that was typed is lost. */}
      <div id={id} className="mdp-fold-cards" hidden={isLine && !open}><LearnedCards lang={lang} learned={data.learned} onAnswer={onAnswer} onFixing={onFixing} /></div>
    </>
  );
}
