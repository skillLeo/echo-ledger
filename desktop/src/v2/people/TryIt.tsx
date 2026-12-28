// What Madad would show in the call for one sentence: the card with its reason and what to say, or that it stays quiet.
// The same card stands on a person's page (tap a sentence) and in Teach Madad (write one).
import { useEffect, useRef, useState } from "react";
import { Button, Icon, Icons } from "../components";
import { shortName, whyOf, type Person, type PeopleError, type TryAnswer } from "./data";
import { useWords } from "./context";
import { MarkSquare, SayIcon } from "./callIcons";
import { inOrder, proofIcon, proofWords, Said, saidIn } from "./parts";
import type { PeopleLang } from "./words";

/** A sentence that is offered to try has its marks already. */
const bare = (text: string) => text.replace(/^[“"«”]|[”"»“]$/g, "");
/** What was written stands apart from our own sentence around it. */
const QUOTED: Record<PeopleLang, (text: string) => string> = { en: (text) => `“${text}”`, ar: (text) => `«${text}»`, ur: (text) => `”${text}“` };

const TONE: Record<TryAnswer["kind"], "warn" | "note" | "quiet"> = { changed: "warn", rule: "warn", note: "note", quiet: "quiet" };

export type Trial = { state: "none" } | { state: "looking" } | { state: "failed"; why: PeopleError["why"] } | { state: "there"; words: string; answer: TryAnswer };

/** Asks for one sentence at a time: a slow older answer never takes the place of a newer one. */
export function useTrial(ask: (words: string) => Promise<TryAnswer>): [Trial, (words: string) => void] {
  const [trial, setTrial] = useState<Trial>({ state: "none" });
  const turn = useRef(0);
  useEffect(() => () => { turn.current = -1; }, []);
  const run = (words: string) => {
    const mine = ++turn.current;
    setTrial({ state: "looking" });
    ask(words).then(
      (answer) => { if (turn.current === mine) setTrial({ state: "there", words, answer }); },
      (e: unknown) => { if (turn.current === mine) setTrial({ state: "failed", why: whyOf(e) }); },
    );
  };
  return [trial, run];
}

/** The card. `apart`: what to say stands in a card of its own (Teach Madad), else under a line in the same one. */
export function TryCard({ trial, apart = false }: { trial: Trial; apart?: boolean }) {
  const words = useWords();
  const { w } = words;
  // An answer from a private rule stands behind one press, as the rule does.
  const [shown, setShown] = useState<Trial | null>(null);
  if (trial.state === "none") return null;
  if (trial.state === "looking") return <div className="el-people-answer" data-tone="quiet"><p className="el-people-answer__kind"><Icon icon={Icons.PendingIcon} />{w("looking")}</p></div>;
  if (trial.state === "failed") return <div className="el-people-answer" data-tone="quiet"><p className="el-people-answer__kind"><Icon icon={Icons.WarningIcon} />{w(trial.why === "offline" || trial.why === "failed" ? trial.why : `why.${trial.why}`)}</p>{(trial.why === "offline" || trial.why === "failed") && <p className="el-secondary">{w("failedAbout")}</p>}</div>;
  const { answer } = trial;
  if (answer.private && shown !== trial) {
    return (
      <div className="el-people-answer" data-tone={TONE[answer.kind]}>
        <p className="el-people-answer__kind"><Icon icon={Icons.LockIcon} />{w("hidden")}</p>
        <Button onClick={() => setShown(trial)} icon={Icons.EyeIcon}>{w("show")}</Button>
      </div>
    );
  }
  const quiet = answer.kind === "quiet";
  const icon = quiet ? Icons.CheckIcon : answer.kind === "note" ? Icons.RefreshIcon : Icons.WarningIcon;
  const say = answer.say.length > 0 && (
    <div className={apart ? "el-people-answer el-people-answer--say" : "el-people-answer__say"} data-tone={apart ? "plain" : undefined}>
      <p className="el-people-answer__label">{apart && <Icon icon={SayIcon} />}{w("sayThis")}</p>
      {answer.say.map((s, i) => <p key={`${s.lang}-${i}`} className={i === 0 ? "el-people-answer__first" : "el-people-answer__second"}><Said text={s.text} lang={s.lang} /></p>)}
    </div>
  );
  return (
    <>
      <div className="el-people-answer" data-tone={TONE[answer.kind]}>
        <p className="el-people-answer__kind"><Icon icon={icon} /><span>{quiet ? w("quiet") : inOrder(answer.title)}</span>{answer.trial && <span className="el-people-answer__trial">{answer.trial}</span>}</p>
        {quiet ? <p className="el-people-answer__text">{w("quietAbout", { words: QUOTED[words.lang](bare(trial.words)) })}</p>
          : answer.text.split("\n").filter(Boolean).map((line) => <p key={line} className="el-people-answer__text">{inOrder(line)}</p>)}
        {answer.proof && <p className="el-people-answer__proof"><Icon icon={proofIcon(answer.proof)} />{proofWords(answer.proof, words)}</p>}
        {!answer.proof && answer.ruleNumber !== null && <p className="el-people-answer__proof"><Icon icon={Icons.SelectIcon} />{w("ruleNumber", { n: answer.ruleNumber })}</p>}
        {!apart && say}
      </div>
      {apart && say}
    </>
  );
}

/** "Try it before the call", at the side of a person's page. */
export function TryIt({ person, ask }: { person: Person; ask: (words: string) => Promise<TryAnswer> }) {
  const { w } = useWords();
  const [trial, run] = useTrial(ask);
  const [chosen, setChosen] = useState(0);
  const first = person.tries[0]?.text;
  const start = useRef(run);
  // The first sentence is tried by itself, so the panel shows what it is for.
  useEffect(() => { if (first) start.current(first); }, [first]);
  if (person.tries.length === 0) return null;
  return (
    <aside className="el-people-try" aria-labelledby="el-people-try-title">
      <div className="el-people-try__head"><MarkSquare /><h2 id="el-people-try-title">{w("try")}</h2></div>
      <p className="el-secondary">{w("tryAbout", { name: shortName(person.row.name) })}</p>
      <ul className="el-people-try__list">
        {person.tries.map((s, i) => (
          <li key={s.text}><button type="button" className="el-people-try__words" lang={saidIn(s)} aria-pressed={chosen === i} onClick={() => { setChosen(i); run(s.text); }}><Said text={s.text} lang={s.lang} /></button></li>
        ))}
      </ul>
      <div role="status" className="el-people-try__answer"><TryCard trial={trial} /></div>
    </aside>
  );
}
