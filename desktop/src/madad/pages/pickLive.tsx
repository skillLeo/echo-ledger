// "Who is this call with?" in the real window: who our user picked, and the choice. Who may be on the call is a question of the server, so
// its names stand in the choice only, first and with the reason. Nothing of a file is asked for or shown before our user picked it.
import { useEffect, useMemo, useState, type ReactNode } from "react";
import { api } from "../../lib/ipc";
import { useLineStore } from "../store/hooks";
import type { CallState } from "../store/events";
import { word, type WindowLang, type WordKey } from "../words";
import type { BeforeAnswer } from "./beforeAnswer";
import type { Person } from "./data";
import { calledName } from "./entries";
import { factsFrom, type FileFacts } from "./fileFacts";
import { FilePicker } from "./FilePicker";
import { useLooks, type Looks } from "./useAfter";

interface Listed {
  id: string;
  name: string;
  kind: string | null;
}
const WHY = { number: "pick.why.number", email: "pick.why.email", name: "pick.why.name", title: "pick.why.title", last: "pick.why.last" } as const satisfies Record<string, WordKey>;
/** What the server says about who may be on the call (docs/MADAD_API.md, MM-16b). */
export interface WhoAnswer {
  files: (Listed & { why: string })[];
}

/** The list waits this long for the question who it may be: a name that comes later would move the others under the pointer. */
export const WHO_MS = 1500;
/** The names did not come, offline maybe: they are asked for again after this. */
export const NAMES_AGAIN_MS = 10_000;

/** Something is still being read, or somebody writes the sentences: the server is asked again. */
const goesOn = ({ read, sentences }: BeforeAnswer) => read.done < read.of || sentences?.state === "writing";

const personOf = ({ id, name, kind }: Listed): Person => ({ id, name, kind: kind === "team" ? "team" : "person" });

/** The ones it may be stand first, at most two, each with the reason. Every one is there once. */
export function peopleFrom(all: readonly Listed[], { files }: WhoAnswer, lang: WindowLang): Person[] {
  const maybe = files.slice(0, 2);
  return [
    ...maybe.map((one) => ({ ...personOf(one), about: one.why in WHY ? word(WHY[one.why as keyof typeof WHY], lang) : undefined })),
    ...all.filter(({ id }) => !maybe.some((one) => one.id === id)).map(personOf),
  ];
}

const nobody: WhoAnswer = { files: [] };
const whoIsIt = () => Promise.race([
  api.madadWho().then((answer) => (Array.isArray((answer as WhoAnswer | null)?.files) ? (answer as WhoAnswer) : nobody), () => nobody),
  new Promise<WhoAnswer>((late) => setTimeout(() => late(nobody), WHO_MS)),
]);

export interface FileNow {
  /** Who our user picked. `name` is null as long as this window does not know it; `called` is how a sentence names them. */
  file: { id: string; name: string | null; called: string | null } | null;
  picker: (close: () => void) => ReactNode;
  /** What the server knows about it, for the page before a call. */
  looks: Looks<BeforeAnswer>;
  /** The same for the head and the side panel, also during the call. Null as long as nobody answered. */
  facts: FileFacts | null;
  /** The file is not there any more. */
  forget: () => void;
}

/** Around the window: who the call on the page is with. `runs`: it goes on now, so the core gives the pick to it; before a call the pick waits
 *  in the core for the start. */
export function FileOf({ lang, assistant, state, runs, children }: { lang: WindowLang; assistant: string; state: CallState | undefined; runs: boolean; children: (now: FileNow) => ReactNode }) {
  const store = useLineStore();
  const [waits, setWaits] = useState<string | null>(null);
  const [all, setAll] = useState<readonly Listed[] | null>(null);
  const isBefore = state === undefined;
  useEffect(() => {
    if (!isBefore) return;
    let here = true;
    // A window that is opened again: the core still has the file that waits.
    api.madadPicked().then((id) => { if (here && id) setWaits((mine) => mine ?? id); }, () => undefined);
    return () => { here = false; };
  }, [isBefore]);
  const inCall = state?.file_id;
  // What waited is the call's as soon as the core says so; until then it stays in its place.
  useEffect(() => { if (inCall) setWaits(null); }, [inCall]);
  const id = inCall ?? (isBefore || runs ? waits : null);
  const known = all?.find((one) => one.id === id);
  useEffect(() => {
    if (id === null || known) return;
    let here = true;
    let later: ReturnType<typeof setTimeout>;
    const ask = () => void api.madadPeople().then((people) => { if (here) setAll(people); }, () => { if (here) later = setTimeout(ask, NAMES_AGAIN_MS); });
    ask();
    return () => { here = false; clearTimeout(later); };
  }, [id, known]);
  const looks = useLooks(id, () => api.madadBefore(id!) as Promise<BeforeAnswer>, goesOn);
  const facts = useMemo(() => looks.data && factsFrom(looks.data, lang), [looks.data, lang]);
  const pick = async (file: string | null) => {
    await api.madadPick(runs ? store.callId() ?? null : null, file);
    // In a call the core says who it is with.
    setWaits(runs ? null : file);
  };
  return children({
    file: id === null ? null : { id, name: known?.name ?? null, called: known ? calledName(known) : null },
    looks, facts,
    picker: (close) => <LivePicker lang={lang} assistant={assistant} picked={id} onAll={setAll} onPick={(file) => pick(file).then(close)} />,
    forget: () => { setWaits(null); void api.madadPick(null, null).catch(() => undefined); },
  });
}

function LivePicker({ lang, assistant, picked, onAll, onPick }: { lang: WindowLang; assistant: string; picked: string | null; onAll: (all: readonly Listed[]) => void; onPick: (id: string | null) => Promise<void> }) {
  const [list, setList] = useState<{ all: readonly Listed[]; who: WhoAnswer } | null>(null);
  const [failed, setFailed] = useState<"list" | "pick" | null>(null);
  const [looks, setLooks] = useState(0);
  useEffect(() => {
    let here = true;
    setFailed(null);
    Promise.all([api.madadPeople(), whoIsIt()]).then(([all, who]) => {
      if (!here) return;
      onAll(all);
      setList({ all, who });
    }, () => { if (here) setFailed("list"); });
    return () => { here = false; };
  }, [looks]);
  const pick = (id: string | null) => { setFailed(null); onPick(id).catch(() => setFailed("pick")); };
  // The new one is in the list before it is picked: when only the pick fails, it can be picked there.
  const add = async (name: string) => {
    const made = await api.madadPersonNew(name);
    const all = [...(list?.all ?? []), made];
    setList((now) => now && { ...now, all });
    onAll(all);
    pick(made.id);
  };
  return (
    <FilePicker lang={lang} assistant={assistant} people={list && peopleFrom(list.all, list.who, lang)} picked={picked} failed={failed} onAgain={() => setLooks((n) => n + 1)} onAdd={list && add}
      onPick={pick} />
  );
}
