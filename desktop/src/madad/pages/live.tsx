// The page before a call in the real window, from what the core has said so far. Nobody has listened to the two voices yet and nobody has
// said what is in the file, so neither is called ready, agreed or open.
import { useEffect, useState } from "react";
import { api } from "../../lib/ipc";
import { initial, languageName } from "../frame/SideHead";
import type { CallState } from "../store/events";
import { useCall } from "../store/hooks";
import { word, type WindowLang } from "../words";
import { Before } from "./Before";
import type { BeforeData, Check } from "./data";
import { calledName } from "./entries";
import { useGoal, type GoalCore } from "./useGoal";
import "../styles";
import "./pages.css";

/** The core tells a window that opens during a call at once how it stands. After so long without a word there is none, and only then does
 *  this page come: it never flashes over a call. */
export const NO_CALL_MS = 300;

const GOAL: GoalCore = { read: () => api.callGoal(), write: (goal) => api.callGoalSet(goal) };

export function beforeLive(state: CallState | undefined, lang: WindowLang): BeforeData {
  const { me, them } = state?.sides ?? {};
  const speaks = (kind: Check["kind"], side: { lang: string } | undefined): Check[] => (side?.lang ? [{ kind, value: languageName(side.lang, lang), state: "ok" }] : []);
  const name = them?.name && calledName({ name: them.name, kind: null });
  const { pack } = state ?? {};
  return {
    me: { initial: initial(word("L.you", lang)) },
    checks: [...speaks("my_language", me), ...speaks("their_language", them)],
    unheard: true,
    them: name ? { name, initial: initial(name) } : null,
    file: pack?.state === "reading" && pack.read !== undefined && pack.of ? { state: "reading", read: pack.read, of: pack.of } : { state: "none" },
    lastAgreed: null,
    open: [],
    sentences: [],
  };
}

export function LiveBefore({ lang, assistant, oneColumn }: { lang: WindowLang; assistant: string; oneColumn?: boolean }) {
  const { state } = useCall();
  const [none, setNone] = useState(false);
  useEffect(() => {
    if (state) return;
    const end = setTimeout(() => setNone(true), NO_CALL_MS);
    return () => clearTimeout(end);
  }, [state]);
  return state || none ? <BeforeNow lang={lang} assistant={assistant} oneColumn={oneColumn} state={state} /> : null;
}

/** Its goal is written when it goes, so with the first word of the call at the latest. */
function BeforeNow({ state, ...page }: { state: CallState | undefined } & Parameters<typeof LiveBefore>[0]) {
  const { goal, onGoal, keep } = useGoal(GOAL);
  return <Before {...page} data={beforeLive(state, page.lang)} goal={goal} onGoal={onGoal} onGoalLeft={() => void keep()} onCheck={null} onPick={null} onHear={null} />;
}
