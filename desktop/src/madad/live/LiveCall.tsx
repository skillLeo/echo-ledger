// The call in the window: the core's messages go into the store of lines, and what the frame shows of the call comes out of
// it. The window decides nothing: what is missing is asked for again (web/follow.ts), and what nobody said is not shown.
import { Component, memo, useEffect, useMemo, useState, useSyncExternalStore, type ReactNode } from "react";
import { AgainProvider, type Again } from "../again";
import type { CallTime } from "../frame/clock";
import type { FrameViewProps, Moment } from "../frame/FrameView";
import type { CallState, Fact, Level } from "../store/events";
import { LineStoreProvider, useCall, useLine, useLineStore, useTalking } from "../store/hooks";
import type { CallView, LineStore } from "../store/lineStore";
import type { StripActions } from "../strip/actions";
import { levelOf, sender, stripActions, type Send } from "../strip/live";
import { follow, type Follower } from "../web/follow";
import { Lines, type LinesProps } from "../web/Lines";
import { word } from "../words";
import { coreCall } from "./core";

/** What the frame shows of the call. */
export interface LiveView extends Pick<FrameViewProps, "talking" | "app" | "captionsOn" | "catchingUp"> {
  moment: Moment;
  time: CallTime;
  /** The other side's name; empty while nobody has said it. */
  them: string;
  /** The language our user reads, once the call has said it. */
  captionLang?: string;
  /** The call around its lines, for the strip. */
  call: CallView;
  /** The fact the open card is about, and the language it was said in. */
  fact?: Fact;
  spoken?: string;
  lineStart: (id: string) => number | undefined;
  /** Another number for each call and for each other customer's file: the `key` of all that holds what the user has begun. */
  whose: number;
  /** What the strip's buttons do now. */
  actions: StripActions;
  /** Null while nothing takes another level. */
  onLevel: ((level: Level) => void) | null;
  /** Every other command of the user. Null while there is no call. */
  send: Send | null;
}

const MOMENTS: Record<CallState["state"], Moment> = { before: "before", live: "live", paused: "paused", after: "after", ended: "after" };

/** One for as long as the page lives. A window that is closed draws nothing, but its lines go on: opened again it stands at
 *  now, and nothing plays back. */
let kept: Follower | undefined;
export const theCall = () => (kept ??= follow(coreCall()));

/** No call at all. */
let nobody: Follower | undefined;
const noCall = () => (nobody ??= follow({ open: () => () => undefined }));

export interface LiveCallProps {
  /** Another call than the computer's, in a test. */
  of?: Follower;
  /** The next call waits until everybody said yes. The one before it goes from the window with all its names, lines and deals:
   *  beside the question they would be taken for this call's. */
  waits?: boolean;
  children: (live: LiveView) => ReactNode;
}

export function LiveCall({ of: given, waits = false, children }: LiveCallProps) {
  const [own] = useState(() => given ?? theCall());
  const stands = own.store().call().state?.state ?? "before";
  const follower = waits && stands !== "before" ? noCall() : own;
  const { time } = useSyncExternalStore(follower.subscribe, follower.now);
  return (
    <LineStoreProvider value={follower.store()}>
      <Live time={time}>{children}</Live>
    </LineStoreProvider>
  );
}

function Live({ time, children }: { time: CallTime; children: (live: LiveView) => ReactNode }) {
  const store = useLineStore();
  const call = useCall();
  const { state, card } = call;
  const why = card && "why" in card ? card.why : undefined;
  const about = useLine(why?.line_id ?? "")?.record;
  // A card stands on a finished line: one that still moves has no fact to show.
  const fact = about && about.state !== "moving" ? about.facts.find(({ id }) => id === why?.fact_id) : undefined;
  const they = useTalking("them");
  const me = useTalking("me");
  const late = useCatchingUp(store, call);
  const moment = state ? MOMENTS[state.state] : "before";
  const id = store.callId();
  const whose = useWhose(id, state?.file_id ?? undefined);
  const send = useMemo(() => (id === undefined ? null : sender(id)), [id]);
  const said = useSyncExternalStore(store.subscribeLines, store.said);
  const strip = useMemo(() => ({ actions: stripActions(state, send, said), onLevel: levelOf(state, send) }), [state, send, said]);
  // Another time only when the shown one was wrong by a second: between two of them it goes on by the steady clock.
  const again = useMemo((): Again | null => {
    const from = performance.now();
    return send && { ask: (line_id, at) => void send("line.listen_again", at ? { line_id, at } : { line_id }), now: () => time.ms + (time.running ? performance.now() - from : 0) };
  }, [send, time]);
  return <AgainProvider value={again}>{children({
    moment, time, call, fact, whose, send, ...strip,
    spoken: fact && about?.lang,
    them: state?.sides.them.name ?? "",
    app: state?.app,
    captionLang: state?.sides.me.lang,
    captionsOn: state !== undefined && state.captions !== "off",
    talking: they ? "them" : me ? "me" : null,
    catchingUp: late || (moment === "live" && state?.captions === "reconnecting"),
    lineStart: (id) => store.line(id)?.record.start_ms,
  })}</AgainProvider>;
}

/** What the user has half written about one customer never waits in the field for the next one. A file that is found while the
 *  call goes on takes nothing away: before it there was no other customer. */
function useWhose(call: string | undefined, file: string | undefined): number {
  const [now, setNow] = useState({ call, file, count: 0 });
  const isOther = call !== now.call || (file !== undefined && now.file !== undefined && file !== now.file);
  if (!isOther && (file === undefined || file === now.file)) return now.count;
  const next = { call, file, count: now.count + (isOther ? 1 : 0) };
  setNow(next);
  return next.count;
}

/** The parts of a whole call come directly one after another. Only when they take longer than this does the window say that it
 *  is not complete yet. */
export const LATE_MS = 300;

function useCatchingUp(store: LineStore, call: CallView): boolean {
  const [late, setLate] = useState(false);
  // The first part brings the call's state, so it comes by here.
  useEffect(() => {
    const isWhole = () => store.askFrom() !== undefined;
    if (isWhole()) return setLate(false);
    const look = setInterval(() => {
      setLate(!isWhole());
      if (isWhole()) clearInterval(look);
    }, LATE_MS);
    return () => clearInterval(look);
  }, [store, call]);
  return late;
}

/** The middle of the window during and after a call. It is drawn again for a choice of its own, not for all that changes
 *  around it. */
export const CallLines = memo(function CallLines(props: LinesProps) {
  const lines = useMemo(() => <Lines {...props} />, [props]);
  return <Guard of={useCall()} instead={<p className="mdf-notice" role="status">{word("window.crashedOften", props.lang)}</p>}>{lines}</Guard>;
});

/** A mistake in one part of the call takes only that part away; the bars stay, and with them the way to close the window.
 *  `of`: when this changes (another card, a new call), the part is tried again. What went wrong can hold words of the call:
 *  nothing here says it, and the window's root (main.tsx) says only that something did. */
export class Guard extends Component<{ of: unknown; instead: ReactNode; children: ReactNode }, { broken: boolean }> {
  state = { broken: false };
  static getDerivedStateFromError = () => ({ broken: true });
  componentDidUpdate(before: { of: unknown }, was: { broken: boolean }) {
    if (was.broken && this.state.broken && before.of !== this.props.of) this.setState({ broken: false });
  }
  render() {
    return this.state.broken ? this.props.instead : this.props.children;
  }
}
