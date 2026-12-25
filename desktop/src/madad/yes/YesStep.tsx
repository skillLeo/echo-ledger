// The step before a call: it says plainly that nothing is recorded yet, gives the sentence for the others, and waits for one
// press, "Everybody said yes". It decides nothing: the core starts the call, or does not.
import { useEffect, useId, useRef, type ReactNode } from "react";
import { FrameIcon } from "../frame/icons";
import { Act } from "../pages/Act";
import { word, type WindowLang, type WordKey } from "../words";
import { Notice } from "./Notice";
import type { YesQuestion, YesStepState } from "./said";

export interface YesStepProps {
  lang: WindowLang;
  step: YesStepState;
  theirLanguage?: string | null;
  onYes: (question: YesQuestion) => void;
  onNo: () => void;
  /** The window steps aside. The call goes on unheard, and the question waits. */
  onNotYet: () => void;
  onAskAgain: () => void;
}

export function YesStep({ lang, step, theirLanguage, onYes, onNo, onNotYet, onAskAgain }: YesStepProps) {
  const title = useId();
  const head = useRef<HTMLHeadingElement>(null);
  const { kind, answers, refused } = step;
  const w = (key: WordKey) => word(key, lang);
  // The button that was pressed is gone then: the keyboard goes on from the heading.
  const before = useRef(refused);
  useEffect(() => {
    if (before.current !== refused) head.current?.focus();
    before.current = refused;
  }, [refused]);
  return (
    <section className="mdy" aria-labelledby={title} data-refused={refused || undefined}>
      <div className="mdy-head" role="status">
        <FrameIcon name={refused ? "close" : "start"} />
        <h2 id={title} ref={head} tabIndex={-1}>{w(`yes.${refused ? "refused" : "none"}.${kind}`)}</h2>
        <p className="mdy-quiet">{w(refused ? "yes.refused.more" : "yes.first")}</p>
      </div>
      {refused ? (
        <div className="mdy-acts"><Act look="outlined" onPress={onAskAgain}>{w("yes.again")}</Act></div>
      ) : (
        <div className="mdy-parts">
          <Notice lang={lang} kind={kind} theirLanguage={theirLanguage} />
          <div className="mdy-ask">
            {answers.map(({ question, yes }) => {
              const asked = w(`yes.question.${question}`);
              const one = answers.length === 1;
              return (
                <div key={question} className="mdy-question">
                  <h3>{asked}</h3>
                  {/* With two questions a press answers one of them, so its button stays and shows it. */}
                  <Act look={yes ? "outlined" : "main"} icon="check" label={one ? undefined : `${asked} ${w("yes.all")}`} pressed={one ? undefined : yes} onPress={() => onYes(question)}>{w("yes.all")}</Act>
                </div>
              );
            })}
            <div className="mdy-acts mdy-others">
              <Act look="outlined" onPress={onNo}>{w("yes.no")}</Act>
              <Act look="quiet" onPress={onNotYet}>{w("yes.notYet")}</Act>
            </div>
          </div>
        </div>
      )}
    </section>
  );
}

/** The step above the page before a call. In a small window both scroll as one. */
export const WithYesStep = ({ step, children }: { step: ReactNode; children: ReactNode }) => <div className="mdy-page">{step}{children}</div>;
