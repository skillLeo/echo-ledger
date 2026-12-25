// Teach Madad about one person (design picture 24): add calls, files, text or your own voice; check what was found, a few
// facts at a time; try what the call will show.
import { useEffect, useRef, useState } from "react";
import { Button, Icon, Icons, type IconType } from "../components";
import { CHECK_AT_ONCE, shortName, type Choice, type FactToCheck, type NewSource, type Person, type Proof, type SourceRow, type Teaching, type TryAnswer, type Verdict } from "./data";
import { useWords } from "./context";
import { ChooseCalls, WriteWords } from "./dialogs";
import { proofWords, Quiet, Said } from "./parts";
import { DropField } from "./PersonPage";
import { TryCard, useTrial } from "./TryIt";
import { dayFull } from "./when";
import { timestamp } from "../../lib/format";
import type { WordKey } from "./words";

export interface TeachActions {
  back: () => void;
  openCall?: () => void;
  /** Starts a recording of the person talking about them; left out, the button is not there. */
  talk?: () => void;
  add: (source: NewSource) => Promise<void>;
  verdict: (fact: FactToCheck, verdict: Verdict) => Promise<void>;
  choose: (choice: Choice, factId: string) => Promise<void>;
  openProof: (proof: Proof) => void;
  tryIt: (words: string) => Promise<TryAnswer>;
  rateTry: (words: string, answer: { good: true } | { good: false; text: string }) => Promise<void>;
  /** Says that something was not saved; a window with a form says it itself. */
  failed: (e: unknown) => void;
}

const SOURCE_ICON: Record<SourceRow["kind"], IconType> = { document: Icons.TranscriptIcon, call: Icons.PhoneIcon, voice: Icons.MicIcon, text: Icons.ChatAppIcon };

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
        : dots(source.at && dayFull(source.at, words.lang), source.ms !== null && n("minutes", Math.max(1, Math.round(source.ms / 60_000))));
  const icon = source.state === "read" ? Icons.CheckIcon : source.state === "reading" ? Icons.PendingIcon : Icons.WarningIcon;
  return (
    <li className="el-people-source">
      <Icon icon={SOURCE_ICON[source.kind]} size="md" />
      <span className="el-people-source__main"><b><bdi>{source.name}</bdi></b>{about && <span className="el-caption">{about}</span>}</span>
      <span className="el-people-source__state" data-state={source.state}><Icon icon={icon} />{w(source.state)}</span>
    </li>
  );
}

function TwoValues({ choice, onChoose }: { choice: Choice; onChoose: (factId: string) => void }) {
  const words = useWords();
  const { w } = words;
  const title: WordKey = choice.about === "price" ? "twoPrices" : choice.about === "date" ? "twoDates" : "twoAnswers";
  return (
    <div className="el-people-choice" role="group" aria-labelledby="el-people-choice-title">
      <p id="el-people-choice-title" className="el-people-choice__title"><Icon icon={Icons.WarningIcon} />{w(title)}</p>
      {choice.options.map((o) => (
        <button key={o.factId} type="button" className="el-people-choice__one" onClick={() => onChoose(o.factId)}>
          <b dir="auto">{o.value}</b><span className="el-caption">{proofWords(o.proof, words, { weekday: false })}</span>
        </button>
      ))}
    </div>
  );
}

function FactCard({ fact, onVerdict, onFailed }: { fact: FactToCheck; onVerdict: (verdict: Verdict) => Promise<void>; onFailed: (e: unknown) => void }) {
  const words = useWords();
  const { w } = words;
  const [fixing, setFixing] = useState(false);
  return (
    <li className="el-people-check">
      <span className="el-caption" dir="auto">{fact.topic}</span>
      <b dir="auto">{fact.value}</b>
      <span className="el-caption">{proofWords(fact.proof, words, { weekday: false })}</span>
      <div className="el-people-check__actions">
        <Button className="el-people-soft" aria-label={w("rightOf", { what: fact.topic })} onClick={() => void onVerdict({ say: "right" }).catch(onFailed)}>{w("right")}</Button>
        <Button aria-label={w("fixOf", { what: fact.topic })} onClick={() => setFixing(true)}>{w("fix")}</Button>
        <Button variant="quiet" className="el-people-check__skip" aria-label={w("notImportantOf", { what: fact.topic })} onClick={() => void onVerdict({ say: "not_important" }).catch(onFailed)}>{w("notImportant")}</Button>
      </div>
      {fixing && <WriteWords title={fact.topic} label={w("fixValue")} save={w("save")} start={fact.value} rows={2} onSave={(value) => onVerdict({ say: "fixed", value })} onClose={() => setFixing(false)} />}
    </li>
  );
}

function CheckStep({ teaching, actions }: { teaching: Teaching; actions: TeachActions }) {
  const { w } = useWords();
  const shown = teaching.toCheck.slice(0, CHECK_AT_ONCE);
  const list = useRef<HTMLDivElement>(null);
  const [said, setSaid] = useState("");
  // The card that was answered goes: the next one's first button takes the focus, so a keyboard goes straight on.
  const next = () => {
    setSaid(w("saved"));
    requestAnimationFrame(() => (list.current?.querySelector<HTMLElement>("button") ?? list.current)?.focus());
  };
  return (
    <div className="el-people-step__list" ref={list} tabIndex={-1}>
      {teaching.choice && <TwoValues choice={teaching.choice} onChoose={(factId) => void actions.choose(teaching.choice!, factId).then(next, actions.failed)} />}
      {shown.length > 0 && (
        <ul className="el-people-step__list" aria-label={w("step2About")}>
          {shown.map((fact) => <FactCard key={fact.id} fact={fact} onVerdict={(verdict) => actions.verdict(fact, verdict).then(next)} onFailed={actions.failed} />)}
        </ul>
      )}
      {!teaching.choice && shown.length === 0 && (teaching.sources.length > 0
        ? <Quiet title={w("allChecked")}>{w("allCheckedAbout")}</Quiet> : <p className="el-secondary">{w("nothingFound")}</p>)}
      <span className="el-visually-hidden" role="status">{said}</span>
    </div>
  );
}

function TryStep({ person, teaching, actions, name }: { person: Person; teaching: Teaching; actions: TeachActions; name: string }) {
  const { w } = useWords();
  const first = (person.tries[0]?.text ?? "").replace(/^[“"«”]|[”"»“]$/g, "");
  const [draft, setDraft] = useState(first);
  const [trial, run] = useTrial(actions.tryIt);
  const [rated, setRated] = useState(false);
  const [correcting, setCorrecting] = useState(false);
  const start = useRef(run);
  useEffect(() => { if (first) start.current(first); }, [first]);
  const go = (words: string) => { if (words.trim()) { setRated(false); run(words.trim()); } };
  const reading = teaching.sources.some((s) => s.state === "reading");
  const read = teaching.sources.some((s) => s.state === "read");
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
      {trial.state === "there" && (rated
        ? <p className="el-secondary" role="status">{w("thanks")}</p>
        : (
          <div className="el-people-step__rate">
            <Button size="lg" onClick={() => void actions.rateTry(trial.words, { good: true }).then(() => setRated(true), actions.failed)}>{w("goodAnswer")}</Button>
            <Button size="lg" onClick={() => setCorrecting(true)}>{w("correctIt")}</Button>
          </div>
        ))}
      {teaching.examples.length > 0 && (
        <ul className="el-people-examples">
          {teaching.examples.map((e) => (
            <li key={e.text}><button type="button" onClick={() => { setDraft(e.text); go(e.text); }}><Said text={`“${e.text}”`} lang={e.lang} /><span className="el-caption" data-kind={e.kind}>{w(`gist.${e.kind}` as WordKey)}</span></button></li>
          ))}
        </ul>
      )}
      {(reading || read) && (
        <p className="el-people-ready" data-tone={reading ? "quiet" : "good"} role="status">{reading ? <Icon icon={Icons.PendingIcon} /> : <Icon icon={Icons.BothAgreedIcon} />}{reading ? w("madadReading") : w("madadReady", { name })}</p>
      )}
      {correcting && trial.state === "there" && (
        <WriteWords title={w("correctIt")} label={w("correctAbout")} save={w("save")} rows={3} start={trial.answer.say[0]?.text ?? ""} onClose={() => setCorrecting(false)}
          onSave={async (text) => { await actions.rateTry(trial.words, { good: false, text }); setCorrecting(false); setRated(true); }} />
      )}
    </Step>
  );
}

export function TeachMadad({ person, teaching, actions }: { person: Person; teaching: Teaching; actions: TeachActions }) {
  const { w } = useWords();
  const name = shortName(person.row.name);
  const [open, setOpen] = useState<"calls" | "text" | null>(null);
  const files = useRef<HTMLInputElement>(null);
  const addFiles = (picked: File[]) => void actions.add({ kind: "files", files: picked }).catch(actions.failed);
  const add = async (source: NewSource) => { await actions.add(source); setOpen(null); };
  const ways: [IconType, WordKey, (() => void) | undefined][] = [
    [Icons.PhoneIcon, "chooseCalls", () => setOpen("calls")], [Icons.TranscriptIcon, "uploadFiles", () => files.current?.click()],
    [Icons.ChatAppIcon, "pasteText", () => setOpen("text")], [Icons.MicIcon, "justTalk", actions.talk],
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
      <div className="el-people-steps">
        <Step n={1} title={w("step1")} about={w("step1About")}>
          <div className="el-people-ways">
            {ways.filter(([, , go]) => go).map(([icon, word, go]) => <button key={word} type="button" onClick={go}><Icon icon={icon} size="md" />{w(word)}</button>)}
          </div>
          <input ref={files} type="file" multiple hidden onChange={(e) => { const picked = [...(e.target.files ?? [])]; e.target.value = ""; if (picked.length) addFiles(picked); }} />
          {teaching.sources.length > 0 && <ul className="el-people-step__list" aria-label={w("step1")}>{teaching.sources.map((s) => <SourceLine key={s.id} source={s} />)}</ul>}
          <DropField tall title={w("dropMore")} kinds={w("dropMoreKinds")} onFiles={addFiles} />
        </Step>
        <Step n={2} title={w("step2")} about={w("step2About")}><CheckStep teaching={teaching} actions={actions} /></Step>
        <TryStep person={person} teaching={teaching} actions={actions} name={name} />
      </div>
      {open === "calls" && <ChooseCalls calls={teaching.calls} onAdd={(ids) => add({ kind: "calls", ids })} onClose={() => setOpen(null)} />}
      {open === "text" && <WriteWords title={w("pasteText")} label={w("yourText")} about={w("pasteAbout", { name })} save={w("addIt")} rows={8} onSave={(text) => add({ kind: "text", text })} onClose={() => setOpen(null)} />}
    </>
  );
}
