// The page before a call in the real window: what the server knows about the person our user picked (docs/MADAD_API.md, MM-05), and what the
// core has said so far, the languages and the deal of the last calls. Nobody has listened to the two voices yet, so nothing here is called ready, and what is missing is not called nothing.
import { useEffect, useMemo, useState, type ReactNode } from "react";
import { api } from "../../lib/ipc";
import type { PrivacyKind } from "../frame/privacy";
import { initial, languageName } from "../frame/SideHead";
import type { AgreedItem, Proof } from "../store/events";
import { useCall, useLineStore } from "../store/hooks";
import { callFor } from "../strip/shown";
import type { CallView } from "../store/lineStore";
import { word, type WindowLang } from "../words";
import { Before } from "./Before";
import { beforeFrom, findPlaces, whereAnswer, type BeforeAnswer, type Choices } from "./beforeAnswer";
import type { BeforeData, Check, Known, Place } from "./data";
import { calledName, entriesIn, type OpenEntry } from "./entries";
import type { FileNow } from "./pickLive";
import { WayThere } from "./Place";
import { useAnswers } from "./useAfter";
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

export interface LiveBeforeProps {
  lang: WindowLang;
  assistant: string;
  oneColumn?: boolean;
  /** Who our user picked for the call that comes. */
  file?: FileNow["file"];
  /** What the server knows about that file. */
  looks?: FileNow["looks"];
  onPick?: () => void;
  /** That file is not there any more. */
  onGone?: () => void;
  /** What a text goes by that is only for the user. */
  privacy?: PrivacyKind;
  /** What stands before all others: whether everybody in the call said yes. */
  first?: ReactNode;
  /** The page comes at once with it. False: it asks nothing yet, so it waits with the page. */
  atOnce?: boolean;
  /** "Read only" is chosen for the call that comes. */
  keepsNothing?: boolean;
}

export function LiveBefore(props: LiveBeforeProps) {
  const call = useCall();
  const { state } = call;
  const [none, setNone] = useState(false);
  useEffect(() => {
    if (state) return;
    const end = setTimeout(() => setNone(true), NO_CALL_MS);
    return () => clearTimeout(end);
  }, [state]);
  const { atOnce = Boolean(props.first), ...page } = props;
  return state || none || atOnce ? <BeforeNow {...page} call={call} /> : null;
}

const NO_LOOKS: FileNow["looks"] = { data: null, gone: false, again: () => {} };

/** What the server knows about the picked file, and the answers to its questions. */
function useFile(id: string | null, { data: answer, gone, again }: FileNow["looks"], lang: WindowLang) {
  const { answered, looked, onAnswer } = useAnswers(id, (fact, given) => api.madadAnswer(fact, given), again);
  const [places, setPlaces] = useState<{ of: string; choices: Choices } | null>(null);
  /** The answer that was given to "Is James in London?": the question goes at once, and comes back only when it was not kept. */
  const [told, setTold] = useState<BeforeAnswer | null>(null);
  const asks = answer !== null && answer.where === null && answer.where_ask;
  useEffect(() => {
    if (id === null || !asks) return;
    let here = true;
    (api.madadWhere(id) as Promise<{ choices: Choices }>).then(({ choices }) => { if (here) setPlaces({ of: id, choices }); }, () => undefined);
    return () => { here = false; };
  }, [id, asks]);
  const find = useMemo(() => (places && places.of === id ? findPlaces(places.choices, lang) : null), [places, id, lang]);
  const onWhere = (given: { place: Place["id"] } | "skip") => {
    const { country, city } = whereAnswer(given);
    setTold(answer);
    void api.madadWhereSet(id!, country, city ?? null).catch(() => setTold(null)).then(again);
  };
  /** The two that were chosen from, by their ids: a look at the page that was on its way meanwhile does not bring them back. */
  const [chose, setChose] = useState<string | null>(null);
  const two = answer?.which?.facts.map((one) => one.id).join() ?? null;
  const onWhich = (topic: string, given: { fact: string } | "later") => {
    setChose(two);
    void api.madadWhich(topic, given === "later" ? null : given.fact).catch(() => setChose(null)).then(again);
  };
  const known = answer && beforeFrom(answer, lang);
  return {
    gone, find, onWhere, onWhich, onAnswer,
    known: known && { ...known, where: told === answer ? undefined : known.where, open: looked(known.open), confirm: known.confirm && answered(known.confirm), which: chose !== null && chose === two ? [] : known.which },
  };
}

/** Its goal is written when it goes, so with the first word of the call at the latest. */
function BeforeNow({ call, file = null, looks = NO_LOOKS, onPick, onGone, privacy = "not_checked", ...page }: { call: CallView } & Omit<LiveBeforeProps, "atOnce">) {
  const store = useLineStore();
  // Without a state there is no call yet, whatever call this window showed before.
  const of = (call.state && store.callId()) ?? null;
  const { goal, onGoal, keep } = useGoal(of, useMemo(() => goalOf(of), [of]));
  const { known, gone, find, onWhere, onWhich, onAnswer } = useFile(call.state ? null : file?.id ?? null, call.state ? NO_LOOKS : looks, page.lang);
  useEffect(() => { if (gone) onGone?.(); }, [gone]);
  const said = beforeLive(callFor(call, privacy), page.lang);
  const name = file?.called;
  const data = known ? { ...said, ...known } : name && !call.state ? { ...said, them: { id: file!.id, name, initial: initial(name) } } : said;
  const person = data.them?.id;
  return (
    <WayThere value={person ? { says: "L.openFile", go: () => void api.madadOpenFile(person).catch(() => undefined) } : null}>
      <Before {...page} data={data} goal={goal} onGoal={onGoal} onGoalLeft={() => void keep()} goalCovered={privacy !== "private"} onCheck={null} onPick={onPick ?? null} onHear={null}
        onWhere={onWhere} findPlaces={find} onWhich={onWhich} onConfirm={(id, answer) => void onAnswer(id, answer)} />
    </WayThere>
  );
}
