// The call window's own parts put together, so that a whole call can be played through them: the frame, the caption box and
// the strip draw from one line store, and a reader (reader.ts) follows the test's server (callServer.mjs). Nothing here adds a
// word to the call.
//   page.html?source=<address>&lang=en|ar|ur&theme=dark|light&platform=macos|windows&layout=split|column|focus&letters=22…44&again=1
// The tests (tests.mjs) read it through window.madad.
import { StrictMode, useState, useSyncExternalStore } from "react";
import { createRoot } from "react-dom/client";
import "../../src/styles.css";
import { AdjustPanel, DragLine, NORMAL, StripChoices, type CallChoices } from "../../src/madad/adjust";
import { asChoices, changed } from "../../src/madad/adjust/choices";
import { AgainProvider } from "../../src/madad/again";
import { CaptionBox } from "../../src/madad/captions/CaptionBox";
import { FrameView, SideHead, type Layout, type Moment } from "../../src/madad/frame";
import type { CallState, Fact } from "../../src/madad/store/events";
import { LineStoreProvider, useCall, useLineStore, useTalking } from "../../src/madad/store/hooks";
import { browserClock } from "../../src/madad/store/lineStore";
// The styles of the strip's buttons come with the pages before and after a call, which the window has too.
import "../../src/madad/pages/pages.css";
import { CallStrip, NO_ACTIONS, stripOpen } from "../../src/madad/strip";
import { word, type WindowLang } from "../../src/madad/words";
import { watchBox } from "../screens/madadBoxWatch";
import { drawnLines, problemsNow } from "./look";
import { reader } from "./reader";

const params = new URLSearchParams(location.search);
const pick = <T extends string>(name: string, all: readonly T[]): T => all.find((v) => v === params.get(name)) ?? all[0];
const lang = pick<WindowLang>("lang", ["en", "ar", "ur"]);
const theme = pick("theme", ["dark", "light"] as const);
const platform = pick("platform", ["windows", "macos"] as const);
Object.assign(document.documentElement.dataset, { theme, platform });
document.documentElement.style.colorScheme = theme;

/** How long the page is busy with each paint: from its frame until React and the scrolling are done with it. */
const busy: number[] = [];
/** Everything over 50 ms, with the recording's time. Chromium tells every such task; elsewhere it is the page's own work, all but the drawing itself. */
const freezes: { ms: number; at: string }[] = [];
const tellsLongTasks = typeof PerformanceObserver !== "undefined" && !!PerformanceObserver.supportedEntryTypes?.includes("longtask");
const isBusy = (ms: number) => {
  busy.push(ms);
  if (!tellsLongTasks && ms > 50) freezes.push({ ms, at: madad.when() });
};
/** `again=1`: every line can be asked for again, and a name added from it. In the app the first are the lines of the last 80 seconds. */
const AGAIN = params.get("again") === "1" ? { ask: () => {}, right: () => {}, now: () => 0, older: true, add: { to: "p_1", name: (name: string) => Promise.resolve({ name, in_call: true }) } } : null;
const follower = reader.open(params.get("source")!, {
  ...browserClock,
  frame: (run) => browserClock.frame((now) => {
    const from = performance.now();
    run(now);
    // React draws in the microtask it asked for, and the lines are put in their places in the next one.
    const done = (more: number) => queueMicrotask(() => (more ? done(more - 1) : isBusy(performance.now() - from)));
    done(3);
  }),
});

const MOMENTS: Record<CallState["state"], Moment> = { before: "before", live: "live", paused: "paused", after: "after", ended: "after" };
/** p_adam: Adam. */
const nameOf = (file_id = "") => file_id.replace(/^p_/, "").replace(/^./, (letter) => letter.toUpperCase());
const nothing = () => {};

function CallWindow() {
  const { time } = useSyncExternalStore(follower.subscribe, follower.now);
  const store = useLineStore();
  const call = useCall();
  const { state, card } = call;
  const [choices, setChoices] = useState(() => asChoices({ ...NORMAL, layout: pick<Layout>("layout", ["split", "column", "focus"]), letters: Number(params.get("letters")) || null }));
  const change = (next: Partial<CallChoices>) => setChoices((now) => changed(now, next));
  const them = state?.sides.them.name ?? word("before.they", lang);
  const facts = store.line(card?.why?.line_id ?? "")?.record.facts as Fact[] | undefined;
  return (
    <FrameView lang={lang} moment={state ? MOMENTS[state.state] : "before"} time={time} assistant="Madad" file={state?.file_id ? { name: nameOf(state.file_id) } : null} them={them} app={state?.app}
      privacy="private" layout={choices.layout} onLayout={(layout) => change({ layout })} onAction={nothing} captionsOn ownButtons={platform === "windows"}
      stripHead={<StripChoices lang={lang} level={state?.level ?? "needed"} onLevel={nothing} choices={choices} onChange={change} />}
      stripOpen={stripOpen(call, choices)}
      strip={(as) => <CallStrip lang={lang} as={as} call={call} fact={facts?.find((fact) => fact.id === card?.why?.fact_id)} lineStart={(id) => store.line(id)?.record.start_ms} choices={choices} privacy="private" actions={NO_ACTIONS} />}
      panel={() => null} panelShown={choices.panel}
      adjust={(as) => <AdjustPanel {...as} lang={lang} captionLang={state?.sides.me.lang ?? lang} choices={choices} onChange={change} onSideView={null} hidden={null} onTop={null} />}>
      {(size) => (
        <div className="middle">
          <CaptionBox layout={size.stacked && choices.layout === "split" ? "column" : choices.layout} uiLang={lang} letters={choices.letters} digits={choices.digits} original={choices.original} translation={choices.translation} split={choices.split}
            divider={<DragLine label={word("adjust.line", lang)} split={choices.split} onMove={(split) => change({ split })} onLetGo={nothing} />}
            heads={{ me: <Head side="me" name="" speaks={state?.sides.me.lang ?? lang} />, them: <Head side="them" name={them} speaks={state?.sides.them.lang ?? lang} /> }} />
        </div>
      )}
    </FrameView>
  );
}

const Head = ({ side, name, speaks }: { side: "me" | "them"; name: string; speaks: string }) => <SideHead lang={lang} side={side} name={name} speaks={speaks} talking={useTalking(side)} />;

function Page() {
  useSyncExternalStore(follower.subscribe, follower.now);
  return <LineStoreProvider value={follower.store()}><AgainProvider value={AGAIN}><CallWindow /></AgainProvider></LineStoreProvider>;
}

// With everything in them: messages, React, layout.
if (tellsLongTasks) new PerformanceObserver((list) => list.getEntries().forEach(({ duration }) => duration > 50 && freezes.push({ ms: duration, at: madad.when() }))).observe({ entryTypes: ["longtask"] });

let stopWatching = nothing;
/** How often each one was seen, and the recording's time at the first. */
const problems = new Map<string, { times: number; at: string }>();
const madad = {
  reader: reader.name,
  busy,
  freezes,
  problems,
  /** What the page knows: compared with a reader who was there all the time. */
  knows() {
    const store = follower.store();
    const { state, agreed, card, say } = store.call();
    return {
      status: follower.now().status, last: store.last(), skipped: store.skipped(), state, agreed, card, say,
      lists: (["me", "them"] as const).map((name) => store.lists[name].ids().filter((id) => !store.line(id)?.gone)),
      lines: store.lists.all.ids().flatMap((id) => { const line = store.line(id); return !line || line.gone ? [] : [{ id, rev: line.record.rev, text: line.record.shown.text, marks: line.marks }]; }),
    };
  },
  last: () => follower.store().last(),
  status: () => follower.now().status,
  drawn: drawnLines,
  /** Every word of the strip, as somebody reads it. */
  strip: () => (document.querySelector(".mdf-strip") as HTMLElement | null)?.innerText.replace(/\s+/g, " ").trim() ?? "",
  clock: () => document.querySelector(".mdf-time")?.textContent ?? "",
  /** The recording's time; before and after the call the window shows none. */
  when: (): string => madad.clock() || (follower.store().call().state?.state ?? "before"),
  seen: { frames: [] as number[], down: [] as string[], jumps: [] as string[], off: [] as string[], moves: 0, words: [] as string[], across: 0, lines: 0, hidden: [] as string[], cuts: 0, sizes: 0 },
  /** What is wrong with the page at this moment. */
  wrong: () => problemsNow(lang),
  /** Looks at every frame for lines and words that jump. */
  watch: () => { stopWatching = watchBox(madad.seen); },
  /** Looks five times a second whether something is cut off, hidden or lies on something else. */
  look() {
    const timer = setInterval(() => problemsNow(lang).forEach((problem) => {
      const { times, at } = problems.get(problem) ?? { times: 0, at: madad.when() };
      problems.set(problem, { times: times + 1, at });
    }), 200);
    stopWatching = () => clearInterval(timer);
  },
  stop: () => stopWatching(),
};
export type WindowPage = typeof madad;
Object.assign(window, { madad });

createRoot(document.getElementById("root")!).render(<StrictMode><Page /></StrictMode>);
