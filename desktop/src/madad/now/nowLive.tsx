// "What now?" in the real window (flag md_page; the window itself is md_window). The moment a call ends its page is there with what was heard
// clearly in it, and the question comes when it may:
//   · today's own question about the recording (Transcribe, Save audio only, Delete) always goes first, so there are never two;
//   · never after a call that was only read, nor for a recording that is not transcribed or is gone;
//   · never beside the question whose file the call goes to;
//   · and only as often as the person wants to be asked.
// Everything else is today's page after a call. With the switch off, or when anything here fails, that page stands there alone. Nothing here
// touches the recording.
import { useCallback, useEffect, useMemo, useState, type ReactNode } from "react";
import { api, listenTo, type UiFlagsAnswer } from "../../lib/ipc";
import type { AdjustPanelProps, CallChoices, ChangeChoices } from "../adjust";
import { Guard } from "../live";
import type { AfterData, AfterNow } from "../pages";
import type { Proof } from "../store/events";
import { useLineStore } from "../store/hooks";
import type { CallView, StoredLine } from "../store/lineStore";
import { word, type WindowLang } from "../words";
import { agreedIn, allSaid, finished, priceIn, saidIn } from "./heard";
import { ASK, Heard, Question } from "./WhatNow";
import { whatNow, type Best, type Why } from "./best";
import { privateIn } from "./private";
import { say } from "./words";

export const PAGE_FLAG = "md_page";
/** How the recording stands is asked this often until it is settled: first the call is closed, then the old question may wait long. */
export const STANDS_EVERY_MS = 1000;
export const STANDS_LATER_MS = 5000;
const OFTEN = 30;
/** Lines that change after the call (the second ear, a correction) are read together. */
export const READ_EVERY_MS = 250;

type Stands = Awaited<ReturnType<typeof api.madadWhatNow>>;

function usePageFlag(): boolean {
  const [on, setOn] = useState(false);
  useEffect(() => {
    let here = true;
    const take = (answer: UiFlagsAnswer) => { if (here) setOn(answer?.ui_flags?.[PAGE_FLAG] === true); };
    const listening = listenTo("ui:flags", take);
    api.uiFlags().then(take, () => undefined);
    return () => { here = false; listening.then((stop) => stop(), () => undefined); };
  }, []);
  return on;
}

/** What becomes of the recording. Null: not known, so nothing is asked. */
function useStands(of: string | null): Stands | null {
  const [now, setNow] = useState<{ of: string | null; stands: Stands | null }>({ of, stands: null });
  useEffect(() => {
    if (of === null) return;
    let here = true;
    let later: ReturnType<typeof setTimeout>;
    let looks = 0;
    const look = async () => {
      const stands = await api.madadWhatNow(of).catch(() => null);
      if (!here) return;
      if (stands) setNow((was) => (was.of === of && was.stands === stands ? was : { of, stands }));
      if (!stands || stands === "closing" || stands === "asked") later = setTimeout(() => void look(), looks++ < OFTEN ? STANDS_EVERY_MS : STANDS_LATER_MS);
    };
    void look();
    return () => { here = false; clearTimeout(later); };
  }, [of]);
  return now.of === of ? now.stands : null;
}

/** The lines of the call that is over, read again when one of them changes. */
function useLinesOf(of: string | null): readonly StoredLine[] {
  const store = useLineStore();
  const read = useCallback(() => (of === null ? [] : store.lists.all.ids().flatMap((id) => store.line(id) ?? [])), [store, of]);
  const [lines, setLines] = useState(read);
  useEffect(() => {
    setLines(read());
    if (of === null) return;
    let later: ReturnType<typeof setTimeout> | undefined;
    const stop = store.subscribeLines(() => { later ??= setTimeout(() => { later = undefined; setLines(read()); }, READ_EVERY_MS); });
    return () => { stop(); clearTimeout(later); };
  }, [store, of, read]);
  return lines;
}

/** The last call whose page stays with its owner. Kept as long as this page of the window lives, so closing and opening asks no second time. */
let keptFor: string | null = null;

export interface NowOfProps {
  lang: WindowLang;
  call: CallView;
  /** The other side, as the window calls them; empty when nobody knows. */
  them: string;
  over: boolean;
  /** The call was only read: nothing of it is kept, and nothing is asked. */
  keepsNothing: boolean;
  after: AfterNow | null;
  choices: CallChoices;
  onChange: ChangeChoices;
  onHear: (proof: Proof) => void;
  children: (now: NowPage) => ReactNode;
}
export interface NowPage {
  /** Adjust has the choice how often it asks, so "Never" can be undone. Left out while the switch is off. */
  often?: AdjustPanelProps["asks"];
  /** The question stands there: then nothing else asks, and the strip leaves its room. */
  asks: boolean;
  /** Around today's page after a call, or the lines of the call. */
  around: (today: ReactNode) => ReactNode;
}

/** Without "What now?" the page stands there alone. */
const asItIs = (today: ReactNode) => today;

/** What is worked out for the parts of the window around this page stands outside of its Guard. A mistake in it leaves that part away. */
function safely<T>(work: () => T): T | undefined {
  try {
    return work();
  } catch {
    return undefined;
  }
}
/** What the rules say. Without them nothing is asked. `isWorthIt`: there is something in the call that could be sent. A private one has that no
 *  less than another, and its mark alone is no reason to ask. */
const bestOf = (lines: readonly StoredLine[], data: AfterData | null, country: string | undefined): { best: Best; why: Why; isWorthIt: boolean } | undefined =>
  safely(() => {
    const said = saidIn(finished(lines), { task: Boolean(data?.steps.length || data?.heard?.length), country });
    // The window heard it live, the server read the finished words: one of the two is enough.
    const isPrivate = data?.isPrivate === true || privateIn(allSaid(lines)) !== null;
    return { ...whatNow({ ...said, private: isPrivate }), isWorthIt: whatNow(said).best !== "none" };
  });

export function NowOf({ lang, call, them, over, keepsNothing, after, choices, onChange, onHear, children }: NowOfProps) {
  const id = useLineStore().callId();
  const isOn = usePageFlag();
  const of = isOn && over && !keepsNothing && id ? id : null;
  const stands = useStands(of);
  const lines = useLinesOf(of);
  const [kept, setKept] = useState(keptFor);
  const [broken, setBroken] = useState<string | null>(null);
  const data = after?.data ?? null;
  const country = call.state?.sides.me.country;
  const now = useMemo(() => bestOf(lines, data, country), [lines, data, country]);
  const often = isOn ? safely(() => ({ name: say("ask", lang), options: ASK.map((value) => ({ value, label: say(`ask.${value}`, lang) })) })) : undefined;
  if (of === null || broken === of || data?.keptNothing || after?.isGone) return children({ asks: false, often, around: asItIs });

  const asks = now !== undefined && stands === "transcribe" && kept !== of && !data?.filing && choices.ask !== "never" && (choices.ask === "always" || now.isWorthIt);
  return children({
    asks,
    often,
    around: (today) => (
      <Guard of={of} instead={<Broken today={today} tell={() => setBroken(of)} />}>
        <Page of={of} lang={lang} call={call} lines={lines} data={data} them={them} best={asks ? now : undefined} choices={choices} onChange={onChange} onHear={onHear} today={today}
          comes={stands === null || stands === "closing" || stands === "asked" || stands === "transcribe"} onKeep={() => { keptFor = of; setKept(of); }} />
      </Guard>
    ),
  });
}

/** Today's page, and the window around it has to know: the strip comes back too. */
function Broken({ today, tell }: { today: ReactNode; tell: () => void }) {
  // Once: the window then draws today's page by itself.
  // eslint-disable-next-line react-hooks/exhaustive-deps
  useEffect(tell, []);
  return <>{today}</>;
}

interface PageProps extends Pick<NowOfProps, "lang" | "call" | "them" | "choices" | "onChange" | "onHear"> {
  of: string;
  lines: readonly StoredLine[];
  data: AfterData | null;
  /** The question, when it may be asked now. */
  best?: { best: Best; why: Why };
  today: ReactNode;
  comes: boolean;
  onKeep: () => void;
}
/** The question or today's page, and what was heard beside it. All that they need is worked out here, inside the Guard. */
function Page({ of, lang, call, lines, data, them, best, choices, onChange, onHear, today, comes, onKeep }: PageProps) {
  const [opened, setOpened] = useState<{ of: string; is: "busy" | "window" | "browser" | "failed" | "wait" } | null>(null);
  const points = useMemo(() => agreedIn(call, lines, lang), [call, lines, lang]);
  const is = opened?.of === of ? opened.is : null;
  /** Why the recording did not open. */
  const [refused, setRefused] = useState<{ of: string; says: "after.gone" | "agreed.failed" } | null>(null);
  const openRecording = () => {
    setRefused(null);
    api.madadOpenRecording(of).catch((error: { code?: unknown } | null) => setRefused({ of, says: error?.code === "not_found" ? "after.gone" : "agreed.failed" }));
  };
  const open = (copy: boolean) => {
    setOpened({ of, is: "busy" });
    api.madadPageOpen(of, lang, copy).then((is) => setOpened({ of, is }), (error: { code?: unknown } | null) => setOpened({ of, is: error?.code === "not_yet" ? "wait" : "failed" }));
  };
  // Without a file the server has no page for the call, and before the call is there nothing can be opened at all.
  const reason = data === null ? say("wait", lang) : data.them?.id === undefined ? say("noFile", lang) : null;
  return (
    // The question and the page after it each begin at their top: in a small window the question was scrolled down to its last button.
    <div key={best ? "question" : "page"} className="mdn" data-asks={best ? true : undefined}>
      <div className="mdn-main">
        {best ? (
          <Question lang={lang} name={them || word("before.they", lang)} best={best.best} why={best.why} sample={priceIn(points)} isRead={data !== null && !data.reading} reason={reason} busy={is === "busy"}
            onChoose={data !== null && reason !== null ? openRecording : undefined} refused={refused?.of === of ? word(refused.says, lang) : null}
            said={is === "browser" || is === "window" ? { text: say(is === "window" ? "openedHere" : "opened", lang) } : is === "wait" ? { text: say("wait", lang) } : is === "failed" ? { text: say("failed", lang), bad: true } : null}
            onOpen={open} onKeep={onKeep} ask={choices.ask} onAsk={(ask) => onChange({ ask })} />
        ) : today}
      </div>
      <Heard lang={lang} digits={choices.digits} values={points} data={data} isTwice={!best && data !== null} comes={comes} onHear={onHear} />
    </div>
  );
}
