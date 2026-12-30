// What was learned in the call, at most five points, each with where it was said. The person decides: Right, Fix (and types what is
// right), or Not important. Answered, a card says so and keeps its place, so the next one does not move under the pointer.
import { useCallback, useRef, useSyncExternalStore } from "react";
import { FrameIcon } from "../frame/icons";
import { word, type WindowLang, type WordKey } from "../words";
import { Act } from "./Act";
import type { Learned } from "./data";
import { NotChecked } from "./NotChecked";
import { Place } from "./Place";
import { useTyped } from "./typed";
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
  // The card holds nothing of what is typed: it can go with its place at any moment.
  const typed = useTyped();
  const fixing = useSyncExternalStore(typed.listen, () => typed.text(learned.id));
  const field = useCallback((own: HTMLInputElement) => typed.field(learned.id, own), [typed, learned.id]);
  const w = (key: WordKey) => word(key, lang);
  const about = `${learned.topic}: ${learned.text}`;
  const text = fixing?.trim() ?? "";
  const card = useRef<HTMLElement>(null);
  // The buttons and the field go with the answer; the keyboard stays at this point, and the next Tab goes on from here.
  const fix = (to: string | null) => { card.current?.focus(); if (to === null) typed.type(learned.id, null); else typed.begin(learned.id, to); };
  const answered = (answer: LearnedAnswer) => { fix(null); onAnswer(answer); };
  return (
    <section ref={card} tabIndex={-1} className="mdp-learned" aria-label={learned.topic} data-unchecked={(learned.unchecked && !learned.answer) || undefined}>
      <span className="mdp-quiet">{learned.topic}</span>
      {fixing === undefined ? <strong><Words lang={lang}>{learned.text}</Words></strong> : (
        <form id={`fix-${learned.id}`} onSubmit={(e) => { e.preventDefault(); if (text) answered({ answer: "fix", text }); }}>
          <input ref={field} type="text" dir="auto" aria-label={`${w("after.whatIsRight")} ${learned.topic}`} value={fixing} onChange={(e) => typed.type(learned.id, e.target.value)}
            onKeyDown={(e) => { if (e.key === "Escape") { e.stopPropagation(); fix(null); } }} />
        </form>
      )}
      {learned.unchecked && !learned.answer && <NotChecked lang={lang} />}
      {/* Answered somewhere else meanwhile: what stands there is told, and the typed words and Save stay. */}
      {learned.answer && fixing !== undefined && <span className="mdp-quiet" role="status"><Words lang={lang}>{`${learned.text} · ${w(SAYS[learned.answer])}`}</Words></span>}
      <Place lang={lang} from={learned.from} still={learned.answer !== undefined} />
      {learned.failed && !learned.answer && <span className="mdp-help" role="alert">{w(learned.failed.why === "value" ? "after.needsValue" : learned.failed.why === "day" ? "after.needsDay" : learned.failed.why === "included" ? "after.needsIncluded" : "after.notSaved")}</span>}
      <div className="mdp-learned-acts">
        {fixing !== undefined ? (
          <>
            <Act look="tint" label={`${w("after.save")}: ${learned.topic}`} reason={text ? null : w("after.whatIsRight")} onPress={() => answered({ answer: "fix", text })}>{w("after.save")}</Act>
            <Act look="quiet" onPress={() => fix(null)}>{w("after.cancel")}</Act>
          </>
        ) : learned.answer ? <span className="mdp-answered" role="status">{learned.answer !== "not_important" && <FrameIcon name="check" />}{w(SAYS[learned.answer])}</span> : (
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
