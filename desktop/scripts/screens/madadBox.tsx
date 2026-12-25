// The caption box of the call window (flag md_window) alone, for its pictures and for measuring that nothing jumps.
//   madadBox.html?lang=en|ar|ur&theme=dark|light&layout=split|column|focus&letters=22…44&digits=local&rows=spoken|yours
//     &me=<our user's name>
// The script (scripts/madadBox.mjs) gives it the messages of a saved call through window.box and reads the measures.
import { useState } from "react";
import ReactDOM from "react-dom/client";
import "../../src/styles.css";
import { CaptionBox, type CaptionBoxProps } from "../../src/madad/captions/CaptionBox";
import type { CallEvent } from "../../src/madad/store/events";
import { LineStoreProvider } from "../../src/madad/store/hooks";
import { browserClock, createLineStore } from "../../src/madad/store/lineStore";
import { fastCall, snapshotParts } from "../../src/madad/store/testCall";
import type { WindowLang } from "../../src/madad/words";
import { watchBox } from "./madadBoxWatch";
import "./madadBox.css";

const params = new URLSearchParams(location.search);
const pick = <T extends string>(name: string, all: readonly T[]): T => all.find((v) => v === params.get(name)) ?? all[0];
const lang = pick<WindowLang>("lang", ["en", "ar", "ur"]);
Object.assign(document.documentElement.dataset, { theme: pick("theme", ["dark", "light"]), platform: pick("platform", ["windows", "macos"]) });
document.documentElement.style.colorScheme = pick("theme", ["dark", "light"]);
Object.assign(document.documentElement, { lang, dir: lang === "en" ? "ltr" : "rtl" });

/** How long the window is busy with one paint: from its frame until React and the scrolling are done with it. */
const busy: number[] = [];
const store = createLineStore({
  clock: {
    ...browserClock,
    frame: (run) => browserClock.frame((now) => {
      const from = performance.now();
      run(now);
      // React draws in the microtask it asked for, and the page is put in its place in the next one.
      const done = (more: number) => queueMicrotask(() => (more ? done(more - 1) : void busy.push(performance.now() - from)));
      done(3);
    }),
  },
});

let give = (_: Partial<CaptionBoxProps>) => {};
function Box() {
  const rows = params.get("rows");
  const [props, set] = useState<CaptionBoxProps>({
    layout: pick("layout", ["split", "column", "focus"]), uiLang: lang, myName: params.get("me") ?? undefined, letters: Number(params.get("letters")) || undefined, digits: pick<"latin" | "local">("digits", ["latin", "local"]),
    original: rows !== "yours", translation: rows !== "spoken",
  });
  give = (next) => set((now) => ({ ...now, ...next }));
  return <CaptionBox {...props} />;
}

let stop = () => {};
const box = {
  busy,
  store,
  made: fastCall,
  props: (next: Partial<CaptionBoxProps>) => give(next),
  push: (messages: CallEvent[]) => messages.forEach((message) => store.push(message)),
  /** The window is opened in the middle of the call: everything until then comes at once, as the recording app sends it. */
  join: (messages: CallEvent[]) => {
    const { seq, at_ms, call } = messages[messages.length - 1];
    const before = createLineStore();
    messages.forEach(before.push);
    const { state, agreed = { state: "draft", items: [] }, card = null, say = null } = before.call();
    const lines = before.lists.all.ids().map((id) => before.line(id)!).filter((line) => !line.gone).map(({ record }) => record);
    snapshotParts(lines, { call: state!, agreed, card, say } as Parameters<typeof snapshotParts>[1], { seq, at_ms }).forEach((part) => store.push({ ...part, call }));
  },
  /** What is played. */
  list: [] as CallEvent[],
  /** Plays the part from `from` to `to` as fast as it was said, or `speed` times as fast. */
  play: (messages: CallEvent[], from: number, to: number, speed = 1) => new Promise<void>((resolve) => {
    let next = messages.findIndex((message) => message.at_ms > from);
    const start = performance.now();
    const step = (now: number) => {
      const until = Math.min(to, from + (now - start) * speed);
      while (next >= 0 && next < messages.length && messages[next].at_ms <= until) store.push(messages[next++]);
      if (until < to) requestAnimationFrame(step);
      else resolve();
    };
    requestAnimationFrame(step);
  }),
  watch: () => { stop = watchBox(box.seen); },
  stop: () => stop(),
  seen: { frames: [] as number[], down: [] as string[], jumps: [] as string[], off: [] as string[], hidden: [] as string[], moves: 0, words: [] as string[], across: 0, lines: 0, sizes: 0, cuts: 0 },
};
export type BoxPage = typeof box;
(window as unknown as { box: BoxPage }).box = box;

ReactDOM.createRoot(document.getElementById("root")!).render(<LineStoreProvider value={store}><main className="box-stage"><Box /></main></LineStoreProvider>);
