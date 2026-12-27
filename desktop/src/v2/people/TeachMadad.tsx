// Teach Madad about one person (design picture 24): add calls, files, text or your own voice; check what was found, a few
// facts at a time; try what the call will show.
import { useEffect, useRef, useState } from "react";
import { Button, Icon, Icons, type IconType } from "../components";
import { CHECK_AT_ONCE, shortName, type Choice, type FactToCheck, type Person, type Proof, type Rating, type SourceRow, type Teaching, type TryAnswer, type Verdict } from "./data";
import { HearIcon } from "./callIcons";
import { useWords } from "./context";
import { ChooseCalls, WriteWords } from "./dialogs";
import { inOrder, NotCheckedYet, proofWords, Quiet, ReadMark, Said, saidIn, useOnce } from "./parts";
import { OldCallsOffer, WhichOneIsYou } from "./OldCalls";
import { useOldCalls, type OldCallsNow, type OldCallsWay } from "./useOldCalls";
import { DropField, isHeard, type FileActions } from "./PersonPage";
import { TryCard, useTrial } from "./TryIt";
import { dayFull } from "./when";
import { timestamp } from "../../lib/format";
import type { WordKey } from "./words";

export interface TeachActions {
  back: () => void;
  openCall?: () => void;
  /** Starts a recording of the person talking about them; left out, the button is not there. */
  talk?: () => void;
  files: FileActions;
  addCalls: (ids: string[]) => Promise<void>;
  addText?: (text: string) => Promise<void>;
  /** Left out, nothing is said about earlier calls. `onRead`: there can be new facts. */
  oldCalls?: OldCallsWay;
  onRead: () => void;
  verdict: (fact: FactToCheck, verdict: Verdict) => Promise<void>;
  choose: (choice: Choice, factId: string) => Promise<void>;
  openProof: (proof: Proof) => (() => void) | undefined;
  /** Left out, there is no third step. */
  tryIt?: (words: string) => Promise<TryAnswer>;
  rateTry?: (answer: TryAnswer, rating: Rating) => Promise<void>;
  /** Says that something was not saved; a window with a form says it itself. */
  failed: (e: unknown) => void;
}

const SOURCE_ICON: Record<SourceRow["kind"], IconType> = { document: Icons.TranscriptIcon, call: Icons.PhoneIcon, voice_note: Icons.MicIcon, voice: Icons.MicIcon, text: Icons.ChatAppIcon };

function Step({ n, title, about, children }: { n: number; title: string; about: string; children: React.ReactNode }) {
  return (
    <section className="el-people-step" aria-labelledby={`el-people-step-${n}`}>
      <div className="el-people-step__head">
        <span className="el-people-number el-people-number--on el-people-number--big" aria-hidden="true">{n}</span>
        <div><h2 id={`el-people-step-${n}`}>{title}</h2><p className="el-secondary">{about}</p></div>
      </div>
      {children}
    </section>
  );
}

function SourceLine({ source }: { source: SourceRow }) {
  const words = useWords();
  const { w, n, dots } = words;
  const about = source.kind === "document" ? source.pages !== null && n("pages", source.pages)
    : source.kind === "voice" ? dots(w("source.voice"), source.ms !== null && timestamp(source.ms))
      : source.kind === "text" ? dots(w("source.text"), source.messages !== null && n("messages", source.messages))
        : dots(source.kind === "voice_note" && w("source.voice_note"), source.at && dayFull(source.at, words.lang), source.ms !== null && n("minutes", Math.max(1, Math.round(source.ms / 60_000))));
  return (
    <li className="el-people-source">
      <Icon icon={SOURCE_ICON[source.kind]} size="md" />
      <span className="el-people-source__main"><b><bdi>{source.name}</bdi></b>{about && <span className="el-caption">{about}</span>}</span>
      {source.state && <ReadMark state={source.state} />}
    </li>
  );
}

/** The newest of them stand there at once; a long file shows the rest at one press. */
const SOURCES_AT_ONCE = 8;

function Sources({ sources }: { sources: readonly SourceRow[] }) {
  const { w } = useWords();
  const [all, setAll] = useState(false);
  if (sources.length === 0) return null;
  const shown = all || sources.length <= SOURCES_AT_ONCE ? sources : sources.slice(0, SOURCES_AT_ONCE - 1);
  return (
    <>
      <ul className="el-people-step__list" aria-label={w("step1")}>{shown.map((s) => <SourceLine key={s.id} source={s} />)}</ul>
      {shown.length < sources.length && <Button variant="quiet" onClick={() => setAll(true)}>{w("showAll", { n: sources.length })}</Button>}
    </>
  );
}

function TwoValues({ choice, onChoose }: { choice: Choice; onChoose: (factId: string) => Promise<void> }) {
  const words = useWords();
  const { w } = words;
  const [busy, once] = useOnce();
  // Marked from the press on, until it is saved. Before it none is: which one is right only our user says.
  const [picked, setPicked] = useState<string>();
  const title: WordKey = choice.about === "price" ? "twoPrices" : choice.about === "date" ? "twoDates" : "twoAnswers";
  return (
    <div className="el-people-choice" role="group" aria-labelledby="el-people-choice-title">
      <p id="el-people-choice-title" className="el-people-choice__title"><Icon icon={Icons.WarningIcon} />{w(title)}</p>
      {choice.options.map((o) => (
        <button key={o.factId} type="button" className="el-people-choice__one" aria-busy={busy || undefined} data-picked={(busy && picked === o.factId) || undefined} onClick={() => once(() => { setPicked(o.factId); return onChoose(o.factId); })}>
          <b dir="auto">{inOrder(o.value)}</b><span className="el-caption">{proofWords(o.proof, words, { weekday: false })}</span>
        </button>
      ))}
    </div>
  );
}

function FactCard({ fact, open, onVerdict, onFailed }: { fact: FactToCheck; open?: () => void; onVerdict: (verdict: Verdict) => Promise<void>; onFailed: (e: unknown) => void }) {
  const words = useWords();
  const { w } = words;
  const [fixing, setFixing] = useState(false);
  const [busy, once] = useOnce();
  const answer = (verdict: Verdict) => once(() => onVerdict(verdict).catch(onFailed));
  const hear = isHeard(fact.proof);
  return (
    <li className="el-people-check" data-unchecked={fact.unchecked}>
      <span className="el-caption" dir="auto">{inOrder(fact.topic)}</span>
      <b dir="auto">{inOrder(fact.value)}</b>
      {fact.unchecked && <NotCheckedYet />}
      <span className="el-people-check__proof">
        <span className="el-caption">{proofWords(fact.proof, words, { weekday: false })}</span>
        {open && <Button size="sm" variant="quiet" icon={hear ? HearIcon : Icons.TranscriptIcon} aria-label={w(hear ? "hearOf" : "openOf", { what: fact.value })} onClick={open}>{w(hear ? "hear" : "open")}</Button>}
      </span>
      <div className="el-people-check__actions">
        <Button className="el-people-soft" aria-busy={busy || undefined} aria-label={w("rightOf", { what: fact.topic })} onClick={() => answer({ say: "right" })}>{w("right")}</Button>
        <Button aria-label={w("fixOf", { what: fact.topic })} onClick={() => setFixing(true)}>{w("fix")}</Button>
        <Button variant="quiet" className="el-people-check__skip" aria-label={w("notImportantOf", { what: fact.topic })} onClick={() => answer({ say: "not_important" })}>{w("notImportant")}</Button>
      </div>
      {fixing && <WriteWords title={fact.topic} label={w("fixValue")} save={w("save")} start={fact.value} rows={2} onSave={(value) => onVerdict({ say: "fixed", value })} onClose={() => setFixing(false)} />}
    </li>
  );
}

function CheckStep({ teaching, actions, old }: { teaching: Teaching; actions: TeachActions; old: OldCallsNow }) {
  const { w } = useWords();
  const shown = teaching.toCheck.slice(0, CHECK_AT_ONCE);
  const list = useRef<HTMLDivElement>(null);
  const [said, setSaid] = useState("");
  // The card that was answered goes: the next one's first button takes the focus, so a keyboard goes straight on.
  const next = () => {
    setSaid(w("saved"));
    requestAnimationFrame(() => (list.current?.querySelector<HTMLElement>("button") ?? list.current)?.focus());
  };
  const ask = old.calls?.ask[0];
  return (
    <div className="el-people-step__list" ref={list} tabIndex={-1}>
      {ask && <WhichOneIsYou key={ask.callId} ask={ask} onAnswer={(label) => old.iAm(ask, label).then(next, actions.failed)} />}
      {teaching.choice && <TwoValues choice={teaching.choice} onChoose={(factId) => actions.choose(teaching.choice!, factId).then(next, actions.failed)} />}
      {shown.length > 0 && (
        <ul className="el-people-step__list" aria-label={w("step2About")}>
          {shown.map((fact) => <FactCard key={fact.id} fact={fact} open={actions.openProof(fact.proof)} onVerdict={(verdict) => actions.verdict(fact, verdict).then(next)} onFailed={actions.failed} />)}
        </ul>
      )}
      {!ask && !teaching.choice && shown.length === 0 && (teaching.sources.length > 0
        ? <Quiet title={w("allChecked")}>{w("allCheckedAbout")}</Quiet> : <p className="el-secondary">{w("nothingFound")}</p>)}
      <span className="el-visually-hidden" role="status">{said}</span>
    </div>
  );
}

/** Whether everything that was added is read; nothing while that is not known. */
function Readiness({ teaching, name }: { teaching: Teaching; name: string }) {
  const { w } = useWords();
  const reading = teaching.sources.some((s) => s.state === "reading");
  if (!reading && (!teaching.sources.some((s) => s.state === "read") || teaching.sources.some((s) => s.state === null))) return null;
  return <p className="el-people-ready" data-tone={reading ? "quiet" : "good"} role="status">{reading ? <Icon icon={Icons.PendingIcon} /> : <Icon icon={Icons.BothAgreedIcon} />}{reading ? w("madadReading") : w("madadReady", { name })}</p>;
}

function TryStep({ person, teaching, actions, tryIt, name }: { person: Person; teaching: Teaching; actions: TeachActions; tryIt: (words: string) => Promise<TryAnswer>; name: string }) {
  const { w, lang } = useWords();
  const first = (person.tries[0]?.text ?? "").replace(/^[“"«”]|[”"»“]$/g, "");
  const [draft, setDraft] = useState(first);
  const [trial, run] = useTrial(tryIt);
  const [rated, setRated] = useState<"good" | "corrected" | null>(null);
  const [correcting, setCorrecting] = useState(false);
  const start = useRef(run);
  useEffect(() => { if (first) start.current(first); }, [first]);
  const go = (words: string) => { if (words.trim()) { setRated(null); run(words.trim()); } };
  // What was just confirmed or chosen counts in the answer that stands here too.
  const facts = [teaching.choice?.topicId, ...teaching.toCheck.map((f) => f.id)].join(" ");
  const before = useRef(facts);
  useEffect(() => {
    if (before.current === facts) return;
    before.current = facts;
    if (trial.state === "there") start.current(trial.words);
  }, [facts, trial]);
  const field = "el-people-could-say";
  return (
    <Step n={3} title={w("step3")} about={w("step3About")}>
      <form className="el-people-step__say" onSubmit={(e) => { e.preventDefault(); go(draft); }}>
        <label className="el-caption" htmlFor={field}>{w("couldSay", { name })}</label>
        <div className="el-input el-people-step__field">
          <input id={field} dir="auto" value={draft} maxLength={300} autoComplete="off" onChange={(e) => setDraft(e.target.value)} />
          <Button type="submit" variant="quiet" icon={Icons.SendIcon} aria-label={w("step3")} />
        </div>
      </form>
      <div role="status" className="el-people-step__list"><TryCard trial={trial} apart /></div>
      {actions.rateTry && trial.state === "there" && (rated
        ? <p className="el-secondary" role="status">{w(rated === "good" ? "thanks" : "thanksReads")}</p>
        : (
          <div className="el-people-step__rate">
            <Button size="lg" onClick={() => void actions.rateTry!(trial.answer, { good: true }).then(() => setRated("good"), actions.failed)}>{w("goodAnswer")}</Button>
            <Button size="lg" onClick={() => setCorrecting(true)}>{w("correctIt")}</Button>
          </div>
        ))}
      {teaching.examples.length > 0 && (
        <ul className="el-people-examples">
          {teaching.examples.map((e) => (
            <li key={e.text}><button type="button" lang={saidIn(e)} onClick={() => { setDraft(e.text); go(e.text); }}><Said text={`“${e.text}”`} lang={e.lang} /><span className="el-caption" lang={lang} data-kind={e.kind}>{w(`gist.${e.kind}` as WordKey)}</span></button></li>
          ))}
        </ul>
      )}
      <Readiness teaching={teaching} name={name} />
      {correcting && trial.state === "there" && (
        <WriteWords title={w("correctIt")} label={w("whatIsRight")} about={w("correctAbout")} save={w("save")} rows={3} onClose={() => setCorrecting(false)}
          onSave={async (text) => { await actions.rateTry?.(trial.answer, { good: false, text }); setCorrecting(false); setRated("corrected"); }} />
      )}
    </Step>
  );
}

export function TeachMadad({ person, teaching, actions }: { person: Person; teaching: Teaching; actions: TeachActions }) {
  const { w } = useWords();
  const name = shortName(person.row.name);
  const [open, setOpen] = useState<"calls" | "text" | null>(null);
  const input = useRef<HTMLInputElement>(null);
  const { files, addText, tryIt } = actions;
  const old = useOldCalls(actions.oldCalls, actions.onRead);
  const choose = () => { if (!files.busy) (files.choose ?? (() => input.current?.click()))(); };
  const ways: [IconType, WordKey, (() => void) | undefined][] = [
    [Icons.PhoneIcon, "chooseCalls", () => setOpen("calls")], [Icons.TranscriptIcon, "uploadFiles", choose],
    [Icons.ChatAppIcon, "pasteText", addText && (() => setOpen("text"))], [Icons.MicIcon, "justTalk", actions.talk],
  ];
  return (
    <>
      <header className="el-people-head">
        <Button size="lg" className="el-people-back" icon={Icons.ChevronStartIcon} directional aria-label={w("backTo", { name })} onClick={actions.back} />
        <div className="el-people-head__titles">
          <h1>{w("teachAbout", { name })}</h1>
          <p className="el-secondary">{w("teachOnce")}</p>
        </div>
        {actions.openCall && <Button variant="primary" size="lg" icon={Icons.PhoneIcon} onClick={actions.openCall}>{w("openCall")}</Button>}
      </header>
      <div className="el-people-steps" data-steps={tryIt ? 3 : 2}>
        <Step n={1} title={w("step1")} about={w(addText || actions.talk ? "step1About" : "step1AboutFew")}>
          <div className="el-people-ways">
            {ways.filter(([, , go]) => go).map(([icon, word, go]) => <button key={word} type="button" onClick={go}><Icon icon={icon} size="md" />{w(word)}</button>)}
          </div>
          {!files.choose && <input ref={input} type="file" multiple hidden onChange={(e) => { const picked = [...(e.target.files ?? [])]; e.target.value = ""; if (picked.length) files.add(picked); }} />}
          <OldCallsOffer now={old} failed={actions.failed} />
          <Sources sources={teaching.sources} />
          <DropField tall title={w("dropMore")} kinds={w("dropMoreKinds")} files={files} />
        </Step>
        <Step n={2} title={w("step2")} about={w("step2About")}>
          <CheckStep teaching={teaching} actions={actions} old={old} />
          {!tryIt && <Readiness teaching={teaching} name={name} />}
        </Step>
        {tryIt && <TryStep person={person} teaching={teaching} actions={actions} tryIt={tryIt} name={name} />}
      </div>
      {open === "calls" && <ChooseCalls calls={teaching.calls} onAdd={async (ids) => { await actions.addCalls(ids); setOpen(null); }} onClose={() => setOpen(null)} />}
      {open === "text" && addText && <WriteWords title={w("pasteText")} label={w("yourText")} about={w("pasteAbout", { name })} save={w("addIt")} rows={8} onSave={async (text) => { await addText(text); setOpen(null); }} onClose={() => setOpen(null)} />}
    </>
  );
}
