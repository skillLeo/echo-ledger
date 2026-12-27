// The start test's look into the call window (PAGE in src-tauri/src/smoke/changes.rs), tried on the real window: it has to find the
// person's name, deal and sentence, wherever this window keeps them, and nothing of them when the call is with somebody else.
import { readFileSync } from "node:fs";
import { act, render } from "@testing-library/react";
import { expect, it, vi } from "vitest";
import { Channel, flushAsync, resetTauriMock, respondAll } from "../../test/tauri";
import { fastCall } from "../store/testCall";
import { CallFrame } from "./index";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const [MARKS, THINGS] = [["Qaafone", "Qaaftwo", "Qaafother"], ["Test", "deal", "sentence"]];
const PAGE = readFileSync("src-tauri/src/smoke/changes.rs", "utf8").match(/const PAGE: &str = r#"(.*?)"#;/s)![1];
const look = () => JSON.parse(new Function(`return ${PAGE.replaceAll("MARKS", JSON.stringify(MARKS)).replace("THINGS", JSON.stringify(THINGS))}`)()) as { marks: number[]; reads: string[][] };

// The page has one call for as long as it lives, so both widths are one test.
it("finds the name, the deal and the sentence of the person the call is with, and of nobody else", async () => {
  // jsdom draws nothing: every text counts as one that can be read.
  Object.defineProperty(document.body, "innerText", { configurable: true, get: () => document.body.textContent });
  resetTauriMock();
  respondAll({ madad_follow: undefined, call_facts: null });
  const [first] = fastCall({ minutes: 1, facts: true });
  if (first.type !== "call.state") throw new Error("a call says first how it stands");
  let seq = 0;
  const say = (type: string, data: unknown) => ({ ...first, seq: ++seq, type, data });
  const hear = (...messages: unknown[]) => act(async () => { messages.forEach((message) => Channel.instances[0].onmessage(message)); await new Promise((done) => setTimeout(done, 200)); });
  const looks = async () => { act(() => void look()); act(() => void look()); await act(flushAsync); return look(); };
  const state = (k: number) => say("call.state", { ...first.data, file_id: `smoke-${k}`, sides: { ...first.data.sides, them: { lang: "en", name: `${MARKS[k]} Test` } } });
  const deal = (k: number) => { const name = `${MARKS[k]} deal`; return say("agreed.changed", { state: "draft", file_id: `smoke-${k}`, items: [{ id: `ag-${MARKS[k]}`, version: 0, topic: { id: `t-${MARKS[k]}`, names: { en: name, ar: name, ur: name } } }] }); };
  const sentence = (k: number) => say("say.text", { id: `say-${MARKS[k]}-1`, purpose: "reply", lang: "en", text: `${MARKS[k]} sentence`, file_id: `smoke-${k}`, why: { line_id: "them-1" } });

  for (const width of [976, 1440]) {
    vi.stubGlobal("innerWidth", width);
    const page = render(<CallFrame onClose={() => {}} onEnlarge={() => {}} />);
    await flushAsync();
    await hear(state(0), deal(0), sentence(0));
    const one = await looks();
    expect([width, ...one.reads]).toEqual([width, THINGS, [], []]);
    await hear(say("say.gone", { id: `say-${MARKS[0]}-1`, reason: "file_changed" }), say("agreed.changed", { state: "none", items: [] }), state(1), deal(1), sentence(1));
    const two = await looks();
    expect([width, ...two.reads]).toEqual([width, [], THINGS, []]);
    expect(two.marks[0]).toBe(0);
    page.unmount();
  }
  vi.unstubAllGlobals();
});
