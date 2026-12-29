// Everything about one person or project (design picture 23): what Madad reads and in which order, what it knows with
// the proof of each fact, the calls, the documents, the person's own rules, and a sentence to try before the call.
import { Fragment, useEffect, useId, useRef, useState, type DragEvent, type ReactNode } from "react";
import { Breadcrumbs, Button, Icon, Icons, Menu, Tabs, Toggle } from "../components";
import { LABELS, shortName, shownTopics, type CallRow, type DocumentRow, type FileWay, type Form, type Heard, type Look, type Person, type PersonLabel, type Proof, type Rule, type RuleDraft, type RuleMeaning, type Topic, type TryAnswer, type TwoWays } from "./data";
import { failedWords, useWords } from "./context";
import { draftOf, isWhole } from "./dialogs";
import { callIcon, inOrder, proofsWords, Quiet, ReadMark, Said, saidIn, Square, StateMark } from "./parts";
import { LABEL_WORD } from "./rowLine";
import { HearIcon, SendIcon } from "./callIcons";
import { TryIt } from "./TryIt";
import { ManOrWoman } from "./ManOrWoman";
import { Whereabouts, type WhereActions } from "./Whereabouts";
import { dayFull, dayShort, dayYear } from "./when";
import { fieldDir } from "../../i18n";
import { timestamp } from "../../lib/format";
import { langProps } from "../../madad/bidi";
import { say } from "../../madad/now/words";
import { word } from "../../madad/words";

export type PersonTab = "facts" | "calls" | "documents" | "rules";

/** How files are added: `choose` opens the computer's own window where the page cannot read a file itself. */
export interface FileActions {
  add: (files: (File | string)[]) => void;
  choose?: () => void;
  drops?: FileWay["drops"];
  /** From the choice to the end of its upload. */
  busy: boolean;
}

export interface PersonActions extends WhereActions {
  back: () => void;
  rename: () => void;
  teach: () => void;
  /** Left out, the button is not there. */
  openCall?: () => void;
  setLabel: (label: PersonLabel | null) => void;
  setForm: (name: string, form: Form | null) => void;
  setAuto?: (on: boolean) => void;
  /** What a proof opens; nothing when this app has no way to it, and then no button stands there. */
  openProof: (proof: Proof) => (() => void) | undefined;
  openCallRow?: (call: CallRow) => void;
  /** "Send a summary": the page of this call for the other person. */
  openCallPage?: (call: CallRow) => void;
  openDocument?: (doc: DocumentRow) => void;
  files: FileActions;
  /** "Right": what a program read is so, and its mark goes. */
  rightFact: (fact: Look) => void;
  fixFact: (fact: Look | Topic) => void;
  dropFact: (fact: Look | Topic) => void;
  /** Which of two readings is right, or that neither is. */
  heardFact: (fact: TwoWays, which: Heard) => void;
  readRule: (text: string) => Promise<RuleMeaning>;
  addRule: (rule: RuleDraft) => Promise<void>;
  /** The words are not clear yet: what is missing is asked in a small window. */
  askRule: (text: string, meaning: RuleMeaning) => void;
  fixRule: (rule: Rule) => void;
  deleteRule: (rule: Rule) => void;
  tryIt?: (words: string) => Promise<TryAnswer>;
}

/** What is heard, and not opened to read. */
export const isHeard = ({ kind, plays }: Proof): boolean => plays !== false && (kind === "call" || kind === "voice_note" || kind === "voice");

type FactActions = Pick<PersonActions, "openProof" | "rightFact" | "fixFact" | "dropFact">;

/** "Not checked yet" at a value that a program read: a press has Right, Fix, Not important, and the minute or the page. */
function LookMark({ look, actions, here }: { look: Look; actions: FactActions; /** The list of people led to it: it is open already. */ here: boolean }) {
  const words = useWords();
  const { w } = words;
  const says = word("fact.notChecked", words.lang);
  const proof = look.proofs.find((p) => actions.openProof(p));
  const at = useRef<HTMLSpanElement>(null);
  const [seq, setSeq] = useState(0);
  // A new page goes to its own top in the first frame (People.tsx). Then this one comes into sight, and its answers open there.
  useEffect(() => {
    if (!here) return;
    let frame = requestAnimationFrame(() => {
      frame = requestAnimationFrame(() => { at.current?.scrollIntoView?.({ block: "center" }); setSeq(1); });
    });
    return () => cancelAnimationFrame(frame);
  }, [here]);
  return (
    <span ref={at} className="el-people-look" data-look={look.id}>
      <Menu label={`${says}: ${look.name}`} align="start" openSeq={seq} button={{ variant: "quiet", size: "sm", className: "el-people-mark", text: says, "aria-label": `${says}: ${look.name}` }} items={[
        { label: w("right"), icon: Icons.CheckIcon, onPick: () => actions.rightFact(look) },
        { label: w("fix"), icon: Icons.RenameIcon, onPick: () => actions.fixFact(look) },
        { label: w("notImportant"), icon: Icons.CloseIcon, onPick: () => actions.dropFact(look) },
        ...(proof ? [{ label: words.dots(w(isHeard(proof) ? "hear" : "open"), proof.ms !== null ? w("minute", { time: timestamp(proof.ms) }) : proof.page !== null && w("page", { n: proof.page })), icon: isHeard(proof) ? Icons.PlayIcon : Icons.TranscriptIcon, separator: true, onPick: actions.openProof(proof) }] : []),
      ]} />
    </span>
  );
}

const ASKS = { prices: "twoPrices", dates: "twoDates", answers: "twoAnswers" } as const;

/** Two engines heard it differently: the question, both readings with their exact words, and "Neither". One press answers it. */
function TwoWaysRow({ two, actions }: { two: TwoWays; actions: Pick<PersonActions, "openProof" | "heardFact"> }) {
  const words = useWords();
  const { w } = words;
  const ask = useId();
  const proof = two.proofs.find((p) => actions.openProof(p));
  const hear = !!proof && isHeard(proof);
  return (
    <li className="el-people-fact el-people-two">
      <div className="el-people-two__head">
        <div className="el-people-fact__what">
          <span className="el-caption" dir="auto">{inOrder(two.name)}</span>
          <b id={ask}>{w(ASKS[two.asks])}</b>
        </div>
        <span className="el-people-state" data-state="unsure"><Icon icon={Icons.HelpIcon} />{word("line.notHeard", words.lang)}</span>
        {proof && <Button className="el-people-soft" icon={hear ? HearIcon : Icons.TranscriptIcon} aria-label={w(hear ? "hearOf" : "openOf", { what: two.name })} onClick={actions.openProof(proof)}>{w(hear ? "hear" : "open")}</Button>}
      </div>
      <div className="el-people-two__choices" role="group" aria-labelledby={ask}>
        {(["first", "second"] as const).map((which) => {
          const { value, quote } = two[which];
          return (
            <button key={which} type="button" className="el-people-two__choice" onClick={() => actions.heardFact(two, which)}>
              {value && <b>{inOrder(value)}</b>}
              <Said text={quote.text} lang={quote.lang} />
            </button>
          );
        })}
        <button type="button" className="el-people-two__choice el-people-two__neither" onClick={() => actions.heardFact(two, "neither")}>{w("neither")}</button>
      </div>
      <p className="el-people-two__why">{two.yes && <Said text={two.yes.text} lang={two.yes.lang} />}<span className="el-caption">{proofsWords(two.proofs, words)}</span></p>
    </li>
  );
}

function FactRow({ topic, name, actions, lookAt }: { topic: Topic; name: string; actions: FactActions; lookAt?: string }) {
  const words = useWords();
  const { w } = words;
  // The first proof that something here can open.
  const proof = topic.proofs.find((p) => actions.openProof(p));
  const hear = !!proof && isHeard(proof);
  return (
    <li className="el-people-fact" data-unchecked={topic.look ? true : undefined}>
      <div className="el-people-fact__what">
        <span className="el-caption" dir="auto">{inOrder(topic.name)}</span>
        <b dir="auto">{inOrder(topic.value)}</b>
        {topic.look && <LookMark look={topic.look} actions={actions} here={lookAt === topic.look.id} />}
        {topic.before && <span className="el-caption">{w("before", { value: topic.before.value, day: dayShort(topic.before.at, words.lang) })}</span>}
        {topic.promised > 0 && <span className="el-caption">{words.n("promised", topic.promised)}</span>}
        {topic.notes?.map((note) => <span key={note} className="el-caption" dir="auto">{inOrder(note)}</span>)}
        {topic.unseen?.map((look) => <span key={look.id} className="el-people-unseen" data-unchecked><span className="el-caption" dir="auto">{inOrder(look.value)}</span><LookMark look={look} actions={actions} here={lookAt === look.id} /></span>)}
      </div>
      <div className="el-people-fact__why">
        {topic.quote && <p className="el-people-fact__quote" {...langProps(saidIn(topic.quote))} title={topic.quote.text}><Said text={topic.quote.text} lang={topic.quote.lang} /></p>}
        <span className="el-caption">{proofsWords(topic.proofs, words)}</span>
      </div>
      <StateMark topic={topic} name={name} />
      {proof && <Button className="el-people-soft" icon={hear ? HearIcon : Icons.TranscriptIcon} aria-label={w(hear ? "hearOf" : "openOf", { what: topic.name })} onClick={actions.openProof(proof)}>{w(hear ? "hear" : "open")}</Button>}
      <Menu label={w("moreOf", { what: topic.name })} button={{ variant: "quiet", icon: Icons.MoreIcon }}
        items={[{ label: w("fix"), icon: Icons.RenameIcon, onPick: () => actions.fixFact(topic) }, { label: w("notImportant"), icon: Icons.CloseIcon, onPick: () => actions.dropFact(topic) }]} />
    </li>
  );
}

function CallLine({ call, onOpen, onPage }: { call: CallRow; onOpen?: () => void; onPage?: () => void }) {
  const words = useWords();
  const { w, n, dots } = words;
  const note = call.kind === "voice_note";
  return (
    <li className="el-people-row">
      <span className="el-people-row__icon" aria-hidden="true"><Icon icon={callIcon(call.kind)} size="md" /></span>
      <div className="el-people-row__main">
        <b dir="auto">{inOrder(call.title)}</b>
        <span className="el-caption">{dots(note ? w("source.voice_note") : call.app ?? w("source.call"), dayFull(call.at, words.lang), note ? timestamp(call.ms) : n("minutes", Math.max(1, Math.round(call.ms / 60_000))))}</span>
      </div>
      <span className="el-caption">{n("facts", call.facts)}</span>
      {/* A voice note has no other side to send a page to. */}
      {onPage && !note && <Button className="el-people-soft" icon={SendIcon} aria-label={say("callPageOf", words.lang, { what: call.title })} onClick={onPage}>{say("callPage", words.lang)}</Button>}
      {onOpen && <Button className="el-people-soft" icon={HearIcon} aria-label={w("hearOf", { what: call.title })} onClick={onOpen}>{w("hear")}</Button>}
    </li>
  );
}

function DocumentLine({ doc, onOpen }: { doc: DocumentRow; onOpen?: () => void }) {
  const words = useWords();
  const { w, n, dots } = words;
  return (
    <li className="el-people-row">
      <span className="el-people-row__icon" aria-hidden="true"><Icon icon={Icons.TranscriptIcon} size="md" /></span>
      <div className="el-people-row__main">
        <b><bdi>{doc.name}</bdi></b>
        <span className="el-caption">{dots(doc.pages !== null ? n("pages", doc.pages) : doc.rows !== null && n("rows", doc.rows), doc.addedAt && w("addedOn", { day: dayYear(doc.addedAt, words.lang) }), doc.usedIn > 0 && n("usedIn", doc.usedIn))}</span>
      </div>
      {doc.state && doc.state !== "read" ? <ReadMark state={doc.state} /> : doc.facts !== undefined && <span className="el-caption">{n("facts", doc.facts)}</span>}
      {onOpen && <Button className="el-people-soft" aria-label={w("openOf", { what: doc.name })} onClick={onOpen}>{w("open")}</Button>}
    </li>
  );
}

/** Where files are dropped or chosen; the whole field is one button. */
export function DropField({ title, kinds, files, tall = false }: { title: string; kinds: string; files: FileActions; tall?: boolean }) {
  const { w } = useWords();
  const input = useRef<HTMLInputElement>(null);
  const [over, setOver] = useState(false);
  const { drops, busy, choose } = files;
  const take = useRef(files.add);
  take.current = files.add;
  // While this field is open, files dropped anywhere on the window are for this person.
  useEffect(() => drops?.((paths) => take.current(paths)), [drops]);
  const onFiles = (picked: File[]) => take.current(picked);
  const drop = (e: DragEvent) => {
    e.preventDefault();
    setOver(false);
    const dropped = [...e.dataTransfer.files];
    if (dropped.length && !drops) onFiles(dropped);
  };
  return (
    <>
      <button type="button" className={`el-people-drop${tall ? " el-people-drop--tall" : ""}`} data-over={over || undefined} aria-busy={busy || undefined} onClick={() => { if (!busy) (choose ?? (() => input.current?.click()))(); }}
        onDragOver={(e) => { e.preventDefault(); setOver(true); }} onDragLeave={() => setOver(false)} onDrop={drop}>
        <b role="status">{busy ? w("adding") : title}</b>
        <span className="el-caption">{choose ? w("dropKindsApp") : kinds}</span>
      </button>
      {!choose && <input ref={input} type="file" multiple hidden data-testid="people-files" onChange={(e) => { const picked = [...(e.target.files ?? [])]; e.target.value = ""; if (picked.length) onFiles(picked); }} />}
    </>
  );
}

function RuleLine({ rule, n, onFix, onDelete }: { rule: Rule; n: number; onFix: () => void; onDelete: () => void }) {
  const { w, dots } = useWords();
  const [seen, setSeen] = useState(!rule.private);
  const { op, kind, value, watched } = rule.meaning ?? {};
  return (
    <li className="el-people-row">
      <span className="el-people-number" aria-hidden="true">{n}</span>
      <div className="el-people-row__main">
        {/* A private rule stands behind one press: somebody may be looking at the screen. */}
        {seen ? <span className="el-people-row__rule" dir="auto">{inOrder(rule.text)}</span> : <b>{w("hidden")}</b>}
        {seen && op && kind && <span className="el-caption">{dots(w(`kind.${kind}`), w(`op.${op}`), value)}</span>}
        {watched === false && <span className="el-caption">{w("ruleSilent")}</span>}
        {rule.private && <span className="el-caption el-people-row__private"><Icon icon={Icons.LockIcon} />{w("onlyYou")}</span>}
      </div>
      {rule.private && <Button variant="quiet" icon={seen ? Icons.EyeOffIcon : Icons.EyeIcon} aria-label={w(seen ? "hideOf" : "showOf", { n })} onClick={() => setSeen(!seen)}>{w(seen ? "hide" : "show")}</Button>}
      <Button aria-label={w("fixRule", { n })} onClick={onFix}>{w("fix")}</Button>
      <Menu label={w("more")} button={{ variant: "quiet", icon: Icons.MoreIcon }} items={[{ label: w("remove"), icon: Icons.TrashIcon, danger: true, onPick: onDelete }]} />
    </li>
  );
}

function RulesTab({ rules, person, actions, name }: { rules: readonly Rule[]; person: Person; actions: PersonActions; name: string }) {
  const words = useWords();
  const { w, lang } = words;
  const [draft, setDraft] = useState("");
  const [busy, setBusy] = useState(false);
  const [wrong, setWrong] = useState<string | null>(null);
  const field = useId();
  const add = (text: string, typed: boolean) => {
    if (!text.trim() || busy) return;
    setBusy(true);
    setWrong(null);
    const save = async () => {
      const clean = text.trim();
      const meaning = await actions.readRule(clean);
      // What the words do not say is asked in a window of its own, which has them already.
      if (isWhole(meaning)) await actions.addRule(draftOf(clean, meaning));
      else actions.askRule(clean, meaning);
      if (typed) setDraft("");
    };
    // The words stay in the field until they are saved.
    void save().catch((e: unknown) => setWrong(failedWords(e, words))).finally(() => setBusy(false));
  };
  const ideas = person.ruleIdeas.filter((idea) => !rules.some((r) => r.text === idea));
  return (
    <div className="el-people-rules">
      {rules.length > 0 && (
        <ol className="el-people-rows" aria-label={w("rules")}>
          {rules.map((rule, i) => <RuleLine key={rule.id} rule={rule} n={i + 1} onFix={() => actions.fixRule(rule)} onDelete={() => actions.deleteRule(rule)} />)}
        </ol>
      )}
      <form className="el-people-rules__add" onSubmit={(e) => { e.preventDefault(); add(draft, true); }}>
        <label className="el-visually-hidden" htmlFor={field}>{w("rulePlace")}</label>
        <div className="el-input"><input id={field} value={draft} placeholder={w("rulePlace")} dir={fieldDir(draft, w("rulePlace"), lang === "en" ? "en" : "ur")} maxLength={500} onChange={(e) => { setDraft(e.target.value); setWrong(null); }} /></div>
        <Button type="submit" variant="primary" size="lg" loading={busy}>{w("addIt")}</Button>
      </form>
      {wrong && <p className="el-people-form__failed" role="alert">{wrong}</p>}
      <p className="el-secondary">{w("ruleNote", { name })}</p>
      {ideas.length > 0 && (
        <>
          <h2 className="el-people-rules__title">{w("ruleIdeas")}</h2>
          <ul className="el-people-rows">
            {ideas.map((idea) => (
              <li key={idea} className="el-people-row el-people-row--idea">
                <span className="el-people-row__main" dir="auto"><span>{inOrder(idea)}</span></span>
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
    [w("thisCall"), w("thisCallAbout")], [w("calls"), n("saved", person.calls.length)], [w("documents"), n("files", person.documents.length)], ...(person.rules ? [[w("rules"), n("rules", person.rules.length)]] : []),
  ];
  return (
    <section className="el-people-order" aria-label={w("order")}>
      <p>{w("order")}</p>
      <ol data-steps={steps.length}>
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

export function PersonPage({ person, tab, onTab, actions, menu, lookAt }: { person: Person; tab: PersonTab; onTab: (tab: PersonTab) => void; actions: PersonActions; menu?: ReactNode; /** The fact whose mark was pressed in the list. */ lookAt?: string }) {
  const words = useWords();
  const { w, n } = words;
  const name = shortName(person.row.name);
  const topics = shownTopics(person.topics);
  const twoWays = person.twoWays ?? [];
  /** At its thing; what has no row there stands above them all. */
  const twoAt = (id: string | null) => twoWays.filter(({ at }) => (id === null ? !topics.some((t) => t.id === at) : at === id)).map((two) => <TwoWaysRow key={two.id} two={two} actions={actions} />);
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
          <Whereabouts name={name} person={person} setWhere={actions.setWhere} openWhere={actions.openWhere} />
          {person.forms && <ManOrWoman people={person.forms} setForm={actions.setForm} />}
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
        {actions.setAuto && person.auto !== undefined && <div className="el-people-auto"><Toggle checked={person.auto} onChange={actions.setAuto} label={w("auto", { name })} /></div>}
        <Tabs<PersonTab> label={person.row.name} value={tab} onChange={onTab} tabs={[
          { value: "facts", label: w("knows"), count: topics.length, countLabel: n("facts", topics.length) },
          { value: "calls", label: w("calls"), count: person.calls.length, countLabel: n("saved", person.calls.length) },
          { value: "documents", label: w("documents"), count: person.documents.length, countLabel: n("files", person.documents.length) },
          ...(person.rules ? [{ value: "rules" as const, label: w("rules"), count: person.rules.length, countLabel: n("rules", person.rules.length) }] : []),
        ]}>
          {tab === "facts" && (topics.length + twoWays.length > 0
            ? <ul className="el-people-rows" aria-label={w("knows")}>{twoAt(null)}{topics.map((t) => <Fragment key={t.id}><FactRow topic={t} name={name} actions={actions} lookAt={lookAt} />{twoAt(t.id)}</Fragment>)}</ul>
            : <Quiet title={w("knowsNothing")} action={<Button variant="primary" onClick={actions.teach}>{w("teach")}</Button>}>{w("knowsNothingAbout")}</Quiet>)}
          {tab === "calls" && (person.calls.length > 0
            ? <ul className="el-people-rows" aria-label={w("calls")}>{person.calls.map((c) => <CallLine key={c.id} call={c} onOpen={actions.openCallRow && (() => actions.openCallRow!(c))} onPage={actions.openCallPage && (() => actions.openCallPage!(c))} />)}</ul>
            : <Quiet title={w("noCalls")}>{w("noCallsAbout", { name })}</Quiet>)}
          {tab === "documents" && (
            <>
              {person.documents.length > 0 && <ul className="el-people-rows" aria-label={w("documents")}>{person.documents.map((d) => <DocumentLine key={d.id} doc={d} onOpen={actions.openDocument && (() => actions.openDocument!(d))} />)}</ul>}
              <DropField title={w("drop")} kinds={w("dropKinds")} files={actions.files} />
            </>
          )}
          {tab === "rules" && person.rules && <RulesTab rules={person.rules} person={person} actions={actions} name={name} />}
        </Tabs>
        {actions.tryIt && <TryIt person={person} ask={actions.tryIt} />}
      </div>
    </>
  );
}
