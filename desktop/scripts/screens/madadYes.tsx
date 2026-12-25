// "Everybody said yes" in the call window (flag md_window), for its pictures.
//   madadYes.html?show=ask|starting|failed|refused|stopped|two|read-only|live&lang=en|ar|ur&theme=dark|light&platform=macos|windows&their=en|ar|ur
// Before a call the step stands in picture 02, above what the page says about the other person; during a call its sign stands
// beside the privacy sign. A press changes the step as the core would, so the keyboard walk of the picture script goes
// through all of it.
import React, { useState } from "react";
import ReactDOM from "react-dom/client";
import "../../src/styles.css";
import { FrameView } from "../../src/madad/frame";
import { Before, BeforeStrip } from "../../src/madad/pages";
import type { WindowLang } from "../../src/madad/words";
import { startWhy, TheirYes, YesStep, type YesStepState } from "../../src/madad/yes";
import * as sample from "./madadPagesData";

const params = new URLSearchParams(location.search);
const pick = <T extends string>(name: string, all: readonly T[]): T => all.find((v) => v === params.get(name)) ?? all[0];
const lang = pick<WindowLang>("lang", ["en", "ar", "ur"]);
const show = pick("show", ["ask", "starting", "failed", "refused", "stopped", "two", "read-only", "live"] as const);
const their = pick("their", ["en", "ar", "ur"] as const);
const platform = pick("platform", ["windows", "macos"] as const);
document.documentElement.dataset.theme = pick("theme", ["dark", "light"] as const);
document.documentElement.style.colorScheme = document.documentElement.dataset.theme;
document.documentElement.dataset.platform = platform;

const NAME = { en: "James", ar: "جيمس", ur: "جیمز" }[lang];
const FIRST: YesStepState = {
  kind: show === "read-only" ? "read_only" : "recording",
  answers: show === "two" ? [{ question: "record", yes: true }, { question: "translate", yes: false }] : [{ question: show === "read-only" ? "translate" : "record_and_translate", yes: false }],
  refused: show === "refused" || show === "stopped",
  stopped: show === "stopped",
  starting: show === "starting",
  // As the core says it: in the app's language where it has the sentence, else in English.
  why: show === "failed" ? "Audio error: the microphone is used by another app" : null,
};
/** What was pressed, for the keyboard walk. */
const pressed: string[] = ((window as unknown as { __pressed: string[] }).__pressed = []);

function Board() {
  const [step, setStep] = useState(FIRST);
  const note = (what: string) => void pressed.push(what);
  const live = show === "live";
  const own = (
    <YesStep lang={lang} step={step} theirLanguage={their} onNotYet={() => note("not_yet")}
      onYes={(q) => { note(`yes:${q}`); setStep({ ...step, why: null, answers: step.answers.map((a) => (a.question === q ? { ...a, yes: true } : a)) }); }}
      onNo={() => { note("no"); setStep({ ...step, refused: true }); }}
      onAskAgain={() => { note("again"); setStep({ ...step, refused: false, stopped: false, answers: step.answers.map((a) => ({ ...a, yes: false })) }); }} />
  );
  return (
    <FrameView lang={lang} moment={live ? "live" : "before"} time={{ ms: live ? 256_000 : 0, running: false }} assistant="Madad" file={{ name: `${NAME} · Harbor Foods` }} them={NAME} app="Google Meet"
      privacy="private" layout="split" onLayout={() => {}} onAction={note} startReason={startWhy(live ? null : step, lang)} captionsOn talking={null} ownButtons={platform === "windows"} panel={() => null}
      signs={live ? <TheirYes lang={lang} kind="recording" pressed={new Date(2026, 11, 28, 16, 20)} theirLanguage={their} onNo={() => note("stop_and_delete")} /> : undefined}
      strip={live ? undefined : (as) => <BeforeStrip lang={lang} as={as} asks onPractice={() => {}} />}>
      {live ? <div data-testid="middle" /> : (size) => <Before oneColumn={size.stacked} lang={lang} assistant="Madad" data={sample.before(lang, "ready")} goal={sample.goal(lang)} onGoal={() => {}} onCheck={() => {}} onPick={() => {}} onHear={() => {}} first={own} />}
    </FrameView>
  );
}

ReactDOM.createRoot(document.getElementById("root")!).render(<React.StrictMode><Board /></React.StrictMode>);
