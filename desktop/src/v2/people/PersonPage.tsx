// Everything about one person or project (design picture 23): what Madad reads and in which order, what it knows with
// the proof of each fact, the calls, the documents, the person's own rules, and a sentence to try before the call.
import { useId, useRef, useState, type DragEvent, type ReactNode } from "react";
import { Breadcrumbs, Button, Icon, Icons, Menu, Tabs, Toggle } from "../components";
import { LABELS, shortName, shownTopics, type CallRow, type DocumentRow, type Person, type PersonLabel, type Proof, type Rule, type Topic, type TryAnswer } from "./data";
import { useWords } from "./context";
import { callIcon, LABEL_WORD, proofsWords, Quiet, Said, Square, StateMark } from "./parts";
import { TryIt } from "./TryIt";
import { Whereabouts, type WhereActions } from "./Whereabouts";
import { dayFull, dayShort, dayYear } from "./when";
import { fieldDir } from "../../i18n";
import { timestamp } from "../../lib/format";

export type PersonTab = "facts" | "calls" | "documents" | "rules";

export interface PersonActions extends WhereActions {
  back: () => void;
  rename: () => void;
  teach: () => void;
  /** Left out, the button is not there. */
  openCall?: () => void;
  setLabel: (label: PersonLabel | null) => void;
  setAuto: (on: boolean) => void;
  openProof: (proof: Proof) => void;
  openCallRow: (call: CallRow) => void;
  openDocument: (doc: DocumentRow) => void;
  addFiles: (files: File[]) => void;
  addRule: (text: string) => Promise<void>;
  fixRule: (rule: Rule) => void;
  deleteRule: (rule: Rule) => void;
  tryIt: (words: string) => Promise<TryAnswer>;
  /** Says that something was not saved. */
  failed: (e: unknown) => void;
}

function FactRow({ topic, name, onOpen }: { topic: Topic; name: string; onOpen: (proof: Proof) => void }) {
  const words = useWords();
  const { w } = words;
  const proof = topic.proofs[0];
  const paper = proof.kind === "document" || proof.kind === "email" || proof.kind === "web";
  return (
    <li className="el-people-fact">
      <div className="el-people-fact__what">
        <span className="el-caption" dir="auto">{topic.name}</span>
        <b dir="auto">{topic.value}</b>
        {topic.before && <span className="el-caption">{w("before", { value: topic.before.value, day: dayShort(topic.before.at, words.lang) })}</span>}
        {topic.promised > 0 && <span className="el-caption">{words.n("promised", topic.promised)}</span>}
      </div>
      <div className="el-people-fact__why">
        {topic.quote && <p className="el-people-fact__quote" title={topic.quote.text}><Said text={topic.quote.text} lang={topic.quote.lang} /></p>}
        <span className="el-caption">{proofsWords(topic.proofs, words)}</span>
      </div>
      <StateMark topic={topic} name={name} />
      <Button className="el-people-soft" icon={paper ? Icons.TranscriptIcon : Icons.PlayIcon} aria-label={w(paper ? "openOf" : "hearOf", { what: topic.name })} onClick={() => onOpen(proof)}>{w(paper ? "open" : "hear")}</Button>
    </li>
  );
}

function CallLine({ call, onOpen }: { call: CallRow; onOpen: () => void }) {
  const words = useWords();
  const { w, n, dots } = words;
  const note = call.kind === "voice_note";
  return (
    <li className="el-people-row">
      <span className="el-people-row__icon" aria-hidden="true"><Icon icon={callIcon(call.kind)} size="md" /></span>
      <div className="el-people-row__main">
        <b dir="auto">{call.title}</b>
        <span className="el-caption">{dots(note ? w("source.voice_note") : call.app ?? w("source.call"), dayFull(call.at, words.lang), note ? timestamp(call.ms) : n("minutes", Math.max(1, Math.round(call.ms / 60_000))))}</span>
      </div>
      <span className="el-caption">{n("facts", call.facts)}</span>
      <Button className="el-people-soft" icon={Icons.PlayIcon} aria-label={w("hearOf", { what: call.title })} onClick={onOpen}>{w("hear")}</Button>
    </li>
  );
}

function DocumentLine({ doc, onOpen }: { doc: DocumentRow; onOpen: () => void }) {
  const words = useWords();
  const { w, n, dots } = words;
  return (
    <li className="el-people-row">
      <span className="el-people-row__icon" aria-hidden="true"><Icon icon={Icons.TranscriptIcon} size="md" /></span>
      <div className="el-people-row__main">
        <b><bdi>{doc.name}</bdi></b>
        <span className="el-caption">{dots(doc.pages !== null ? n("pages", doc.pages) : doc.rows !== null && n("rows", doc.rows), w("addedOn", { day: dayYear(doc.addedAt, words.lang) }), doc.usedIn > 0 && n("usedIn", doc.usedIn))}</span>
      </div>
      <Button className="el-people-soft" aria-label={w("openOf", { what: doc.name })} onClick={onOpen}>{w("open")}</Button>
    </li>
  );
}

/** Where files are dropped or chosen; the whole field is one button. */
export function DropField({ title, kinds, onFiles, tall = false }: { title: string; kinds: string; onFiles: (files: File[]) => void; tall?: boolean }) {
  const input = useRef<HTMLInputElement>(null);
  const [over, setOver] = useState(false);
  const drop = (e: DragEvent) => {
    e.preventDefault();
    setOver(false);
    const files = [...e.dataTransfer.files];
    if (files.length) onFiles(files);
  };
  return (
    <>
      <button type="button" className={`el-people-drop${tall ? " el-people-drop--tall" : ""}`} data-over={over || undefined} onClick={() => input.current?.click()}
        onDragOver={(e) => { e.preventDefault(); setOver(true); }} onDragLeave={() => setOver(false)} onDrop={drop}>
        <b>{title}</b>
        <span className="el-caption">{kinds}</span>
      </button>
      <input ref={input} type="file" multiple hidden data-testid="people-files" onChange={(e) => { const files = [...(e.target.files ?? [])]; e.target.value = ""; if (files.length) onFiles(files); }} />
    </>
  );
}

function RuleLine({ rule, n, onFix, onDelete }: { rule: Rule; n: number; onFix: () => void; onDelete: () => void }) {
  const { w } = useWords();
  const [seen, setSeen] = useState(!rule.private);
  return (
    <li className="el-people-row">
      <span className="el-people-number" aria-hidden="true">{n}</span>
      <div className="el-people-row__main">
        {/* A private rule stands behind one press: somebody may be looking at the screen. */}
        {seen ? <span className="el-people-row__rule" dir="auto">{rule.text}</span> : <b>{w("hidden")}</b>}
        {rule.private && <span className="el-caption el-people-row__private"><Icon icon={Icons.LockIcon} />{w("onlyYou")}</span>}
      </div>
      {rule.private && <Button variant="quiet" icon={seen ? Icons.EyeOffIcon : Icons.EyeIcon} aria-label={w(seen ? "hideOf" : "showOf", { n })} onClick={() => setSeen(!seen)}>{w(seen ? "hide" : "show")}</Button>}
      <Button aria-label={w("fixRule", { n })} onClick={onFix}>{w("fix")}</Button>
      <Menu label={w("more")} button={{ variant: "quiet", icon: Icons.MoreIcon }} items={[{ label: w("remove"), icon: Icons.TrashIcon, danger: true, onPick: onDelete }]} />
    </li>
  );
}

function RulesTab({ person, actions, name }: { person: Person; actions: PersonActions; name: string }) {
  const { w, lang } = useWords();
  const [draft, setDraft] = useState("");
  const [busy, setBusy] = useState(false);
  const field = useId();
  const add = (text: string, typed: boolean) => {
    if (!text.trim() || busy) return;
    setBusy(true);
    // The words stay in the field until they are saved.
    void actions.addRule(text.trim()).then(() => { if (typed) setDraft(""); }, actions.failed).finally(() => setBusy(false));
  };
  const ideas = person.ruleIdeas.filter((idea) => !person.rules.some((r) => r.text === idea));
  return (
    <div className="el-people-rules">
      {person.rules.length > 0 && (
        <ol className="el-people-rows" aria-label={w("rules")}>
          {person.rules.map((rule, i) => <RuleLine key={rule.id} rule={rule} n={i + 1} onFix={() => actions.fixRule(rule)} onDelete={() => actions.deleteRule(rule)} />)}
        </ol>
      )}
      <form className="el-people-rules__add" onSubmit={(e) => { e.preventDefault(); add(draft, true); }}>
        <label className="el-visually-hidden" htmlFor={field}>{w("rulePlace")}</label>
        <div className="el-input"><input id={field} value={draft} placeholder={w("rulePlace")} dir={fieldDir(draft, w("rulePlace"), lang === "en" ? "en" : "ur")} maxLength={500} onChange={(e) => setDraft(e.target.value)} /></div>
        <Button type="submit" variant="primary" size="lg" loading={busy}>{w("addIt")}</Button>
      </form>
      <p className="el-secondary">{w("ruleNote", { name })}</p>
      {ideas.length > 0 && (
        <>
          <h2 className="el-people-rules__title">{w("ruleIdeas")}</h2>
          <ul className="el-people-rows">
            {ideas.map((idea) => (
              <li key={idea} className="el-people-row el-people-row--idea">
                <span className="el-people-row__main" dir="auto">{idea}</span>
                <Button className="el-people-soft" aria-label={`${w("addIt")}: ${idea}`} onClick={() => add(idea, false)}>{w("addIt")}</Button>
              </li>
            ))}
          </ul>
        </>
      )}
    </div>
  );
}

/** What Madad reads before the call, the nearest first. */
function ReadingOrder({ person }: { person: Person }) {
  const { w, n } = useWords();
  const steps = [
    [w("thisCall"), w("thisCallAbout")], [w("calls"), n("saved", person.calls.length)], [w("documents"), n("files", person.documents.length)], [w("rules"), n("rules", person.rules.length)],
  ];
  return (
    <section className="el-people-order" aria-label={w("order")}>
      <p>{w("order")}</p>
      <ol>
        {steps.map(([title, about], i) => (
          <li key={title}>
            <span className={`el-people-number${i === 0 ? " el-people-number--on" : ""}`} aria-hidden="true">{i + 1}</span>
            <span><b>{title}</b><span className="el-caption">{about}</span></span>
          </li>
        ))}
      </ol>
    </section>
  );
}

export function PersonPage({ person, tab, onTab, actions, menu }: { person: Person; tab: PersonTab; onTab: (tab: PersonTab) => void; actions: PersonActions; menu?: ReactNode }) {
  const words = useWords();
  const { w, n } = words;
  const name = shortName(person.row.name);
  const topics = shownTopics(person.topics);
  const label = person.row.label;
  return (
    <>
      <Breadcrumbs label={w("where")} crumbs={[{ label: w("title"), onOpen: actions.back }, { label: person.row.name }]} />
      <header className="el-people-head">
        <Square name={person.row.name} icon={Icons.FolderIcon} on big />
        <div className="el-people-head__titles">
          <div className="el-people-head__name">
            <h1 dir="auto">{person.row.name}</h1>
            <Menu label={w("who")} align="start" button={{ size: "sm", iconEnd: Icons.ChevronDownIcon, className: "el-people-label", text: label ? w(LABEL_WORD[label]) : w("label.none") }}
              items={[...LABELS.map((l) => ({ label: w(LABEL_WORD[l]), radio: true, checked: label === l, onPick: () => actions.setLabel(l) })), { label: w("label.none"), radio: true, checked: label === null, separator: true, onPick: () => actions.setLabel(null) }]} />
          </div>
          <p className="el-secondary">{w("aboutOne", { name })}</p>
          <Whereabouts name={name} where={person.where} guess={person.where_guess} setWhere={actions.setWhere} openWhere={actions.openWhere} />
        </div>
        <div className="el-people-head__actions">
          <Button size="lg" onClick={actions.rename}>{w("rename")}</Button>
          <Button size="lg" onClick={actions.teach}>{w("teach")}</Button>
          {actions.openCall && <Button variant="primary" size="lg" icon={Icons.PhoneIcon} onClick={actions.openCall}>{w("openCall")}</Button>}
          {menu}
        </div>
      </header>
      <ReadingOrder person={person} />
      <div className="el-people-page">
        <div className="el-people-auto"><Toggle checked={person.auto} onChange={actions.setAuto} label={w("auto", { name })} /></div>
        <Tabs<PersonTab> label={person.row.name} value={tab} onChange={onTab} tabs={[
          { value: "facts", label: w("knows"), count: topics.length, countLabel: n("facts", topics.length) },
          { value: "calls", label: w("calls"), count: person.calls.length, countLabel: n("saved", person.calls.length) },
          { value: "documents", label: w("documents"), count: person.documents.length, countLabel: n("files", person.documents.length) },
          { value: "rules", label: w("rules"), count: person.rules.length, countLabel: n("rules", person.rules.length) },
        ]}>
          {tab === "facts" && (topics.length > 0
            ? <ul className="el-people-rows" aria-label={w("knows")}>{topics.map((t) => <FactRow key={t.id} topic={t} name={name} onOpen={actions.openProof} />)}</ul>
            : <Quiet title={w("knowsNothing")} action={<Button variant="primary" onClick={actions.teach}>{w("teach")}</Button>}>{w("knowsNothingAbout")}</Quiet>)}
          {tab === "calls" && (person.calls.length > 0
            ? <ul className="el-people-rows" aria-label={w("calls")}>{person.calls.map((c) => <CallLine key={c.id} call={c} onOpen={() => actions.openCallRow(c)} />)}</ul>
            : <Quiet title={w("noCalls")}>{w("noCallsAbout", { name })}</Quiet>)}
          {tab === "documents" && (
            <>
              {person.documents.length > 0 && <ul className="el-people-rows" aria-label={w("documents")}>{person.documents.map((d) => <DocumentLine key={d.id} doc={d} onOpen={() => actions.openDocument(d)} />)}</ul>}
              <DropField title={w("drop")} kinds={w("dropKinds")} onFiles={actions.addFiles} />
            </>
          )}
          {tab === "rules" && <RulesTab person={person} actions={actions} name={name} />}
        </Tabs>
        <TryIt person={person} ask={actions.tryIt} />
      </div>
    </>
  );
}
