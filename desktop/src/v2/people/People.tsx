// People & projects (flag md_people): the list, one person's page and Teach Madad, with what each does. The screens draw
// what the source answers; loading, an empty place, a failure and being offline are answered here, once for all three.
import { useCallback, useEffect, useRef, useState, type ReactNode } from "react";
import { Banner, Icons, Toast, ToastRegion } from "../components";
import {
  isReading, shortName, whyOf, type PeopleError, type PeopleList as ListData, type PeopleSource, type Person, type Proof, type CallRow, type DocumentRow, type Rule, type RuleMeaning,
  type Look, type Teaching, type Topic, type Verdict,
} from "./data";
import { failedWords, PeoplePlace, useWords } from "./context";
import { AddPerson, FileCalls, RenamePerson, WherePerson, WriteRule, WriteWords, type NewPerson } from "./dialogs";
import { FirstTime } from "./FirstTime";
import { Failed, Waiting } from "./parts";
import { LooseCalls, PeopleList } from "./PeopleList";
import { PaperPage } from "./PaperPage";
import { PersonPage, type FileActions, type PersonTab } from "./PersonPage";
import { TeachMadad } from "./TeachMadad";
import type { PeopleLang } from "./words";
import "../../madad/styles";
import "./people.css";

export type PeopleView = { page: "list" } | { page: "person"; id: string } | { page: "teach"; id: string };

export interface PeopleProps {
  lang: PeopleLang;
  source: PeopleSource;
  start?: PeopleView;
  /** Whose page is open, when the app around it says so: null is the list. `onAt` hears of every other one. */
  at?: string | null;
  onAt?: (id: string | null) => void;
  /** Something changed outside: with a new value, everything is asked again. */
  version?: unknown;
  startTab?: PersonTab;
  now?: () => Date;
  /** What the rest of the app does; a button whose way is not there is not drawn. */
  onOpenCall?: (personId: string) => void;
  onTalk?: (personId: string) => void;
  onOpenRecording?: (id: string, ms: number) => void;
  onOpenFile?: (id: string, page: number | null) => void;
  /** Today's menus of Projects (Archived, Shared with me, sort; members, filing rules, screens, archive…). */
  listMenu?: ReactNode;
  personMenu?: ReactNode;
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

type Open =
  | { what: "add" } | { what: "rename" } | { what: "where" } | { what: "file" }
  | { what: "rule"; rule: Rule } | { what: "ask-rule"; text: string; meaning: RuleMeaning } | { what: "fix"; topic: Look | Topic }
  | { what: "paper"; who: string; file: string; name: string; page: number } | null;
type Message = { id: number; text: string; undo?: () => Promise<void>; error?: boolean } | null;

const pageOf = (id: string | null): PeopleView => (id === null ? { page: "list" } : { page: "person", id });
/** A document is read in seconds, so the page looks again, but not for ever. */
const LOOK_AGAIN_MS = 10_000;
const LOOKS = 30;

function Pages({ source, start, at, onAt, version, startTab = "facts", onOpenCall, onTalk, onOpenRecording, onOpenFile, listMenu, personMenu }: Omit<PeopleProps, "lang" | "now">) {
  const words = useWords();
  const { w } = words;
  const [view, setView] = useState<PeopleView>(start ?? pageOf(at ?? null));
  const [tab, setTab] = useState<PersonTab>(startTab);
  const [adding, setAdding] = useState(false);
  const [open, setOpen] = useState<Open>(null);
  /** The fact whose mark was pressed in the list: on the page of that person it is open. */
  const [lookAt, setLookAt] = useState<string>();
  const [message, setMessage] = useState<Message>(null);
  const [filing, setFiling] = useState(false);
  const root = useRef<HTMLDivElement>(null);
  const id = view.page === "list" ? null : view.id;
  const [list, listAgain] = useAnswer<ListData>(source.list, "list");
  const [person, personAgain] = useAnswer<Person>(id ? () => source.person(id) : null, `person ${id}`);
  const [teaching, teachingAgain] = useAnswer<Teaching>(view.page === "teach" ? () => source.teaching(view.id) : null, `teach ${view.page === "teach" ? view.id : ""}`);

  // The app opened another page, from its own menu or a link.
  const [seenAt, setSeenAt] = useState(at);
  if (at !== undefined && at !== seenAt) {
    setSeenAt(at);
    if (at !== id) {
      setView(pageOf(at));
      setTab("facts");
      setOpen(null);
    }
  }
  const go = (next: PeopleView) => {
    setView(next);
    const to = next.page === "list" ? null : next.id;
    if (to !== id) {
      setTab("facts");
      onAt?.(to);
    }
    // A new page starts at its top, and a screen reader at its title.
    requestAnimationFrame(() => { root.current?.scrollIntoView?.({ block: "start" }); root.current?.focus({ preventScroll: true }); });
  };
  const say = (text: string, error = false, undo?: () => Promise<void>) => setMessage({ id: Date.now(), text, error, undo });
  const refresh = () => Promise.all([listAgain(), id ? personAgain() : null, view.page === "teach" ? teachingAgain() : null]).then(() => undefined);
  /** Does one thing and shows it. When it fails, what is on the screen stays: a window with a form says it, else `failed`. */
  const act = async (work: () => Promise<unknown>) => {
    await work();
    await refresh();
  };
  const failed = (e: unknown) => say(failedWords(e, words), true);
  const save = (work: () => Promise<unknown>) => void act(work).catch(failed);

  /** The pressed button is gone with the answer: the focus goes to the new one in its place. */
  const toPlace = () => requestAnimationFrame(() => root.current?.querySelector<HTMLElement>(".el-people-where button")?.focus());
  const setWhere = async (who: string, place: string | null, before?: string) => {
    await act(() => source.setWhere(who, place));
    // A question that was answered with No does not come back, so there is nothing to put back.
    if (before && place === null) say(w("placeGone"), false, () => source.setWhere(who, before));
  };

  const seen = useRef(version);
  useEffect(() => {
    if (seen.current === version) return;
    seen.current = version;
    void refresh();
  }, [version]); // eslint-disable-line react-hooks/exhaustive-deps
  const looks = useRef(0);
  const reading = person.state === "there" && isReading(person.value);
  useEffect(() => {
    if (!reading) looks.current = 0;
    if (!reading || looks.current >= LOOKS) return;
    const timer = setTimeout(() => { looks.current++; void personAgain(); if (view.page === "teach") void teachingAgain(); }, LOOK_AGAIN_MS);
    return () => clearTimeout(timer);
  }, [reading, person]); // eslint-disable-line react-hooks/exhaustive-deps

  const people = list.state === "there" ? list.value.people : [];
  const add = async ({ name, label }: NewPerson) => {
    let made = "";
    await act(async () => { made = await source.add(name, label); });
    return made;
  };
  const file = async (ids: string[], to: string | NewPerson) => {
    const name = shortName(typeof to === "string" ? people.find((p) => p.id === to)?.name ?? "" : to.name);
    let undo: (() => Promise<void>) | undefined;
    try {
      await act(async () => { undo = await source.file(ids, typeof to === "string" ? to : await source.add(to.name, to.label)); });
    } catch (e) {
      // A new person can be there already, though the calls are not in their file.
      await listAgain();
      throw e;
    }
    say(w("filed", { name }), false, undo);
  };
  const openProof = ({ recordingId, fileId, name, ms, page }: Proof): (() => void) | undefined => {
    if (recordingId) return onOpenRecording && (() => onOpenRecording(recordingId, ms ?? 0));
    if (fileId && page && id && source.pagePicture) return () => setOpen({ what: "paper", who: id, file: fileId, name: name ?? "", page });
    if (fileId) return onOpenFile && (() => onOpenFile(fileId, page));
    return undefined;
  };
  const filesFor = (who: string): FileActions => {
    const addAll = async (files: (File | string)[]) => {
      if (adding || files.length === 0) return;
      setAdding(true);
      // Of several files some can be in already when one is refused, so the page is asked again either way.
      await source.addFiles(who, files).catch(failed);
      await refresh();
      setAdding(false);
    };
    const { files } = source;
    return { add: (picked) => void addAll(picked), busy: adding, drops: files?.drops, choose: files && (() => void files.pick().then(addAll, failed)) };
  };

  /** What stands there instead of a page has the page's heading for a screen reader too. */
  const instead = (what: ReactNode, name = w("title")) => <><h1 className="el-visually-hidden">{name}</h1>{what}</>;

  const listPage = () => {
    if (list.state === "loading") return instead(<Waiting />);
    // The menu leads to today's projects, which have answers of their own: they stay in reach when this one fails.
    if (list.state === "failed") return instead(<Failed why={list.why} onAgain={() => void listAgain()} menu={listMenu} />);
    const data = list.value;
    const loose = {
      data, filing, onChoose: () => setOpen({ what: "file" }),
      onFile: () => { const s = data.suggestion; if (s) { setFiling(true); void file(s.callIds, s.personId).catch(failed).finally(() => setFiling(false)); } },
    };
    // Somebody who has recorded before comes here with calls and nobody yet.
    if (data.people.length === 0) return <><FirstTime onAdd={() => setOpen({ what: "add" })} menu={listMenu} /><LooseCalls {...loose} /></>;
    return <PeopleList {...loose} menu={listMenu} onOpen={(to, look) => { setLookAt(look); go({ page: "person", id: to }); }} onAdd={() => setOpen({ what: "add" })} />;
  };

  const onePage = (who: string) => {
    const known = people.find((one) => one.id === who)?.name;
    if (person.state === "loading") return instead(<Waiting rows />, known);
    if (person.state === "failed") return instead(<Failed why={person.why} onAgain={() => void personAgain()} menu={personMenu} />, known);
    const p = person.value;
    const openCall = onOpenCall && (() => onOpenCall(who));
    const { setAuto, tryIt: ask, rateTry, addText } = source;
    const tryIt = ask && ((said: string) => ask(who, said));
    const files = filesFor(who);
    if (view.page === "teach") {
      if (teaching.state === "loading") return instead(<Waiting rows />, known);
      if (teaching.state === "failed") return instead(<Failed why={teaching.why} onAgain={() => void teachingAgain()} menu={personMenu} />, known);
      return (
        <TeachMadad key={who} person={p} teaching={teaching.value} actions={{
          back: () => go({ page: "person", id: who }), openCall, talk: onTalk && (() => onTalk(who)), openProof, tryIt, failed, files,
          addCalls: (ids) => act(() => source.file(ids, who)),
          oldCalls: source.oldCalls?.(who), onRead: () => void refresh(),
          addText: addText && ((text) => act(() => addText(who, text))),
          verdict: (fact, verdict) => act(() => source.verdict(who, fact.id, verdict)),
          choose: (choice, factId) => act(() => source.choose(who, choice.topicId, factId)),
          rateTry: rateTry && ((answer, rating) => act(() => rateTry(who, answer, rating))),
        }} />
      );
    }
    return (
      <PersonPage person={p} tab={tab} onTab={(to) => { setLookAt(undefined); setTab(to); }} menu={personMenu} lookAt={lookAt} actions={{
        back: () => go({ page: "list" }), rename: () => setOpen({ what: "rename" }), teach: () => go({ page: "teach", id: who }), openCall, openProof, tryIt, files,
        setLabel: (label) => save(() => source.setLabel(who, label)),
        setAuto: setAuto && ((on) => save(() => setAuto(who, on))),
        setWhere: (place) => void setWhere(who, place, p.where?.id).then(toPlace, failed),
        openWhere: () => setOpen({ what: "where" }),
        setForm: (one, form) => save(() => source.setForm(who, one, form)),
        openCallPage: source.callPage && ((call: CallRow) => void source.callPage!(call.id).catch(failed)),
        openCallRow: onOpenRecording && ((call: CallRow) => onOpenRecording(call.id, 0)),
        openDocument: onOpenFile && ((doc: DocumentRow) => onOpenFile(doc.id, null)),
        rightFact: (fact) => save(() => source.verdict(who, fact.id, { say: "right" })),
        fixFact: (topic) => setOpen({ what: "fix", topic }),
        dropFact: (topic) => save(() => source.verdict(who, topic.id, { say: "not_important" })),
        heardFact: (two, which) => save(() => source.verdict(who, two.id, { say: which })),
        readRule: (text) => source.readRule(who, text),
        addRule: (rule) => act(() => source.addRule(who, rule)),
        askRule: (text, meaning) => setOpen({ what: "ask-rule", text, meaning }),
        fixRule: (rule) => setOpen({ what: "rule", rule }),
        deleteRule: (rule) => void (async () => {
          let undo: (() => Promise<void>) | undefined;
          await act(async () => { undo = await source.deleteRule(who, rule); });
          say(w("ruleGone"), false, undo);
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
        <AddPerson people={people} onClose={close} onAdd={async (person) => { const made = await add(person); close(); go({ page: "teach", id: made }); }} />
      )}
      {open?.what === "file" && list.state === "there" && <FileCalls calls={list.value.loose} people={people} onClose={close} onFile={async (ids, to) => { await file(ids, to); close(); }} />}
      {open?.what === "rename" && row && <RenamePerson row={row} people={people} onClose={close} onRename={async (name) => { await act(() => source.rename(row.id, name)); close(); }} />}
      {open?.what === "where" && person.state === "there" && person.value.places && row && (
        // "Another place" than the question's: the field is empty.
        <WherePerson name={shortName(row.name)} start={person.value.where} choices={person.value.places} onClose={close}
          onSave={async (place) => { await setWhere(row.id, place); close(); toPlace(); }} />
      )}
      {open?.what === "rule" && row && (
        <WriteRule title={w("fix")} start={open.rule.text} topic={open.rule.topicId ? { id: open.rule.topicId, kind: open.rule.meaning?.kind ?? null } : undefined} onRead={(text) => source.readRule(row.id, text)} onClose={close}
          onSave={async (rule) => { await act(() => source.changeRule(row.id, open.rule, rule)); close(); }} />
      )}
      {open?.what === "ask-rule" && row && (
        <WriteRule title={w("addIt")} start={open.text} read={open.meaning} onRead={(text) => source.readRule(row.id, text)} onClose={close}
          onSave={async (rule) => { await act(() => source.addRule(row.id, rule)); close(); }} />
      )}
      {open?.what === "fix" && row && (
        <WriteWords title={open.topic.name} label={w("fixValue")} save={w("save")} start={open.topic.exact ?? open.topic.value} rows={2} onClose={close}
          onSave={async (value) => { const fixed: Verdict = { say: "fixed", value }; await act(() => source.verdict(row.id, open.topic.id, fixed)); close(); }} />
      )}
      {open?.what === "paper" && (
        <PaperPage name={open.name} page={open.page} load={() => source.pagePicture!(open.who, open.file, open.page)} onClose={close}
          onFiles={onOpenFile && (() => { close(); onOpenFile(open.file, open.page); })} />
      )}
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
