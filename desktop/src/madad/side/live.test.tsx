import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { callsOf, flushAsync, resetTauriMock, respond, respondAll, respondWith } from "../../test/tauri";
import { PRIVACY, type PrivacyKind } from "../frame/privacy";
import type { CallEvent, CallState, Proof } from "../store/events";
import { LineStoreProvider, useCall } from "../store/hooks";
import { createLineStore } from "../store/lineStore";
import { callState } from "../store/testCall";
import { SideOf, stopHearing, type SidePanelOf } from ".";
import { word } from "../words";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);
beforeEach(() => { resetTauriMock(); respondAll({ madad_hear_ready: { cannot: null, levels: [] }, madad_hear: null, madad_hear_stop: undefined }); });
afterEach(async () => { cleanup(); await stopHearing(); });

const FACTS = { id: "p_james", name: "James", about: "Client", counts: { calls: 7, documents: 3 }, facts: [{ id: "d1", topic: "website", about: "Website", value: "5,000 SAR", state: "Agreed 1 Dec", icon: "check", tone: "good" }], pack: undefined } as const;
const KINDS = Object.keys(PRIVACY) as PrivacyKind[];
const SAMPLES = join(dirname(fileURLToPath(import.meta.url)), "../../../../docs/madad-samples");
const sample = (name: string) => (JSON.parse(readFileSync(join(SAMPLES, `${name}.json`), "utf8")) as CallEvent).data;
const rule: Proof = { kind: "rule", rule_id: "r-1", text: "Never under 4,500 riyals" };
const said: Proof = { kind: "call", recording_id: "r_1", start_ms: 872_000, end_ms: 875_400, said_by: "them", at: "2026-12-01T15:12:00+03:00", playable: true, quote: "Five thousand is fine.", quote_lang: "en" };
const FILE = "p_james";
const spoken: Proof = { kind: "this_call", line_id: "them-1", start_ms: 3000, end_ms: 5000, said_by: "them", quote: "Four thousand.", quote_lang: "en" };
const older: Proof = { kind: "call", recording_id: "r_9", start_ms: 1000, end_ms: 2000, said_by: "them", quote: "Five thousand.", quote_lang: "en", at: "2026-12-01T15:12:00+03:00", playable: true };

/** The panel as the window has it: both pages at once, the opened proof, and a card's "Open". */
function start(given: Partial<SidePanelOf> = {}) {
  let paint = () => {};
  let [call, seq] = ["c_1", 0];
  // As in the window: one store for as long as it lives, whichever call comes.
  const store = createLineStore({ clock: { now: () => 0, later: () => {}, frame: (run) => { paint = run; } } });
  const Side = (props: Partial<SidePanelOf>) => (
    <SideOf lang="en" digits="latin" assistant="Madad" call={useCall()} them="James" live privacy="private" ask={null} {...given} {...props}>
      {({ panel, proof, open, ask, hear, again }) => (
        <>
          <div data-testid="file">{panel("file")}</div>
          <div data-testid="ask">{panel("ask")}</div>
          <div data-testid="agreed">{panel("agreed")}</div>
          <div data-testid="proof">{proof?.body}</div>
          <button type="button" onClick={() => open(rule)}>Open the rule</button>
          <button type="button" onClick={() => hear(spoken)}>Hear the card</button>
          <button type="button" onClick={() => again({ line_id: "them-6", fact_id: "them-6/f3" })}>Hear the question</button>
          <button type="button" onClick={() => hear(said)}>Hear it on the card</button>
          <button type="button" onClick={() => ask?.("From the strip?")}>Ask from the strip</button>
          <button type="button" onClick={() => ask?.("")}>Help me answer</button>
        </>
      )}
    </SideOf>
  );
  const page = (props: Partial<SidePanelOf>) => <LineStoreProvider value={store}><Side {...props} /></LineStoreProvider>;
  const view = render(page({}));
  return {
    show: (props: Partial<SidePanelOf>) => view.rerender(page(props)),
    next: (id: string) => { [call, seq] = [id, 0]; },
    say: (type: CallEvent["type"], data: unknown) => act(() => {
      seq += 1;
      store.push({ v: 1, seq, type, call, at_ms: seq * 1000, data } as CallEvent);
      paint();
    }),
  };
}
const state = (more: Partial<CallState> = {}) => ({ ...callState, file_id: FILE, ...more });
const text = (id: "file" | "ask" | "agreed" | "proof") => screen.getByTestId(id).textContent ?? "";
const press = (name: string) => fireEvent.click(screen.getByRole("button", { name }));

describe("the side panel in the real window", () => {
  it("leaves every page empty until the core has said something, so the frame's own sentence stands there", () => {
    const { say } = start();
    expect([text("file"), text("ask"), text("agreed"), text("proof")]).toEqual(["", "", "", ""]);
    say("call.state", state());
    expect(text("file")).toContain("What Madad knows from earlier calls and documents appears here.");
    expect(text("ask")).toContain("Your questions about this call and their answers appear here.");
    expect(text("agreed")).toBe("");
  });

  it("shows before the call what is known of the picked file, with this call still waiting, and opens it", async () => {
    respond("madad_open_file", undefined);
    const { say } = start({ facts: FACTS, live: false });
    const plain = () => screen.getByTestId("file").textContent!.replace(/[\u2068\u2069]/g, "");
    expect(plain()).toMatch(/This callwaiting.*Earlier calls and voice notes7.*Documents3.*What Madad knows about James.*Website.*Agreed 1 Dec5,000 SAR/);
    expect([screen.getByTestId("ask").textContent, screen.getByTestId("agreed").textContent]).toEqual(["", ""]);
    fireEvent.click(screen.getByRole("button", { name: "Open the full file" }));
    await flushAsync();
    expect(callsOf("madad_open_file")).toEqual([{ file: "p_james" }]);
    say("call.state", { ...callState, state: "live", file_id: FILE });
    expect(plain()).not.toContain("waiting");
  });

  it("shows how much of the file is read, and the deal of this call with its state", () => {
    const { say } = start();
    say("call.state", state({ pack: { state: "reading", read: 4, of: 7 } }));
    expect(text("file")).toContain("Madad has read 4 of 7 calls");
    say("agreed.changed", sample("agreed.changed-agreed"));
    for (const words of ["Website", "4,500", "Agreed"]) expect(text("file")).toContain(words);
    // How many calls, documents and rules there are nobody has said.
    expect(text("file")).not.toMatch(/Earlier calls\s*\d/);
  });

  it("puts an answer under its question, from the panel and from the strip, and one that came by itself alone", () => {
    let sent = 0;
    const ask = vi.fn((_text: string) => `k-${(sent += 1)}`);
    const { say } = start({ ask });
    say("call.state", state());
    press("Ask from the strip");
    expect(ask.mock.calls).toEqual([["From the strip?"]]);
    expect(text("ask")).toContain("From the strip?");
    say("say.text", { ...sample("say.text-answer-to-our-user"), command_id: "k-1", file_id: FILE });
    expect(document.querySelectorAll(".mdx-question")).toHaveLength(1);
    expect(document.querySelector(".mdx-question")!.textContent).toMatch(/From the strip\?.*15%/);
    say("say.text", { ...sample("say.text-answer"), file_id: FILE });
    expect(document.querySelectorAll(".mdx-question")).toHaveLength(2);
    say("say.gone", { id: "say-16", reason: "wrong" });
    expect(document.querySelector(".mdx-question")!.textContent).not.toContain("15%");
  });

  it("sends a press without words, and puts no empty question into the panel for it", () => {
    const ask = vi.fn(() => "k-1");
    const { say } = start({ ask });
    say("call.state", state());
    press("Help me answer");
    expect(ask.mock.calls).toEqual([[""]]);
    expect(document.querySelectorAll(".mdx-question")).toHaveLength(0);
  });

  it("says at once that the suggested answers of the call are used up: to a question that waits, and where the next one would be written", () => {
    const { say, show } = start({ ask: () => "k-1" });
    say("call.state", state());
    press("Ask from the strip");
    expect(text("ask")).toContain("Looking it up");
    say("call.state", state({ sentences: "off", sentences_why: "used_up" }));
    show({ ask: null });
    expect(text("ask")).toBe("You asked: From the strip?Suggested answers are used up for this call.Suggested answers are used up for this call. Captions and checks go on.");
    expect(screen.getByRole<HTMLInputElement>("textbox").disabled).toBe(true);
    // No model answers for now, and nothing was said yet: it comes back, so it is said in other words.
    say("call.state", state({ sentences: "off", sentences_why: "resting" }));
    expect(document.querySelector("form")!.textContent).toBe("Suggested answers are paused for now. The captions go on.");
    // Off for another reason: nobody is told that they are used up.
    say("call.state", state({ sentences: "off" }));
    expect(document.querySelector("form")!.textContent).toBe(word("strip.noAnswers", "en"));
    say("call.state", state({ state: "paused" }));
    expect(document.querySelector("form")!.textContent).toBe(word("window.pausedStrip", "en"));
  });

  it("answers a question from the file while answers are paused, and says of one that gets nothing that they are, never that nothing was found", () => {
    vi.useFakeTimers();
    try {
      let n = 0;
      const { say } = start({ ask: () => `k-${++n}` });
      const last = () => [...document.querySelectorAll(".mdx-question")].at(-1)!.textContent;
      say("call.state", state());
      press("Ask from the strip");
      say("call.state", state({ sentences: "off", sentences_why: "resting" }));
      expect([last(), screen.getByRole<HTMLInputElement>("textbox").disabled]).toEqual(["You asked: From the strip?Looking it up", false]);
      say("say", { item: { id: "s-1", purpose: "answer", command_id: "k-1", why: { line_id: "them-1" }, note: { lang: "en", text: "5,000 riyals" }, sources: [spoken] } });
      expect(last()).toContain("5,000 riyals");
      press("Ask from the strip");
      act(() => { vi.advanceTimersByTime(20_000); });
      expect(last()).toBe("You asked: From the strip?Suggested answers are paused for now.");
    } finally {
      vi.useRealTimers();
    }
  });

  it("asks nobody before the call and after it", () => {
    const ask = vi.fn(() => "k-1");
    const { say, show } = start({ ask });
    say("call.state", state());
    expect(screen.getByRole<HTMLInputElement>("textbox").disabled).toBe(false);
    show({ live: false });
    expect(screen.getByRole<HTMLInputElement>("textbox").disabled).toBe(true);
    press("Ask from the strip");
    expect(ask).not.toHaveBeenCalled();
  });

  it("opens what is to be heard, and plays it as soon as something can", async () => {
    respond("madad_hear_ready", { cannot: "off", levels: [] });
    const { say } = start();
    say("call.state", state());
    const tap = () => act(async () => { press("Hear it on the card"); await flushAsync(); });
    await tap();
    expect(text("proof")).toContain("Five thousand is fine.");
    expect(callsOf("madad_hear")).toEqual([]);
    respond("madad_hear_ready", { cannot: null, levels: [] });
    await tap();
    expect(callsOf("madad_hear")).toEqual([{ proof: { kind: "call", recording_id: "r_1", start_ms: 872_000, end_ms: 875_400, playable: true } }]);
  });

  it("shows no rule, and no answer that leans on one, in a window others may see", () => {
    for (const privacy of KINDS) {
      const { say } = start({ privacy });
      say("call.state", state());
      say("say.text", { ...sample("say.text-answer"), file_id: FILE, sources: [rule] });
      press("Open the rule");
      const isMine = privacy === "private";
      expect([text("proof").includes("Your rule"), text("ask").includes("15%"), text("ask").includes("Shown only in a private window")], privacy).toEqual([isMine, isMine, !isMine]);
      cleanup();
    }
  });

  it("takes the rule away as soon as the window is not private any more", () => {
    const { say, show } = start();
    say("call.state", state());
    press("Open the rule");
    expect(text("proof")).toContain("Your rule");
    show({ privacy: "visible" });
    expect(text("proof")).toBe("");
  });

  it("has nothing of this call in the next one with the same person: no question, no answer, no half a question, no open proof", () => {
    const { say, next } = start({ ask: () => "k-1" });
    say("call.state", state());
    press("Ask from the strip");
    say("say.text", { ...sample("say.text-answer"), file_id: FILE });
    press("Open the rule");
    fireEvent.change(screen.getByRole("textbox"), { target: { value: "Half a question" } });
    expect([text("ask").includes("From the strip?"), text("ask").includes("15%"), text("proof").includes("Your rule"), screen.getByRole<HTMLInputElement>("textbox").value]).toEqual([true, true, true, "Half a question"]);
    next("c_2");
    say("call.state", state());
    expect([text("ask").includes("From the strip?"), text("ask").includes("15%"), text("proof"), screen.getByRole<HTMLInputElement>("textbox").value]).toEqual([false, false, "", ""]);
  });
});

describe("the sound of a proof", () => {
  const story = readFileSync(join(SAMPLES, "../../tools/madad-pretend-call/calls/story-en.jsonl"), "utf8").split("\n").filter(Boolean).slice(1).map((line) => JSON.parse(line) as CallEvent);
  const asked = story.flatMap((one) => (one.type === "line.final" && one.data.line.id === "them-6" ? [one.data] : []))[0];
  const plays = () => callsOf("madad_hear").map(({ proof }) => proof);
  const tap = (name: string) => act(async () => { press(name); await flushAsync(); });
  const forEver = () => respondWith("madad_hear", () => new Promise(() => {}));

  it("a card's words open and play, and stop with the panel's X or the next call", async () => {
    forEver();
    const { say, next } = start();
    say("call.state", state());
    await tap("Hear the card");
    expect(plays()).toEqual([{ kind: "this_call", call: "c_1", said_by: "them", start_ms: 3000, end_ms: 5000 }]);
    expect(text("proof")).toContain("Four thousand.");
    expect(callsOf("madad_hear_stop")).toEqual([]);
    next("c_2");
    say("call.state", state());
    await act(flushAsync);
    expect([text("proof"), callsOf("madad_hear_stop").length]).toEqual(["", 1]);
  });

  it("the words of a question play without opening, and open where they cannot be heard", async () => {
    const { say } = start();
    say("call.state", state());
    await tap("Hear the question");
    expect(callsOf("madad_hear_ready")).toEqual([]);
    say("line.final", asked);
    const fact = asked.line.facts.find((one) => one.id === "them-6/f3")!;
    await tap("Hear the question");
    expect(plays()).toEqual([{ kind: "this_call", call: "c_1", said_by: "them", start_ms: fact.sound[0], end_ms: fact.sound[1] }]);
    expect(text("proof")).toBe("");
    respond("madad_hear_ready", { cannot: "headphones", levels: [] });
    await tap("Hear the question");
    expect(plays()).toHaveLength(1);
    expect(text("proof")).toContain(asked.line.shown.text);
  });

  it("an old recording is fetched as soon as a card or a sentence leans on it", async () => {
    const { say } = start();
    say("call.state", state());
    say("say.text", { ...sample("say.text-answer"), file_id: FILE, sources: [older, spoken] });
    await act(flushAsync);
    expect(callsOf("madad_hear_ready")).toEqual([{ proof: { kind: "call", recording_id: "r_9", start_ms: 1000, end_ms: 2000, playable: true } }]);
    expect(plays()).toEqual([]);
  });
});
