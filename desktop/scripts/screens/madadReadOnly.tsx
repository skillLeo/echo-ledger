// "Read only, keep nothing" in the call window (flag gt_read_only), for its pictures.
//   madadReadOnly.html?show=choose|live|paused&keep=recording|nothing&says=<reason>&asks=1&untranslated=1&lang=en|ar|ur&theme=dark|light&platform=macos|windows&their=en|ar|ur
// Before a call the choice stands above the step "Everybody said yes" and changes what that step asks; during a call its words stand
// in the strip's place. A press changes the page as the core would, so the keyboard walk of the picture script goes through it.
import React, { useState } from "react";
import ReactDOM from "react-dom/client";
import "../../src/styles.css";
import { CaptionLine, type PaintedLine } from "../../src/madad/CaptionLine";
import { FrameView, SideHead } from "../../src/madad/frame";
import { Before, BeforeStrip } from "../../src/madad/pages";
import { KeepChoice, ReadOnlyStrip, ReadOnlyWaits, type Keep, type ReadOnlySays } from "../../src/madad/readonly";
import type { WindowLang } from "../../src/madad/words";
import { startWhy, TheirYes, YesStep, type YesStepState } from "../../src/madad/yes";
import * as sample from "./madadPagesData";
import "./madadFrame.css";

const params = new URLSearchParams(location.search);
const pick = <T extends string>(name: string, all: readonly T[]): T => all.find((v) => v === params.get(name)) ?? all[0];
const lang = pick<WindowLang>("lang", ["en", "ar", "ur"]);
const show = pick("show", ["choose", "live", "paused"] as const);
const their = pick("their", ["en", "ar", "ur"] as const);
const platform = pick("platform", ["windows", "macos"] as const);
document.documentElement.dataset.theme = pick("theme", ["dark", "light"] as const);
document.documentElement.style.colorScheme = document.documentElement.dataset.theme;
document.documentElement.dataset.platform = platform;

const NAME = { en: "James", ar: "جيمس", ur: "جیمز" }[lang];
const LINES: Record<WindowLang, [me: string, them: string]> = {
  en: ["Fifty percent first is fine.", "I can pay 50% first, the rest on delivery."],
  ar: ["خمسون بالمئة أولًا مناسب.", "أستطيع دفع 50% أولًا، والباقي عند التسليم."],
  ur: ["پہلے پچاس فیصد ٹھیک ہے۔", "میں پہلے 50% دے سکتا ہوں، باقی کام ملنے پر۔"],
};
const line = (side: "me" | "them"): PaintedLine => ({ side, uiLang: lang, big: { lang, segments: [{ text: LINES[lang][side === "me" ? 0 : 1] }] } });
const asks = (keep: Keep): YesStepState => ({ kind: keep === "nothing" ? "read_only" : "recording", answers: [{ question: keep === "nothing" ? "translate" : "record_and_translate", yes: false }], refused: false });
/** What was pressed, for the keyboard walk. */
const pressed: string[] = ((window as unknown as { __pressed: string[] }).__pressed = []);

/** The two sides' boxes; in the side view one under the other, as the real ones stand there. */
function Lines({ one }: { one: boolean }) {
  return (
    <div className={one ? "plain-middle plain-middle--one" : "plain-middle"} data-testid="middle" data-two={one ? undefined : true}>
      {(["me", "them"] as const).map((side) => (
        <div key={side} className="plain-side">
          <SideHead lang={lang} side={side} name={side === "me" ? sample.before(lang, "ready").me.initial : NAME} speaks={side === "me" ? lang : their} talking={false} />
          <div className="plain-lines"><div className={`mdw-lines${side === "me" ? " mdw-lines--me" : ""}`}><CaptionLine line={line(side)} /></div></div>
        </div>
      ))}
    </div>
  );
}

function Board() {
  const [keep, setKeep] = useState<Keep>(() => pick<Keep>("keep", ["nothing", "recording"]));
  const [step, setStep] = useState(() => asks(keep));
  const [asking, setAsking] = useState(params.get("asks") === "1");
  const note = (what: string) => void pressed.push(what);
  const inCall = show !== "choose";
  const first = (
    <KeepChoice lang={lang} keep={keep} says={params.get("says") as ReadOnlySays | null} onKeep={(next) => { note(next); setKeep(next); setStep(asks(next)); }} onStop={() => note("stop")}>
      <YesStep lang={lang} step={step} theirLanguage={their} onNotYet={() => note("not_yet")} onYes={(q) => note(`yes:${q}`)} onNo={() => { note("no"); setStep({ ...step, refused: true }); }} onAskAgain={() => setStep(asks(keep))} />
    </KeepChoice>
  );
  return (
    <FrameView lang={lang} moment={show === "choose" ? "before" : show} time={{ ms: inCall ? 256_000 : 0, running: false }} assistant="Madad" file={{ name: `${NAME} · Harbor Foods` }} them={NAME} app="Google Meet"
      privacy="private" layout="split" onLayout={() => {}} onAction={note} keepsNothing={keep === "nothing"} startReason={startWhy(inCall ? null : step, lang)} captionsOn talking={null} ownButtons={platform === "windows"} panel={() => null}
      signs={inCall ? <TheirYes lang={lang} kind="read_only" pressed={new Date(2026, 11, 28, 16, 20)} theirLanguage={their} onNo={() => note("stop")} /> : undefined}
      strip={(as) => (inCall ? <ReadOnlyStrip lang={lang} as={as} asks={asking} untranslated={params.get("untranslated") === "1"} onGoOn={() => { note("go_on"); setAsking(false); }} onRecord={() => note("record")} /> : keep === "nothing" ? <ReadOnlyWaits lang={lang} as={as} /> : <BeforeStrip lang={lang} as={as} onPractice={() => {}} />)}>
      {(size) => inCall ? <Lines one={size.side !== null} /> : <Before keepsNothing={keep === "nothing"} oneColumn={size.stacked} lang={lang} assistant="Madad" data={sample.before(lang, "ready")} goal={sample.goal(lang)} onGoal={() => {}} onCheck={() => {}} onPick={() => {}} onHear={() => {}} first={first} />}
    </FrameView>
  );
}

ReactDOM.createRoot(document.getElementById("root")!).render(<React.StrictMode><Board /></React.StrictMode>);
