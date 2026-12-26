import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { afterEach, describe, expect, it, vi } from "vitest";
import type { CallState, CheckCard, Command, CommandData, Say } from "../store/events";
import { callState } from "../store/testCall";
import { NO_ACTIONS, type StripActions } from "./actions";
import { levelOf, sender, stripActions, type Send } from "./live";

const SCHEMA = JSON.parse(readFileSync(join(dirname(fileURLToPath(import.meta.url)), "../../../../docs/madad-contract.schema.json"), "utf8")).$defs.command;
/** What the contract says a command carries. */
function carries(command: string) {
  const rule = SCHEMA.allOf.find(({ if: { properties } }: { if: { properties: { command: { const?: string; enum?: string[] } } } }) => properties.command.const === command || properties.command.enum?.includes(command));
  const data = rule?.then.properties.data ?? {};
  return { must: (data.required ?? []) as string[], may: Object.keys(data.properties ?? {}) };
}

const live = (change: Partial<CallState> = {}): CallState => ({ ...callState, state: "live", checks: "on", ...change });
const card = { id: "card-3", check: 4, why: { line_id: "them-7", fact_id: "them-7/f3" } } as CheckCard;
const say = { id: "say-3", purpose: "reply", why: { line_id: "them-7" } } as Say;
/** Every button pressed once, as far as it can be. */
const press = (actions: StripActions) => {
  actions.onNotImportant?.(card);
  actions.onWrong?.(card);
  actions.onPick?.(card.why, 1);
  actions.onDay?.(card, "2027-01-14");
  actions.onAnother?.(say);
  actions.onAsk?.("When can they start?");
  actions.onMissed?.();
};
const can = (actions: StripActions) => (Object.keys(actions) as (keyof StripActions)[]).filter((name) => actions[name] !== null).sort();

afterEach(() => vi.unstubAllGlobals());

describe("a press", () => {
  it("is one command of the contract, for its own call, and gives back the number an answer names", () => {
    const told: Command[] = [];
    const send = sender("c_7f3k", async (command) => void told.push(command));
    press(stripActions(live(), send, true));
    levelOf(live(), send)!("every_line");
    expect(told.map(({ command, data }) => [command, data])).toEqual([
      ["card.not_important", { card_id: "card-3" }],
      ["card.wrong", { card_id: "card-3" }],
      ["fact.pick", { line_id: "them-7", fact_id: "them-7/f3", reading: 1 }],
      ["card.day", { card_id: "card-3", date: "2027-01-14" }],
      ["say.another", { id: "say-3" }],
      ["say.ask", { text: "When can they start?" }],
      ["say.missed", {}],
      ["level.set", { level: "every_line" }],
    ] satisfies { [C in keyof CommandData]: [C, CommandData[C]] }[keyof CommandData][]);
    for (const { v, command, call, data } of told) {
      const { must, may } = carries(command);
      expect([v, call, SCHEMA.properties.command.enum.includes(command)], command).toEqual([1, "c_7f3k", true]);
      expect([must.filter((name) => !(name in data)), Object.keys(data).filter((name) => !may.includes(name))], command).toEqual([[], []]);
    }
    const id = send("say.ask", { text: "And the price?" });
    expect(told[told.length - 1].command_id).toBe(id);
  });

  it("never has the number of another one, also not of another window of the same call", () => {
    const ids = [1, 2].flatMap(() => { const send = sender("c_1", async () => {}); return Array.from({ length: 500 }, () => send("say.missed", {})); });
    expect(new Set(ids).size).toBe(1000);
  });

  it("that does not arrive is silent: nothing says what the user asked", async () => {
    const said = (["error", "warn", "log"] as const).map((how) => vi.spyOn(console, how).mockImplementation(() => undefined));
    const lost = vi.fn();
    process.on("unhandledRejection", lost);
    stripActions(live(), sender("c_1", (command) => Promise.reject(new Error(JSON.stringify(command)))), true).onAsk!("Marker words of the call");
    await new Promise((done) => setTimeout(done, 20));
    process.off("unhandledRejection", lost);
    expect(lost).not.toHaveBeenCalled();
    for (const one of said) { expect(one).not.toHaveBeenCalled(); one.mockRestore(); }
  });

  it("without words asks for any good answer, and a question about no fact has no reading to pick", () => {
    const send = vi.fn(() => "k-1");
    const actions = stripActions(live(), send as unknown as Send, true);
    actions.onPick!({ line_id: "them-7" }, 0);
    expect(send).not.toHaveBeenCalled();
    actions.onAsk!("");
    expect(send.mock.calls).toEqual([["say.ask", { text: "" }]]);
  });
});

describe("what can be done", () => {
  const send = (() => "k-1") as unknown as Send;
  const OWN = ["onCopy", "onNotImportant", "onPick", "onWrong"];
  const ALL = [...OWN, "onAnother", "onAsk", "onDay", "onMissed"].sort();

  it("is what the core or the relay can answer now; a sound and an opened proof are never commands", () => {
    const table: [CallState["state"], CallState["checks"], string[], level: boolean][] = [
      ["before", "on", ALL, true], ["live", "on", ALL, true], ["paused", "on", ALL, true],
      ["live", "paused", OWN, true], ["live", "off", OWN, true], ["paused", "off", OWN, true],
      ["after", "on", OWN, false], ["after", "off", OWN, false], ["ended", "on", ["onCopy"], false], ["ended", "off", ["onCopy"], false],
    ];
    for (const [state, checks, want, level] of table) {
      expect(can(stripActions(live({ state, checks }), send, true)), `${state}, checks ${checks}`).toEqual(want);
      expect(levelOf(live({ state, checks }), send) !== null, `level, ${state}`).toBe(level);
    }
    // Nobody can write a sentence: the card and its week are still there.
    expect(can(stripActions(live({ sentences: "off" }), send, true))).toEqual([...OWN, "onDay"].sort());
    // No model answers for now: what was missed is chosen by code, and so is the answer to a question in words. Both need a line that was said.
    const resting = live({ sentences: "off", sentences_why: "resting" });
    expect([can(stripActions(resting, send, true)), can(stripActions(resting, send, false))]).toEqual([[...OWN, "onAsk", "onDay", "onMissed"].sort(), [...OWN, "onDay"].sort()]);
    const asked = vi.fn(() => "k-1");
    const { onAsk } = stripActions(resting, asked, true);
    onAsk!("");
    onAsk!("What did we agree?");
    expect(asked.mock.calls).toEqual([["say.ask", { text: "What did we agree?" }]]);
    expect(can(stripActions(live({ sentences: "on" }), send, true))).toEqual(ALL);
    // Nothing settled yet: there is nothing to ask about.
    expect(can(stripActions(live(), send, false))).toEqual([...OWN, "onAnother", "onDay"].sort());
    expect([can(stripActions(undefined, send, true)), can(stripActions(live(), null, true)), levelOf(undefined, send), levelOf(live(), null)]).toEqual([["onCopy"], ["onCopy"], null, null]);
    expect(Object.keys(stripActions(live(), send, true)).sort()).toEqual(Object.keys(NO_ACTIONS).sort());
  });

  it("copies the sentence, and a clipboard that refuses or is not there breaks nothing", async () => {
    const writeText = vi.fn(() => Promise.reject(new Error("refused")));
    vi.stubGlobal("navigator", { clipboard: { writeText } });
    stripActions(live(), send, true).onCopy!("Shall we keep fifty percent?");
    await Promise.resolve();
    expect(writeText.mock.calls).toEqual([["Shall we keep fifty percent?"]]);
    vi.stubGlobal("navigator", {});
    expect(() => stripActions(live(), send, true).onCopy!("x")).not.toThrow();
  });
});
