// The page after a call: your next steps, what is still open, and the agreement card in both languages, ready to send. Nothing is
// called agreed that both sides did not say yes to, and nothing goes out by itself.
import { useId, type ReactNode } from "react";
import { langProps } from "../bidi";
import { FrameIcon } from "../frame/icons";
import { word, type WindowLang, type WordKey } from "../words";
import { Act } from "./Act";
import { AgreementCard } from "./AgreementCard";
import type { AfterData } from "./data";
import { LearnedCards, type LearnedCardsProps } from "./LearnedCards";
import { Words } from "./Words";

export interface AfterProps {
  lang: WindowLang;
  assistant: string;
  data: AfterData;
  /** What the person wanted from this call; empty when nothing was typed. */
  goal: string;
  /** Null: a step cannot be ticked off yet, so it stands there without a box. */
  onStep: ((id: string, done: boolean) => void) | null;
  /** Null: not built yet, and the button says so. */
  onRemind: ((id: string) => void) | null;
  onWhatsApp: (() => void) | null;
  onCopy: (() => void) | null;
  onEdit: (() => void) | null;
  /** The link was just copied. */
  copied?: boolean;
  /** In a low window the strip is one row, so what was learned stands here. */
  learned: Pick<LearnedCardsProps, "onAnswer"> | null;
}

/** One sentence in place of the page. */
const Only = ({ children }: { children: ReactNode }) => <div className="mdp mdp--after"><section className="mdp-side"><div className="mdp-empty"><p role="status">{children}</p></div></section></div>;

/** The call was deleted, or this person may not see it. */
export const AfterGone = ({ lang }: { lang: WindowLang }) => <Only>{word("after.gone", lang)}</Only>;

export function After({ lang, assistant, data, goal, onStep, onRemind, onWhatsApp, onCopy, onEdit, copied, learned }: AfterProps) {
  const id = useId();
  const name = data.them?.name ?? word("before.they", lang);
  const w = (key: WordKey, fill?: Record<string, string | number>) => word(key, lang, fill);
  const { card, message } = data;
  const why = card.state !== "agreed" ? w("after.needsYes") : null;
  const built = (work: unknown) => why ?? (work ? null : w("after.notYet"));
  // No steps, no card and nothing to send: a call that was only read says that once, and nothing beside it.
  if (data.keptNothing) return <Only>{w("after.keptNothing", { assistant })}</Only>;
  return (
    <div className="mdp mdp--after">
      <section className="mdp-side mdp-side--me" aria-labelledby={`${id}-next`}>
        {goal && <p className="mdp-wanted"><span className="mdp-quiet">{w("after.wanted")}</span><bdi>{goal}</bdi></p>}
        <h2 id={`${id}-next`} className="mdp-big-title">{w("L.next")}</h2>
        {data.reading && <p className="mdp-quiet" role="status">{w("after.reading", { assistant })}</p>}
        {!data.reading && data.steps.length === 0 && <p className="mdp-quiet">{w("after.noSteps")}</p>}
        <div className="mdp-list">
          {data.steps.map((s) => {
            const words = <span className="mdp-words"><span className="mdp-value"><Words lang={lang}>{s.text}</Words></span><span className="mdp-quiet"><Words lang={lang}>{s.from}</Words></span></span>;
            return onStep ? <label key={s.id} className="mdp-step" data-done={s.done || undefined}><input type="checkbox" checked={s.done} onChange={(e) => onStep(s.id, e.target.checked)} />{words}</label> : <div key={s.id} className="mdp-step"><FrameIcon name="clock" />{words}</div>;
          })}
        </div>
        {data.open.length > 0 && <h2 className="mdp-big-title">{w("L.openT")}</h2>}
        <div className="mdp-list">
          {data.open.map((o) => (
            <div key={o.id} className="mdp-open"><FrameIcon name="clock" /><span className="mdp-words"><span className="mdp-value"><Words lang={lang}>{o.text}</Words></span><span className="mdp-quiet"><Words lang={lang}>{o.from}</Words></span></span>
              <Act look="outlined" icon={o.reminded ? "check" : undefined} label={`${w(o.reminded ? "after.reminderOn" : "L.openB")}: ${o.text}`} pressed={o.reminded ?? false} reason={onRemind ? null : w("after.notYet")} onPress={() => onRemind?.(o.id)}>{w(o.reminded ? "after.reminderOn" : "L.openB")}</Act></div>
          ))}
        </div>
      </section>
      <section className="mdp-side" aria-labelledby={`${id}-card`}>
        <div className="mdp-head mdp-head--card"><h2 id={`${id}-card`} className="mdp-big-title">{w("L.cardT")}</h2>{card.state === "agreed" && <span className="mdp-quiet">{w("L.cardS")}</span>}</div>
        {card.state === "none" ? <p className="mdp-quiet">{w(data.reading ? "before.notReadYet" : "after.nothingAgreed")}</p> : (
          <>
            <AgreementCard card={card} />
            {card.state === "agreed" ? (
              <ol className="mdp-three">{([["after.step1"], ["after.step2", { name }], ["after.step3"]] as const).map(([key, fill], n) => <li key={key}><span aria-hidden="true">{n + 1}</span>{w(key, fill)}</li>)}</ol>
            ) : <p className="mdp-quiet" role="status">{w("after.saidOnly")}</p>}
            {message && (
              <div className="mdp-message"><span className="mdp-quiet">{w("L.msgT", { name })}</span><span {...langProps(message.text.lang)}><Words lang={message.text.lang}>{message.text.text}</Words></span>{message.meaning && <span className="mdp-meaning" {...langProps(message.meaning.lang)}><Words lang={message.meaning.lang}>{message.meaning.text}</Words></span>}</div>
            )}
            <div className="mdp-acts">
              <Act look="main" icon="chat" reason={built(onWhatsApp)} onPress={() => onWhatsApp?.()}>{w("L.wa")}</Act>
              <Act look="outlined" icon={copied ? "check" : undefined} reason={built(onCopy)} onPress={() => onCopy?.()}>{w(copied ? "after.copied" : "L.copy")}</Act>
              <Act look="outlined" reason={onEdit ? null : w("after.notYet")} onPress={() => onEdit?.()}>{w("L.edit")}</Act>
            </div>
          </>
        )}
        {learned && data.learned.length > 0 && <div className="mdp-learned-inside"><LearnedCards lang={lang} learned={data.learned} onAnswer={learned.onAnswer} /></div>}
      </section>
    </div>
  );
}
