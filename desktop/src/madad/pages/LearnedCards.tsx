// What was learned in the call, at most five points, each with where it was said. The person decides: Right, Fix (and types what is
// right), or Not important. Answered, a card says so and keeps its place, so the next one does not move under the pointer.
import { useState } from "react";
import { FrameIcon } from "../frame/icons";
import { word, type WindowLang, type WordKey } from "../words";
import { Act } from "./Act";
import type { Learned } from "./data";
import { Words } from "./Words";

export type LearnedAnswer = { answer: "right" } | { answer: "fix"; text: string } | { answer: "not_important" };

export interface LearnedCardsProps {
  lang: WindowLang;
  learned: Learned[];
  onAnswer: (id: string, answer: LearnedAnswer) => void;
}

const SAYS: Record<NonNullable<Learned["answer"]>, WordKey> = { right: "after.savedRight", fixed: "after.savedFixed", not_important: "after.leftOut" };

export function LearnedCards({ lang, learned, onAnswer }: LearnedCardsProps) {
  return <>{learned.slice(0, 5).map((l) => <LearnedCard key={l.id} lang={lang} learned={l} onAnswer={(answer) => onAnswer(l.id, answer)} />)}</>;
}

export function LearnedCard({ lang, learned, onAnswer }: { lang: WindowLang; learned: Learned; onAnswer: (answer: LearnedAnswer) => void }) {
  const [fixing, setFixing] = useState<string | null>(null);
  const w = (key: WordKey) => word(key, lang);
  const about = `${learned.topic}: ${learned.text}`;
  const text = fixing?.trim() ?? "";
  return (
    <section className="mdp-learned" aria-label={learned.topic}>
      <span className="mdp-quiet">{learned.topic}</span>
      {fixing === null ? <strong><Words lang={lang}>{learned.text}</Words></strong> : (
        <form id={`fix-${learned.id}`} onSubmit={(e) => { e.preventDefault(); if (text) { onAnswer({ answer: "fix", text }); setFixing(null); } }}>
          <input type="text" dir="auto" aria-label={`${w("after.whatIsRight")} ${learned.topic}`} value={fixing} autoFocus onFocus={(e) => e.target.select()} onChange={(e) => setFixing(e.target.value)}
            onKeyDown={(e) => { if (e.key === "Escape") { e.stopPropagation(); setFixing(null); } }} />
        </form>
      )}
      <span className="mdp-quiet"><Words lang={lang}>{learned.from}</Words></span>
      {learned.failed && !learned.answer && <span className="mdp-help" role="alert">{w(learned.failed.why === "value" ? "after.needsValue" : learned.failed.why === "day" ? "after.needsDay" : "after.notSaved")}</span>}
      <div className="mdp-learned-acts">
        {learned.answer ? <span className="mdp-answered" role="status">{learned.answer !== "not_important" && <FrameIcon name="check" />}{w(SAYS[learned.answer])}</span> : fixing !== null ? (
          <>
            <Act look="tint" label={`${w("after.save")}: ${learned.topic}`} reason={text ? null : w("after.whatIsRight")} onPress={() => { onAnswer({ answer: "fix", text }); setFixing(null); }}>{w("after.save")}</Act>
            <Act look="quiet" onPress={() => setFixing(null)}>{w("after.cancel")}</Act>
          </>
        ) : (
          <>
            <Act look="tint" label={`${w("L.right")}: ${about}`} onPress={() => onAnswer({ answer: "right" })}>{w("L.right")}</Act>
            <Act look="outlined" label={`${w("L.fix")}: ${about}`} onPress={() => setFixing(learned.failed?.typed ?? learned.text)}>{w("L.fix")}</Act>
            <Act look="quiet" label={`${w("L.skip")}: ${about}`} onPress={() => onAnswer({ answer: "not_important" })}>{w("L.skip")}</Act>
          </>
        )}
      </div>
    </section>
  );
}
