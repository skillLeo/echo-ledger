// What was learned in the call, at most five points, each with where it was said. The person decides: Right, Fix (and types what is
// right), or Not important. Answered, a card says so and keeps its place, so the next one does not move under the pointer.
import { useEffect, useRef, useState } from "react";
import { FrameIcon } from "../frame/icons";
import { word, type WindowLang, type WordKey } from "../words";
import { Act } from "./Act";
import type { Learned } from "./data";
import { NotChecked } from "./NotChecked";
import { Place } from "./Place";
import { Words } from "./Words";

export type LearnedAnswer = { answer: "right" } | { answer: "fix"; text: string } | { answer: "not_important" };

export interface LearnedCardsProps {
  lang: WindowLang;
  learned: Learned[];
  onAnswer: (id: string, answer: LearnedAnswer) => void;
  /** A point is being corrected, or no longer: who can hide these cards leaves them in sight then. The same function every time. */
  onFixing?: (id: string, isOpen: boolean) => void;
}

const SAYS: Record<NonNullable<Learned["answer"]>, WordKey> = { right: "after.savedRight", fixed: "after.savedFixed", not_important: "after.leftOut" };

export function LearnedCards({ lang, learned, onAnswer, onFixing }: LearnedCardsProps) {
  return <>{learned.slice(0, 5).map((l) => <LearnedCard key={l.id} lang={lang} learned={l} onAnswer={(answer) => onAnswer(l.id, answer)} onFixing={onFixing} />)}</>;
}

export function LearnedCard({ lang, learned, onAnswer, onFixing }: { lang: WindowLang; learned: Learned; onAnswer: (answer: LearnedAnswer) => void } & Pick<LearnedCardsProps, "onFixing">) {
  const [fixing, setFixing] = useState<string | null>(null);
  const w = (key: WordKey) => word(key, lang);
  const about = `${learned.topic}: ${learned.text}`;
  const text = fixing?.trim() ?? "";
  const card = useRef<HTMLElement>(null);
  // The buttons and the field go with the answer; the keyboard stays at this point, and the next Tab goes on from here.
  const fix = (to: string | null) => { card.current?.focus(); setFixing(to); };
  const answered = (answer: LearnedAnswer) => { fix(null); onAnswer(answer); };
  const isFixing = fixing !== null;
  useEffect(() => {
    if (!isFixing) return;
    onFixing?.(learned.id, true);
    return () => onFixing?.(learned.id, false);
  }, [isFixing, learned.id, onFixing]);
  return (
    <section ref={card} tabIndex={-1} className="mdp-learned" aria-label={learned.topic} data-unchecked={(learned.unchecked && !learned.answer) || undefined}>
      <span className="mdp-quiet">{learned.topic}</span>
      {fixing === null ? <strong><Words lang={lang}>{learned.text}</Words></strong> : (
        <form id={`fix-${learned.id}`} onSubmit={(e) => { e.preventDefault(); if (text) answered({ answer: "fix", text }); }}>
          <input type="text" dir="auto" aria-label={`${w("after.whatIsRight")} ${learned.topic}`} value={fixing} autoFocus onFocus={(e) => e.target.select()} onChange={(e) => setFixing(e.target.value)}
            onKeyDown={(e) => { if (e.key === "Escape") { e.stopPropagation(); fix(null); } }} />
        </form>
      )}
      {learned.unchecked && !learned.answer && <NotChecked lang={lang} />}
      <Place lang={lang} from={learned.from} still={learned.answer !== undefined} />
      {learned.failed && !learned.answer && <span className="mdp-help" role="alert">{w(learned.failed.why === "value" ? "after.needsValue" : learned.failed.why === "day" ? "after.needsDay" : learned.failed.why === "included" ? "after.needsIncluded" : "after.notSaved")}</span>}
      <div className="mdp-learned-acts">
        {learned.answer ? <span className="mdp-answered" role="status">{learned.answer !== "not_important" && <FrameIcon name="check" />}{w(SAYS[learned.answer])}</span> : fixing !== null ? (
          <>
            <Act look="tint" label={`${w("after.save")}: ${learned.topic}`} reason={text ? null : w("after.whatIsRight")} onPress={() => answered({ answer: "fix", text })}>{w("after.save")}</Act>
            <Act look="quiet" onPress={() => fix(null)}>{w("after.cancel")}</Act>
          </>
        ) : (
          <>
            <Act look="tint" label={`${w("L.right")}: ${about}`} onPress={() => answered({ answer: "right" })}>{w("L.right")}</Act>
            <Act look="outlined" label={`${w("L.fix")}: ${about}`} onPress={() => fix(learned.failed?.typed ?? learned.exact ?? learned.text)}>{w("L.fix")}</Act>
            <Act look="quiet" label={`${w("L.skip")}: ${about}`} onPress={() => answered({ answer: "not_important" })}>{w("L.skip")}</Act>
          </>
        )}
      </div>
    </section>
  );
}
