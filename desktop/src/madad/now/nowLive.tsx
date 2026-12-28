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
import type { AfterNow } from "../pages";
import { proofOfLine } from "../side/hear";
import type { FinishedLine, Proof } from "../store/events";
import { useLineStore } from "../store/hooks";
import type { CallView } from "../store/lineStore";
import { word, type WindowLang } from "../words";
import { finished, heardIn, saidIn } from "./heard";
import { ASK, Heard, Question, type HeardProps } from "./WhatNow";
import { whatNow, type Best, type Why } from "./best";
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

/** The finished lines of the call that is over, read again when one of them changes. */
function useFinished(of: string | null) {
  const store = useLineStore();
  const read = useCallback(() => (of === null ? [] : finished(store.lists.all.ids().map((id) => store.line(id)))), [store, of]);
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

/** What the rules say. A mistake in them asks nothing. */
function bestOf(...of: Parameters<typeof saidIn>): { best: Best; why: Why } | null {
  try {
    return whatNow(saidIn(...of));
  } catch {
    return null;
  }
}

export function NowOf({ lang, call, them, over, keepsNothing, after, choices, onChange, onHear, children }: NowOfProps) {
  const id = useLineStore().callId();
  const isOn = usePageFlag();
  const of = isOn && over && !keepsNothing && id ? id : null;
  const stands = useStands(of);
  const lines = useFinished(of);
  const [kept, setKept] = useState(keptFor);
  const [opened, setOpened] = useState<{ of: string | null; is: "busy" | "open" | "failed" | "wait" } | null>(null);
  const data = after?.data ?? null;
  const country = call.state?.sides.me.country;
  const task = Boolean(data?.steps.length || data?.heard?.length);
  const now = useMemo(() => bestOf(lines, { task, country }), [lines, task, country]);
  const often = isOn ? { name: say("ask", lang), options: ASK.map((value) => ({ value, label: say(`ask.${value}`, lang) })) } : undefined;
  if (of === null || data?.keptNothing || after?.isGone) return children({ asks: false, often, around: asItIs });

  const name = them || word("before.they", lang);
  const asks = now !== null && stands === "transcribe" && kept !== of && !data?.filing && choices.ask !== "never" && (choices.ask === "always" || now.best !== "none");
  const is = opened?.of === of ? opened.is : null;
  const open = (copy: boolean) => {
    setOpened({ of, is: "busy" });
    api.madadPageOpen(of, lang, copy).then(() => setOpened({ of, is: "open" }), (error: { code?: unknown } | null) => setOpened({ of, is: error?.code === "not_yet" ? "wait" : "failed" }));
  };
  // Without a file the server has no page for the call, and before the call is there nothing can be opened at all.
  const reason = data === null ? say("wait", lang) : data.them?.id === undefined ? say("noFile", lang) : null;
  return children({
    asks,
    often,
    around: (today) => (
      <Guard of={of} instead={today}>
        <div className="mdn" data-asks={asks || undefined}>
          <div className="mdn-main">
            {asks && now ? (
              <Question lang={lang} name={name} best={now.best} why={now.why} sample={sampleOf(lines, lang)} isRead={data !== null && !data.reading} reason={reason} busy={is === "busy"}
                said={is === "open" ? { text: say("opened", lang) } : is === "wait" ? { text: say("wait", lang) } : is === "failed" ? { text: say("failed", lang), bad: true } : null}
                onOpen={open} onKeep={() => { keptFor = of; setKept(of); }} ask={choices.ask} onAsk={(ask) => onChange({ ask })} />
            ) : today}
          </div>
          <HeardNow lang={lang} digits={choices.digits} name={name} lines={lines} data={data} comes={stands === null || stands === "closing" || stands === "asked" || stands === "transcribe"} onHear={onHear} />
        </div>
      </Guard>
    ),
  });
}

/** The newest clear price. */
const sampleOf = (lines: readonly FinishedLine[], lang: WindowLang) => heardIn(lines.map((line) => ({ ...line, facts: line.facts.filter(({ kind }) => kind === "amount") })), lang).pop()?.text;

function HeardNow({ lines, onHear, ...of }: Omit<HeardProps, "values" | "onHear"> & { lines: readonly FinishedLine[]; onHear: (proof: Proof) => void }) {
  const store = useLineStore();
  const values = useMemo(() => heardIn(lines, of.lang), [lines, of.lang]);
  return <Heard {...of} values={values} onHear={({ line_id, fact_id }) => { const proof = proofOfLine(store.line(line_id), fact_id); if (proof) onHear(proof); }} />;
}

