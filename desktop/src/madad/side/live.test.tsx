import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { describe, expect, it, vi } from "vitest";
import { PRIVACY, type PrivacyKind } from "../frame/privacy";
import type { CallEvent, CallState, Proof } from "../store/events";
import { LineStoreProvider, useCall } from "../store/hooks";
import { createLineStore } from "../store/lineStore";
import { callState } from "../store/testCall";
import { SideOf, type SidePanelOf } from ".";

const KINDS = Object.keys(PRIVACY) as PrivacyKind[];
const SAMPLES = join(dirname(fileURLToPath(import.meta.url)), "../../../../docs/madad-samples");
const sample = (name: string) => (JSON.parse(readFileSync(join(SAMPLES, `${name}.json`), "utf8")) as CallEvent).data;
const rule: Proof = { kind: "rule", rule_id: "r-1", text: "Never under 4,500 riyals" };
const said: Proof = { kind: "call", recording_id: "r_1", start_ms: 872_000, end_ms: 875_400, said_by: "them", at: "2026-12-01T15:12:00+03:00", playable: true, quote: "Five thousand is fine.", quote_lang: "en" };
const FILE = "p_james";

/** The panel as the window has it: both pages at once, the opened proof, and a card's "Open". */
function start(given: Partial<SidePanelOf> = {}) {
  let paint = () => {};
  let [call, seq] = ["c_1", 0];
  // As in the window: one store for as long as it lives, whichever call comes.
  const store = createLineStore({ clock: { now: () => 0, later: () => {}, frame: (run) => { paint = run; } } });
  const Side = (props: Partial<SidePanelOf>) => (
    <SideOf lang="en" digits="latin" assistant="Madad" call={useCall()} them="James" live privacy="private" ask={null} {...given} {...props}>
      {({ panel, proof, open, hear, ask }) => (
        <>
          <div data-testid="file">{panel("file")}</div>
          <div data-testid="ask">{panel("ask")}</div>
          <div data-testid="agreed">{panel("agreed")}</div>
          <div data-testid="proof">{proof?.body}</div>
          <button type="button" onClick={() => open(rule)}>Open the rule</button>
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

  it("opens what is to be heard, and plays it as soon as something can", () => {
    const hear = vi.fn();
    const { say, show } = start();
    say("call.state", state());
    press("Hear it on the card");
    expect(text("proof")).toContain("Five thousand is fine.");
    show({ hear });
    press("Hear it on the card");
    expect(hear.mock.calls).toEqual([[said]]);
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
