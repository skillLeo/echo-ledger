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
const FILE = "p_james";

/** The panel as the window has it: both pages at once, the opened proof, and a card's "Open". */
function start(given: Partial<SidePanelOf> = {}) {
  let paint = () => {};
  const [seqs, calls] = [new Map<string, number>(), new Map<string, ReturnType<typeof createLineStore>>()];
  const storeOf = (call: string) => {
    if (!calls.has(call)) calls.set(call, createLineStore({ clock: { now: () => 0, later: () => {}, frame: (run) => { paint = run; } } }));
    return calls.get(call)!;
  };
  const Side = (props: Partial<SidePanelOf>) => (
    <SideOf lang="en" digits="latin" assistant="Madad" call={useCall()} them="James" live privacy="private" ask={null} {...given} {...props}>
      {({ panel, proof, open, ask }) => (
        <>
          <div data-testid="file">{panel("file")}</div>
          <div data-testid="ask">{panel("ask")}</div>
          <div data-testid="agreed">{panel("agreed")}</div>
          <div data-testid="proof">{proof?.body}</div>
          <button type="button" onClick={() => open(rule)}>Open the rule</button>
          <button type="button" onClick={() => ask?.("From the strip?")}>Ask from the strip</button>
        </>
      )}
    </SideOf>
  );
  const page = (call: string, props: Partial<SidePanelOf>) => <LineStoreProvider value={storeOf(call)}><Side {...props} /></LineStoreProvider>;
  let now: { call: string; props: Partial<SidePanelOf> } = { call: "c_1", props: {} };
  const view = render(page(now.call, now.props));
  return {
    show: (props: Partial<SidePanelOf>, call = now.call) => { now = { call, props }; view.rerender(page(call, props)); },
    say: (type: CallEvent["type"], data: unknown) => act(() => {
      const seq = (seqs.get(now.call) ?? 0) + 1;
      seqs.set(now.call, seq);
      storeOf(now.call).push({ v: 1, seq, type, call: now.call, at_ms: seq * 1000, data } as CallEvent);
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

  it("has nothing of this call in the next one: no question, no answer, no open proof", () => {
    const { say, show } = start({ ask: () => "k-1" });
    say("call.state", state());
    press("Ask from the strip");
    say("say.text", { ...sample("say.text-answer"), file_id: FILE });
    press("Open the rule");
    show({}, "c_2");
    say("call.state", state());
    expect([text("ask").includes("From the strip?"), text("ask").includes("15%"), text("proof")]).toEqual([false, false, ""]);
  });
});
