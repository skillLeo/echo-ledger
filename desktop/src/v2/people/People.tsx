// People & projects (flag md_people): the list, one person's page and Teach Madad, with what each does. The screens draw
// what the source answers; loading, an empty place, a failure and being offline are answered here, once for all three.
import { useCallback, useEffect, useRef, useState, type ReactNode } from "react";
import { Banner, Icons, Toast, ToastRegion } from "../components";
import { shortName, whyOf, type PeopleError, type PeopleList as ListData, type PeopleSource, type Person, type PersonRow, type Proof, type CallRow, type DocumentRow, type Rule, type Teaching, type Where } from "./data";
import { PeoplePlace, useWords } from "./context";
import { AddPerson, FileCalls, RenamePerson, WherePerson, WriteWords } from "./dialogs";
import { FirstTime } from "./FirstTime";
import { Failed, Waiting } from "./parts";
import { PeopleList } from "./PeopleList";
import { PersonPage, type PersonTab } from "./PersonPage";
import { TeachMadad } from "./TeachMadad";
import type { PeopleLang } from "./words";
import "../../madad/styles";
import "./people.css";

export type PeopleView = { page: "list" } | { page: "person"; id: string } | { page: "teach"; id: string };

export interface PeopleProps {
  lang: PeopleLang;
  source: PeopleSource;
  start?: PeopleView;
  startTab?: PersonTab;
  now?: () => Date;
  /** What the rest of the app does; a button whose way is not there is not drawn. */
  onOpenCall?: (personId: string) => void;
  onTalk?: (personId: string) => void;
  onOpenRecording?: (id: string, ms: number) => void;
  onOpenFile?: (id: string, page: number | null) => void;
  /** Today's menus of Projects (Archived, Shared with me, sort; members, filing rules, screens, archive…). */
  listMenu?: ReactNode;
  personMenu?: (row: PersonRow) => ReactNode;
}

type Loaded<T> = { state: "loading" } | { state: "failed"; why: PeopleError["why"] } | { state: "there"; value: T; stale: PeopleError["why"] | null };

/** One answer of the source, asked again with `again`. What is there stays while it is asked again, also when that fails. */
function useAnswer<T>(ask: (() => Promise<T>) | null, key: string): [Loaded<T>, () => Promise<void>] {
  const [held, setHeld] = useState<{ key: string; loaded: Loaded<T> }>({ key, loaded: { state: "loading" } });
  const turn = useRef(0);
  const asked = useRef(ask);
  asked.current = ask;
  const again = useCallback(async () => {
    const mine = ++turn.current;
    if (!asked.current) return;
    try {
      const value = await asked.current();
      if (turn.current === mine) setHeld({ key, loaded: { state: "there", value, stale: null } });
    } catch (e) {
      if (turn.current !== mine) return;
      setHeld((now) => ({ key, loaded: now.key === key && now.loaded.state === "there" ? { ...now.loaded, stale: whyOf(e) } : { state: "failed", why: whyOf(e) } }));
    }
  }, [key]);
  useEffect(() => {
    void again();
    return () => { turn.current++; };
  }, [again]);
  return [held.key === key ? held.loaded : { state: "loading" }, again];
}

type Open = { what: "add" } | { what: "rename" } | { what: "where" } | { what: "file" } | { what: "rule"; rule: Rule } | null;
type Message = { id: number; text: string; undo?: () => Promise<void>; error?: boolean } | null;

function Pages({ source, start = { page: "list" }, startTab = "facts", onOpenCall, onTalk, onOpenRecording, onOpenFile, listMenu, personMenu }: Omit<PeopleProps, "lang" | "now">) {
  const { w } = useWords();
  const [view, setView] = useState<PeopleView>(start);
  const [tab, setTab] = useState<PersonTab>(startTab);
  const [open, setOpen] = useState<Open>(null);
  const [message, setMessage] = useState<Message>(null);
  const [filing, setFiling] = useState(false);
  const root = useRef<HTMLDivElement>(null);
  const id = view.page === "list" ? null : view.id;
  const [list, listAgain] = useAnswer<ListData>(source.list, "list");
  const [person, personAgain] = useAnswer<Person>(id ? () => source.person(id) : null, `person ${id}`);
  const [teaching, teachingAgain] = useAnswer<Teaching>(view.page === "teach" ? () => source.teaching(view.id) : null, `teach ${view.page === "teach" ? view.id : ""}`);

  const go = (next: PeopleView) => {
    setView(next);
    if (next.page === "person" && next.id !== id) setTab("facts");
    // A new page starts at its top, and a screen reader at its title.
    requestAnimationFrame(() => { root.current?.scrollIntoView?.({ block: "start" }); root.current?.focus({ preventScroll: true }); });
  };
  const say = (text: string, more: { undo?: () => Promise<void>; error?: boolean } = {}) => setMessage({ id: Date.now(), text, ...more });
  const refresh = () => Promise.all([listAgain(), id ? personAgain() : null, view.page === "teach" ? teachingAgain() : null]).then(() => undefined);
  /** Does one thing and shows it. When it fails, what is on the screen stays: a window with a form says it, else `failed`. */
  const act = async (work: () => Promise<unknown>) => {
    await work();
    await refresh();
  };
  const failed = (e: unknown) => say(w(whyOf(e) === "offline" ? "offline" : "notSaved"), { error: true });
  const save = (work: () => Promise<unknown>) => void act(work).catch(failed);

  /** The pressed button is gone with the answer: the focus goes to the new one in its place. */
  const toPlace = () => requestAnimationFrame(() => root.current?.querySelector<HTMLElement>(".el-people-where button")?.focus());
  const setWhere = async (who: string, where: Where | null, before?: Where) => {
    let undo: (() => Promise<void>) | undefined;
    await act(async () => { undo = await source.setWhere(who, where); });
    if (before && !where) say(w("placeGone"), { undo });
  };

  const people = list.state === "there" ? list.value.people : [];
  const file = async (ids: string[], personId: string) => {
    const name = shortName(people.find((p) => p.id === personId)?.name ?? "");
    let undo: (() => Promise<void>) | undefined;
    await act(async () => { undo = await source.file(ids, personId); });
    say(w("filed", { name }), { undo });
  };
  const openProof = (proof: Proof) => {
    if (proof.recordingId) onOpenRecording?.(proof.recordingId, proof.ms ?? 0);
    else if (proof.fileId) onOpenFile?.(proof.fileId, proof.page);
  };

  const listPage = () => {
    if (list.state === "loading") return <Waiting />;
    if (list.state === "failed") return <Failed why={list.why} onAgain={() => void listAgain()} />;
    const data = list.value;
    if (data.people.length === 0 && data.loose.length === 0) return <FirstTime onAdd={() => setOpen({ what: "add" })} />;
    return (
      <PeopleList data={data} menu={listMenu} filing={filing} onOpen={(to) => go({ page: "person", id: to })} onAdd={() => setOpen({ what: "add" })} onChoose={() => setOpen({ what: "file" })}
        onFile={() => { const s = data.suggestion; if (s) { setFiling(true); void file(s.callIds, s.personId).catch(failed).finally(() => setFiling(false)); } }} />
    );
  };

  const onePage = (who: string) => {
    if (person.state === "loading") return <Waiting rows />;
    if (person.state === "failed") return <Failed why={person.why} onAgain={() => void personAgain()} />;
    const p = person.value;
    const openCall = onOpenCall && (() => onOpenCall(who));
    const tryIt = (words: string) => source.tryIt(who, words);
    if (view.page === "teach") {
      if (teaching.state === "loading") return <Waiting rows />;
      if (teaching.state === "failed") return <Failed why={teaching.why} onAgain={() => void teachingAgain()} />;
      return (
        <TeachMadad person={p} teaching={teaching.value} actions={{
          back: () => go({ page: "person", id: who }), openCall, talk: onTalk && (() => onTalk(who)), openProof, tryIt, failed,
          add: (added) => act(() => source.addSource(who, added)),
          verdict: (fact, verdict) => act(() => source.verdict(who, fact.id, verdict)),
          choose: (choice, factId) => act(() => source.choose(who, choice.topicId, factId)),
          rateTry: (words, answer) => act(() => source.rateTry(who, words, answer)),
        }} />
      );
    }
    return (
      <PersonPage person={p} tab={tab} onTab={setTab} menu={personMenu?.(p.row)} actions={{
        back: () => go({ page: "list" }), rename: () => setOpen({ what: "rename" }), teach: () => go({ page: "teach", id: who }), openCall, openProof, tryIt, failed,
        setLabel: (label) => save(() => source.setLabel(who, label)),
        setAuto: (on) => save(() => source.setAuto(who, on)),
        setWhere: (where) => void setWhere(who, where, p.where).then(toPlace, failed),
        openWhere: () => setOpen({ what: "where" }),
        openCallRow: (call: CallRow) => onOpenRecording?.(call.id, 0),
        openDocument: (doc: DocumentRow) => onOpenFile?.(doc.id, null),
        addFiles: (files) => save(() => source.addSource(who, { kind: "files", files })),
        addRule: (text) => act(() => source.addRule(who, text)),
        fixRule: (rule) => setOpen({ what: "rule", rule }),
        deleteRule: (rule) => void (async () => {
          let undo: (() => Promise<void>) | undefined;
          await act(async () => { undo = await source.deleteRule(who, rule.id); });
          say(w("ruleGone"), { undo });
        })().catch(failed),
      }} />
    );
  };

  const stale = [list, person, teaching].map((x) => (x.state === "there" ? x.stale : null)).find((why) => why) ?? null;
  const row = person.state === "there" ? person.value.row : null;
  const close = () => setOpen(null);
  return (
    <div ref={root} tabIndex={-1} className={`el-people__in el-people__in--${view.page}`}>
      {stale && <Banner tone="warning" icon={Icons.WarningIcon} live={false}>{w(stale === "offline" ? "stale" : "staleFailed")}</Banner>}
      {id === null ? listPage() : onePage(id)}
      {open?.what === "add" && (
        <AddPerson people={people} onClose={close} onAdd={async (name, label) => {
          let made = "";
          await act(async () => { made = await source.add(name, label); });
          close();
          go({ page: "teach", id: made });
        }} />
      )}
      {open?.what === "file" && list.state === "there" && <FileCalls calls={list.value.loose} people={people} onClose={close} onFile={async (ids, to) => { await file(ids, to); close(); }} />}
      {open?.what === "rename" && row && <RenamePerson row={row} people={people} onClose={close} onRename={async (name) => { await act(() => source.rename(row.id, name)); close(); }} />}
      {open?.what === "where" && person.state === "there" && row && (
        <WherePerson name={shortName(row.name)} start={person.value.where ?? (person.value.where_guess && { ...person.value.where_guess, city: undefined })} onClose={close}
          onSave={async (where) => { await setWhere(row.id, where); close(); toPlace(); }} />
      )}
      {open?.what === "rule" && row && <WriteWords title={w("fix")} label={w("rulePlace")} save={w("save")} start={open.rule.text} rows={3} onClose={close} onSave={async (text) => { await act(() => source.changeRule(row.id, open.rule.id, text)); close(); }} />}
      <ToastRegion label={w("saved")}>
        {message && (
          <Toast key={message.id} message={message.text} error={message.error} closeLabel={w("close")} onClose={() => setMessage(null)} undo={!!message.undo}
            actionLabel={message.undo && w("undo")} onAction={message.undo && (() => save(message.undo!))} />
        )}
      </ToastRegion>
    </div>
  );
}

export function People({ lang, now, ...rest }: PeopleProps) {
  return (
    <PeoplePlace lang={lang} now={now}>
      <div className="el-people" lang={lang} dir={lang === "en" ? "ltr" : "rtl"}><Pages {...rest} /></div>
    </PeoplePlace>
  );
}
