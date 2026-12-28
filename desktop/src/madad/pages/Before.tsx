// The page before a call: on your side what works and what you want, on their side what was agreed last, what is still open and
// up to three sentences you may need. "You are ready" stands there only while every check is good.
import { useId, useRef, useState, type ReactNode, type RefObject } from "react";
import { langProps } from "../bidi";
import { FrameIcon, type FrameIconName } from "../frame/icons";
import { word, type WindowLang, type WordKey } from "../words";
import { Act } from "./Act";
import { Fresh, WhichOne } from "./AskFirst";
import type { BeforeData, Check, Known } from "./data";
import { LearnedCard, type LearnedAnswer } from "./LearnedCards";
import { Looked, type Answers } from "./NotChecked";
import { There, WhereAsk, type WhereAskProps } from "./Where";
import { Words } from "./Words";

export interface BeforeProps {
  lang: WindowLang;
  assistant: string;
  data: BeforeData;
  goal: string;
  onGoal: (goal: string) => void;
  /** The field was left. */
  onGoalLeft?: () => void;
  /** Others may see the window: what was typed, often a limit, stands there only while the person writes it. */
  goalCovered?: boolean;
  /** Null: a check cannot be opened yet, so it is no button. */
  onCheck: ((kind: Check["kind"]) => void) | null;
  /** Null: nobody can be picked yet. */
  onPick: (() => void) | null;
  /** Null while there is no voice to read a sentence with: then no sentence has a button for it. */
  onHear: ((id: string) => void) | null;
  /** The sentence that is being read aloud. */
  hearing?: string | null;
  /** The answer to "Is James in London?". Null: it cannot be kept yet, so nobody is asked. */
  onWhere?: WhereAskProps["onWhere"] | null;
  findPlaces?: WhereAskProps["find"];
  /** Which of two values is right, or "later". Null: the answer cannot be kept yet, so it is not asked. */
  onWhich?: ((id: string, answer: { fact: string } | "later") => void) | null;
  /** The answer to "James said yes. Right?", and to what is open and not checked yet. Null: then it only stands among what is open. */
  onConfirm?: ((id: string, answer: LearnedAnswer) => void) | null;
  /** What has to be done with the other side before the call can start. It stands above all that is known about them. */
  first?: ReactNode;
  /** "Read only" is chosen: no check and no answer will come, so nobody is asked what they want; and no sentence says that the call
   *  is recorded. What everybody has to say yes to stands in `first`. */
  keepsNothing?: boolean;
  /** Both sides stand in one column (FrameSize `stacked`). */
  oneColumn?: boolean;
}

/** A goal is one sentence, not a note. */
export const GOAL_LETTERS = 300;

const ICON: Record<Check["kind"], FrameIconName> = { my_voice: "mic", their_voice: "speaker", my_language: "languages", their_language: "languages" };
const NAME: Record<Check["kind"], WordKey> = { my_voice: "bar.0", their_voice: "bar.1", my_language: "before.youSpeak", their_language: "before.theySpeak" };

export function Before({ lang, assistant, data, goal, onGoal, onGoalLeft, goalCovered, onCheck, onPick, onHear, hearing, onWhere = null, findPlaces = null, onWhich = null, onConfirm = null, first, keepsNothing, oneColumn }: BeforeProps) {
  const id = useId();
  const { them, file, where } = data;
  const head = useRef<HTMLHeadingElement>(null);
  const [writes, setWrites] = useState(false);
  const name = them?.name ?? "";
  const sentences = (data.sentences === "writing" ? [] : data.sentences ?? []).filter((s) => !keepsNothing || !s.asksToRecord);
  const w = (key: WordKey, fill?: Record<string, string | number>) => word(key, lang, fill);
  // Every kind has to be looked at: with none of them nothing is known.
  const ready = (Object.keys(ICON) as Check["kind"][]).every((kind) => data.checks.some((c) => c.kind === kind)) && data.checks.every((c) => c.state === "ok");
  const wrong = data.checks.some((c) => c.state === "wrong");
  const covered = Boolean(goalCovered && goal && !writes);
  const says = ready ? "L.ready" : wrong ? "before.fixFirst" : data.unheard ? null : "before.checking";
  // One question at a time: what the deal is comes before what is only good to know.
  const which = onWhich ? data.which?.[0] : undefined;
  const confirm = onConfirm && !which ? data.confirm?.find((one) => !one.answer) : undefined;
  const lasts = data.lastAgreed ? [data.lastAgreed] : [];
  const opens = confirm ? data.open.filter((one) => one.id !== confirm.id) : data.open;
  /** Only then is a place without anything in it called empty. */
  const all = file.state !== "none";
  const nothing = !all && lasts.length + opens.length === 0;
  // The question goes with its answer; the keyboard stays at this side's heading.
  const answered = (tell: () => void) => { head.current?.focus(); tell(); };
  const me = (
    <section key="me" className="mdp-side mdp-side--me" aria-labelledby={`${id}-you`}>
      <div className="mdp-head">
        <span className="mdp-face" data-side="me" aria-hidden="true">{data.me.initial}</span>
        <h2 id={`${id}-you`}>{w("L.you")}</h2>
        <span className="mdp-ready" role="status" data-ready={ready || undefined} data-wrong={wrong || undefined}>
          {ready && <FrameIcon name="check" />}{says && w(says)}
        </span>
      </div>
      <div className="mdp-list">
        {data.checks.map((c) => (
          <CheckRow key={c.kind} state={c.state} onPress={onCheck && (() => onCheck(c.kind))}>
            <FrameIcon name={ICON[c.kind]} />
            <span className="mdp-words"><span className="mdp-quiet">{w(NAME[c.kind], { name: name || w("before.they") })}</span><span className="mdp-value"><Words lang={lang}>{c.value}</Words></span>{c.state === "wrong" && c.help && <span className="mdp-help"><Words lang={lang}>{c.help}</Words></span>}</span>
            <FrameIcon name={c.state === "ok" ? "check" : c.state === "wrong" ? "warn" : "more"} />
          </CheckRow>
        ))}
      </div>
      {!keepsNothing && <label className="mdp-goal"><span className="mdp-quiet">{w("L.goalQ")}</span><input type="text" value={covered ? "" : goal} placeholder={covered ? w("side.privateOnly") : undefined} dir={goal && !covered ? "auto" : undefined} maxLength={GOAL_LETTERS}
        onFocus={() => setWrites(true)} onChange={(e) => onGoal(e.target.value)} onBlur={() => { setWrites(false); onGoalLeft?.(); }} /></label>}
    </section>
  );
  const theirs = (
    <section key="them" className="mdp-side" aria-labelledby={`${id}-them`}>
      <div className="mdp-head">
        <span className="mdp-face" data-side="them" aria-hidden="true">{them?.initial ?? "?"}</span>
        <h2 id={`${id}-them`} ref={head} tabIndex={-1}>{them ? w("L.brief", { name }) : w("L.pickT")}</h2>
        {them && where?.state === "known" && <There lang={lang} place={where.place} tz={where.tz} />}
        {them && file.state === "reading" && <span className="mdp-quiet" role="status">{w("before.reading", { assistant, read: file.read, of: file.of })}</span>}
      </div>
      {first}
      {!them ? (
        <div className="mdp-empty"><p>{w("before.pickWhy", { assistant })}</p><Act look="main" reason={onPick ? null : w("after.notYet")} onPress={() => onPick?.()}>{w("before.pick")}</Act></div>
      ) : (
        <>
          {which && onWhich ? <Fresh key={which.id}><WhichOne lang={lang} which={which} onWhich={(answer) => answered(() => onWhich(which.id, answer))} /></Fresh>
            : confirm && onConfirm ? <Fresh key={confirm.id}><LearnedCard lang={lang} learned={confirm} onAnswer={(answer) => answered(() => onConfirm(confirm.id, answer))} /></Fresh>
            : where?.state === "ask" && onWhere && <Fresh key={them.id}><WhereAsk lang={lang} name={name} guess={where.guess} find={findPlaces} onWhere={(answer) => answered(() => onWhere(answer))} /></Fresh>}
          {nothing && <p className="mdp-quiet">{w("window.emptyFile", { assistant })}</p>}
          {!keepsNothing && <p className="mdp-quiet"><Words lang={lang}>{w("before.names", { name })}</Words></p>}
          {!nothing && <div className="mdp-two">
            {(all || lasts.length > 0) && <Brief lang={lang} icon="readBack" tone="good" name={w("before.lastAgreed")} known={lasts} none={w(file.state === "reading" ? "before.notReadYet" : "before.noDeal")} />}
            {(all || opens.length > 0) && <Brief lang={lang} icon="clock" tone="care" name={w("L.openT")} known={opens} onAnswer={onConfirm} heading={head} none={w(file.state === "reading" ? "before.notReadYet" : "before.nothingOpen")} />}
          </div>}
          {data.sentences && <>
          <h3 className="mdp-title">{w("L.lines")}</h3>
          {(data.sentences === "writing" || sentences.length === 0) && <p className="mdp-quiet" role="status">{w(data.sentences === "writing" ? "before.sentencesLater" : "before.noSentences", { assistant })}</p>}
          {sentences.length > 0 && <ul className="mdp-sentences">
            {sentences.map((s) => (
              <li key={s.id} className="mdp-sentence">
                <span className="mdp-words"><span className="mdp-say" {...langProps(s.text.lang)}><Words lang={s.text.lang}>{s.text.text}</Words></span>{s.meaning && <span className="mdp-meaning" {...langProps(s.meaning.lang)}><Words lang={s.meaning.lang}>{s.meaning.text}</Words></span>}</span>
                {onHear && <Act look="tint" icon={hearing === s.id ? "stop" : "play"} label={`${w(hearing === s.id ? "before.stop" : "L.hear")}: ${s.text.text}`} onPress={() => onHear(s.id)}>{w(hearing === s.id ? "before.stop" : "L.hear")}</Act>}
              </li>
            ))}
          </ul>}
          </>}
        </>
      )}
    </section>
  );
  // In one column the step would stand below the edge, with Start grey and nobody seeing why. In the markup, so that Tab goes as the eye does.
  return <div className="mdp">{first && oneColumn ? [theirs, me] : [me, theirs]}</div>;
}

/** What works, and the way to change it. A check that cannot be opened yet is only read. */
function CheckRow({ state, onPress, children }: { state: Check["state"]; onPress: (() => void) | null; children: ReactNode }) {
  return onPress ? <button type="button" className="mdp-check" data-state={state} onClick={onPress}>{children}</button> : <div className="mdp-check" data-state={state}>{children}</div>;
}

function Brief({ lang, icon, tone, name, known, onAnswer = null, heading, none }: { lang: WindowLang; icon: FrameIconName; tone: "good" | "care"; name: string; known: Known[]; onAnswer?: Answers; heading?: RefObject<HTMLElement | null>; none: string }) {
  return (
    <section className="mdp-brief" aria-label={name}>
      <h3 data-tone={known.length > 0 ? tone : undefined}><FrameIcon name={icon} />{name}</h3>
      {known.length === 0 && <p className="mdp-quiet">{none}</p>}
      {known.map((k) => (
        <Looked key={k.id} lang={lang} known={k} onAnswer={onAnswer} heading={heading}>
          {(mark) => <div className="mdp-known"><strong><Words lang={lang} whole>{k.text}</Words></strong>{mark}<span className="mdp-quiet"><Words lang={lang}>{k.from}</Words></span></div>}
        </Looked>
      ))}
    </section>
  );
}
