// The page before a call in the real window, from what the core has said so far: the languages, and the deal of the last calls with what is
// still open in it. Nobody has listened to the two voices yet, so nothing here is called ready, and what is missing is not called nothing.
import { useEffect, useMemo, useState, type ReactNode } from "react";
import { api } from "../../lib/ipc";
import { initial, languageName } from "../frame/SideHead";
import type { AgreedItem, Proof } from "../store/events";
import { useCall, useLineStore } from "../store/hooks";
import type { CallView } from "../store/lineStore";
import { word, type WindowLang } from "../words";
import { Before } from "./Before";
import type { BeforeData, Check, Known } from "./data";
import { calledName, entriesIn, type OpenEntry } from "./entries";
import { useGoal, type GoalCore } from "./useGoal";
import "../styles";
import "./pages.css";

/** The core tells a window that opens during a call at once how it stands. After so long without a word there is none, and only then does
 *  this page come: it never flashes over a call. */
export const NO_CALL_MS = 300;

const goalOf = (call: string | null): GoalCore => ({ read: () => api.callGoal(call), write: (goal) => api.callGoalSet(call, goal) });

const day = (proof: Proof) => ("at" in proof && proof.at ? Date.parse(proof.at) : 0);
const saidAt = (item: AgreedItem) => Math.max(0, ...(item.deal?.proof ?? []).map(day));

/** What one side wants and the other has not agreed to, or only the name of a point where nobody has said a value. */
function openOf({ id, topic, deal, offer }: AgreedItem): (OpenEntry | { id: string; topic: AgreedItem["topic"] })[] {
  if (!offer) return deal ? [] : [{ id, topic }];
  const { by, value, state, proof } = offer;
  if (state === "yes_me" || state === "yes_them") return [{ id, topic, what: "yes_waits", yes_by: state === "yes_me" ? "me" : "them", value, proof }];
  return [{ id, topic, what: "offer", by, value, proof }];
}

export function beforeLive({ state, agreed }: Pick<CallView, "state" | "agreed">, lang: WindowLang): BeforeData {
  const { me, them } = state?.sides ?? {};
  const speaks = (kind: Check["kind"], side: { lang: string } | undefined): Check[] => (side?.lang ? [{ kind, value: languageName(side.lang, lang), state: "ok" }] : []);
  const name = them?.name && calledName({ name: them.name, kind: null });
  const { pack } = state ?? {};
  // The deal of one person never stands on the page of another.
  const items = agreed && (agreed.file_id === undefined || agreed.file_id === state?.file_id) ? agreed.items : [];
  const { valueOf, known, open } = entriesIn(lang, name || word("before.they", lang));
  const [last] = items.filter((item) => item.deal).sort((a, b) => saidAt(b) - saidAt(a));
  const lastAgreed = (): Known[] => {
    if (!last?.deal) return [];
    const entry = { id: last.id, topic: last.topic, ...last.deal };
    const value = valueOf(entry);
    return known(entry, value && `${last.topic.names[lang]}: ${value}`);
  };
  return {
    me: { initial: initial(word("L.you", lang)) },
    checks: [...speaks("my_language", me), ...speaks("their_language", them)],
    unheard: true,
    them: name ? { id: state?.file_id ?? "", name, initial: initial(name) } : null,
    file: pack?.state === "reading" && pack.read !== undefined && pack.of ? { state: "reading", read: pack.read, of: pack.of } : { state: "none" },
    lastAgreed: lastAgreed()[0] ?? null,
    open: items.flatMap(openOf).flatMap((one) => ("what" in one ? open(one) : { id: one.id, text: one.topic.names[lang], from: "" })),
    sentences: null,
  };
}

export function LiveBefore({ lang, assistant, oneColumn, first }: { lang: WindowLang; assistant: string; oneColumn?: boolean; first?: ReactNode }) {
  const now = useCall();
  // A call that has to be agreed to first (`first`) is a new one: what the call before it left here is not about it.
  const state = first && now.state?.state === "after" ? null : now.state;
  const call = useMemo(() => ({ ...now, state }), [now, state]);
  const [none, setNone] = useState(false);
  useEffect(() => {
    if (state) return;
    const end = setTimeout(() => setNone(true), NO_CALL_MS);
    return () => clearTimeout(end);
  }, [state]);
  return state || none || first ? <BeforeNow lang={lang} assistant={assistant} oneColumn={oneColumn} first={first} call={call} /> : null;
}

/** Its goal is written when it goes, so with the first word of the call at the latest. */
function BeforeNow({ call, ...page }: { call: CallView } & Parameters<typeof LiveBefore>[0]) {
  const store = useLineStore();
  // Without a state there is no call yet, whatever call this window showed before.
  const of = (call.state && store.callId()) ?? null;
  const { goal, onGoal, keep } = useGoal(of, useMemo(() => goalOf(of), [of]));
  return <Before {...page} data={beforeLive(call, page.lang)} goal={goal} onGoal={onGoal} onGoalLeft={() => void keep()} onCheck={null} onPick={null} onHear={null} />;
}
