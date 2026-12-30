// The first time (design picture 25): what the place is for, in one card, in the window's language.
import type { ReactNode } from "react";
import { Button, Icon, Icons, type IconType } from "../components";
import { LABELS } from "./data";
import { useWords } from "./context";
import { LABEL_WORD } from "./rowLine";
import { dayMonth } from "./when";
import type { WordKey } from "./words";

const IN: [IconType, WordKey][] = [[Icons.PhoneIcon, "onlyCalls"], [Icons.TranscriptIcon, "documents"], [Icons.ChatAppIcon, "rules"]];
const STEPS: WordKey[] = ["first1", "first2", "first3"];

export function FirstTime({ onAdd, menu }: { onAdd: () => void; /** The app's own menu of this place. */ menu?: ReactNode }) {
  const words = useWords();
  const { w } = words;
  return (
    <section className="el-people-first" aria-labelledby="el-people-first-title">
      {/* A picture of how it works, with an example; the three lines below say the same. */}
      <div className="el-people-first__picture" aria-hidden="true">
        <div className="el-people-first__in">{IN.map(([icon, word]) => <span key={word}><Icon icon={icon} size="md" />{w(word)}</span>)}</div>
        <i className="el-people-first__join" />
        <i />
        <span className="el-people-first__madad"><Icon icon={Icons.UsersIcon} size="lg" /></span>
        <i />
        <div className="el-people-first__out"><Icon icon={Icons.BothAgreedIcon} /><span><span className="el-caption">{w("firstExample")}</span><b>{w("firstAgreed", { value: "5,000" })}</b><span className="el-caption">{words.dots(dayMonth(new Date(2026, 11, 1), words.lang), w("minute", { time: "14:32" }))}</span></span></div>
      </div>
      <div>
        <h1 id="el-people-first-title">{w("title")}</h1>
        <p className="el-secondary el-people-first__about">{w("firstAbout")}</p>
        <p className="el-caption el-people-first__kinds">{w("firstKinds", { kinds: words.dots(...LABELS.map((l) => w(LABEL_WORD[l]))) })}</p>
      </div>
      {/* The one thing to do here stands above what explains it: in a small window it was below the edge. */}
      <div className="el-people-first__actions"><Button variant="primary" size="lg" onClick={onAdd}>{w("add")}</Button>{menu}</div>
      <ol className="el-people-first__steps">
        {STEPS.map((step, i) => <li key={step}><span className="el-people-number" aria-hidden="true">{i + 1}</span>{w(step)}</li>)}
      </ol>
    </section>
  );
}
