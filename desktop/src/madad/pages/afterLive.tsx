// The page after a call in the real window (docs/MADAD_API.md, MM-04a). Until the server said something its lines stay on the page: "no next
// steps" would not be true before. What comes back for another call never reaches it.
import { useEffect, useMemo, useState, type ReactNode } from "react";
import { api } from "../../lib/ipc";
import type { PageAnswer } from "../agreed/ClientAnswer";
import { cardOf } from "../agreed/handover";
import type { PrivacyKind } from "../frame/privacy";
import type { FrameSize } from "../frame/size";
import { useLineStore } from "../store/hooks";
import type { CallView } from "../store/lineStore";
import { word, type WindowLang } from "../words";
import { After, AfterGone } from "./After";
import { afterFrom, type AfterAnswer } from "./afterAnswer";
import type { AfterData, Filing } from "./data";
import { PlacesOf } from "./Place";
import { AfterStrip, AfterStripHead } from "./strips";
import { typedFor, TypedOf } from "./typed";
import { useAfter } from "./useAfter";

type Asked = Awaited<ReturnType<typeof api.madadFiling>>;

/** The question whether the call goes to a file that others can see. It ends with any answer, also with one that was given elsewhere. */
async function filingOf(asked: Asked, inFile: string | null): Promise<Filing | null> {
  if (!asked || (inFile !== null && inFile !== asked.was) || inFile === asked.file) return null;
  const all = await api.madadPeople();
  const name = all.find((one) => one.id === asked.file)?.name;
  return name === undefined ? null : { id: asked.id, name, people: asked.people, link: asked.link };
}

async function load(call: string) {
  const [answer, asked] = await Promise.all([api.madadAfter(call) as Promise<AfterAnswer>, api.madadFiling(call).catch(() => null)]);
  return { answer, filing: answer.kept ? await filingOf(asked, answer.file?.id ?? null).catch(() => null) : null };
}

export interface AfterNow {
  /** What the strip says beside the assistant's name. */
  head: ReactNode;
  strip: (as: FrameSize["strip"]) => ReactNode;
  /** Whether anything stands in the strip. */
  hasStrip: boolean;
  /** `send`: the way of the agreed card to the other side. `cardIs`: how far it has come. */
  page: (as: FrameSize["strip"], send?: ReactNode, isReady?: boolean, cardIs?: PageAnswer["state"]) => ReactNode;
  /** What the page is made of; null when the call is gone (`isGone`). */
  data: AfterData | null;
  isGone?: true;
}

/** Around the window: the page of the call that is over. Null: none is over, or nothing is known of it yet. `openRecording`: null when there is
 *  none to open. */
export function AfterOf({ lang, assistant, call, them, over, privacy, children }: { lang: WindowLang; assistant: string; call: CallView; /** What the window calls the other side; empty when nobody knows. */ them: string; over: boolean; privacy: PrivacyKind; children: (after: AfterNow | null, openRecording: (() => void) | null) => ReactNode }) {
  const id = useLineStore().callId();
  const of = over && id ? id : null;
  const typed = of === null ? null : typedFor(of);
  const { data, gone, onAnswer, again } = useAfter(of, {
    load: () => load(of!),
    read: ({ answer, filing }): AfterData => ({ ...afterFrom(answer, lang, them), card: { state: "none", sides: [] }, message: null, filing, isPrivate: answer.private === true }),
    answer: (fact, answer) => api.madadAnswer(fact, answer),
  }, typed);
  // Who it was is chosen in the app, so the page asks for it again when our user comes back from there.
  const isNobodys = data !== null && !data.keptNothing && data.them?.id === undefined;
  useEffect(() => {
    if (!isNobodys) return;
    const back = () => { if (document.visibilityState === "visible") again(); };
    window.addEventListener("focus", back);
    document.addEventListener("visibilitychange", back);
    return () => {
      window.removeEventListener("focus", back);
      document.removeEventListener("visibilitychange", back);
    };
  }, [isNobodys, again]);
  const [goal, setGoal] = useState({ of, text: "" });
  useEffect(() => {
    if (of === null) return;
    let here = true;
    api.callGoal(of).then((text) => { if (here) setGoal({ of, text: text ?? "" }); }, () => undefined);
    return () => { here = false; };
  }, [of]);
  const { sides } = call.state ?? {};
  // Without a read back of this call it is only what was agreed before it, and the deal of one person is never on the page of another.
  const isTheirs = call.agreed?.file_id === undefined || call.agreed.file_id === call.state?.file_id;
  const card = useMemo(() => (call.agreed && call.agreed.state !== "none" && isTheirs && sides ? cardOf(call.agreed, sides.me.lang, sides.them.lang) : undefined), [call.agreed, isTheirs, sides]);
  // Always around it, also while nobody knows whose call it was: the window below stays the same one when a call ends.
  const around = (after: AfterNow | null, open: (() => void) | null) => <PlacesOf value={data?.them?.id ?? null}><TypedOf value={typed}>{children(after, open)}</TypedOf></PlacesOf>;
  if (gone) return around({ head: null, strip: () => null, hasStrip: false, page: () => <AfterGone lang={lang} />, data: null, isGone: true }, null);
  // Refused only while the app is locked, and then this page is covered as well.
  const openRecording = of && !data?.keptNothing ? () => void api.madadOpenRecording(of).catch(() => undefined) : null;
  if (!data) return around(null, openRecording);
  const shown: AfterData = { ...data, card: card ?? data.card };
  // A call that was only read, and a page with nothing to answer, need no strip.
  const hasStrip = !data.keptNothing && data.learned.length > 0;
  const own = goal.of === of ? goal.text : "";
  return around({
    head: hasStrip && <AfterStripHead lang={lang} assistant={assistant} data={shown} />,
    strip: (as) => <AfterStrip lang={lang} as={as} assistant={assistant} data={shown} onAnswer={onAnswer} />,
    hasStrip,
    data: shown,
    page: (as, send, isReady, cardIs) => (
      <After lang={lang} assistant={assistant} data={shown} goal={privacy === "private" || !own ? own : word("side.privateOnly", lang)} onStep={null} onRemind={null} onWhatsApp={null} onCopy={null} onEdit={null}
        send={send} isReady={isReady} cardIs={cardIs} learned={as === "row" ? { onAnswer } : null} onAnswer={(fact, answer) => void onAnswer(fact, answer)} onKeep={(id) => api.madadFileNow(of!, id).finally(again)} />
    ),
  }, openRecording);
}
