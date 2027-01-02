// The step against the core's own answers: what it draws of them, what each press asks for, and that a yes is never drawn before
// the core has it.
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import type { CallYes } from "../../lib/ipc";
import { callsOf, Channel, emitEvent, flushAsync, resetTauriMock, respondAll, respondWith } from "../../test/tauri";
import { CallFrame } from "../frame";
import { fastCall } from "../store/testCall";
import { word } from "../words";
import { LiveTheirYes, LiveYesStep, useYes } from "./index";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const NOTHING: CallYes = { step: null, given: null };
const ASKS: CallYes = { step: { kind: "recording", answers: [{ question: "record_and_translate", yes: false }], refused: false, stopped: false, starting: false, why: null }, given: null };
const RUNS: CallYes = { step: null, given: { kind: "recording", pressedAt: new Date(2026, 11, 28, 16, 20).getTime() } };

const notYet = vi.fn();
function Window() {
  const yes = useYes();
  return <><LiveYesStep lang="en" yes={yes} onNotYet={notYet} /><LiveTheirYes lang="en" yes={yes} /></>;
}
let core: CallYes;
const draw = async (now: CallYes) => { core = now; await act(async () => { render(<Window />); }); };
const press = (name: string) => fireEvent.click(screen.getByRole("button", { name }));
const pressed = () => callsOf("call_yes").map(({ press }) => press).filter((one) => one !== null);

beforeEach(() => {
  resetTauriMock();
  notYet.mockClear();
  respondWith("call_yes", () => core);
});
afterEach(cleanup);

describe("the step in the real window", () => {
  it("draws nothing while no start waits, and the step as soon as one does", async () => {
    await draw(NOTHING);
    expect(screen.queryByRole("button")).toBeNull();
    await emitEvent("call:yes", ASKS);
    expect(screen.getByRole("heading", { name: "Nothing is recorded yet" })).not.toBeNull();
  });

  it("tells the core each press and shows no yes before the core has one", async () => {
    await draw(ASKS);
    press("Everybody said yes");
    press("Someone said no");
    press("Not yet");
    expect(pressed()).toEqual([{ yes: "record_and_translate" }, "no"]);
    expect(notYet).toHaveBeenCalledOnce();
    expect(screen.queryByRole("button", { name: "Everybody said yes: what you pressed" })).toBeNull();
    expect(screen.getByRole("heading", { name: "Nothing is recorded yet" })).not.toBeNull();
  });

  it("says why the start after the yes did not begin, and one press tries again", async () => {
    await draw({ ...ASKS, step: { ...ASKS.step!, answers: [{ question: "record_and_translate", yes: true }], why: "Audio error: no microphone" } });
    expect(screen.getByRole("alert").textContent).toBe("It did not start. Press once more to try again.Audio error: no microphone");
    press("Everybody said yes");
    expect(pressed()).toEqual([{ yes: "record_and_translate" }]);
  });

  it("while the call is being started only a no counts, and the step says that it starts", async () => {
    await draw({ ...ASKS, step: { ...ASKS.step!, starting: true } });
    expect(screen.getAllByRole("status")[0].textContent).toBe("Nothing is recorded yetIt starts in a moment. Nothing is heard yet.");
    press("Everybody said yes");
    press("Not yet");
    expect(notYet).not.toHaveBeenCalled();
    for (const name of ["Everybody said yes", "Not yet"]) {
      const why = screen.getByRole("button", { name }).getAttribute("aria-describedby");
      expect(document.getElementById(why!)?.textContent, name).toBe("It starts in a moment. Nothing is heard yet.");
    }
    press("Someone said no");
    expect(pressed()).toEqual(["no"]);
  });

  it("after a no in the call never says that nothing was heard", async () => {
    await draw(RUNS);
    await emitEvent("call:yes", { ...ASKS, step: { ...ASKS.step!, refused: true, stopped: true, starting: true } });
    expect(screen.getByRole("heading").textContent).toBe("This call is not recorded");
    expect(screen.queryByRole("button"), "nothing can be asked before the recording is gone").toBeNull();
    await emitEvent("call:yes", { ...ASKS, step: { ...ASKS.step!, refused: true, stopped: true } });
    expect(screen.getByRole("status").textContent).toContain("What was recorded of this call is deleted.");
    expect(document.body.textContent).not.toContain("Nothing was heard");
    press("Ask again");
    expect(pressed()).toEqual(["again"]);
  });

  it("an answer that was on its way does not take back what the core told since", async () => {
    let answer: (now: CallYes) => void = () => undefined;
    respondWith("call_yes", () => new Promise<CallYes>((done) => { answer = done; }));
    await act(async () => { render(<Window />); });
    await emitEvent("call:yes", RUNS);
    await act(async () => { answer(ASKS); });
    expect(screen.queryByRole("heading", { name: "Nothing is recorded yet" })).toBeNull();
  });
});

describe("in the frame of the call window", () => {
  const button = (name: string) => screen.getByRole("button", { name });

  // One test: the page follows its call once for as long as it lives.
  it("stands before a call and after the one before it, holds Start back with its reason, and gives way to the call", async () => {
    respondAll({ madad_follow: undefined, call_facts: null });
    core = ASKS;
    const onClose = vi.fn();
    render(<CallFrame onClose={onClose} onEnlarge={() => {}} />);
    await flushAsync();
    expect(screen.getByRole("heading", { name: "Nothing is recorded yet" })).not.toBeNull();
    expect(document.getElementById(button("Start").getAttribute("aria-describedby")!)!.textContent).toBe(word("yes.startWhy", "en"));
    fireEvent.click(button("Not yet"));
    expect(onClose).toHaveBeenCalledOnce();
    expect(pressed()).toEqual([]);

    // The call runs: no step any more, and the sign beside the privacy sign.
    const call = fastCall({ minutes: 1, facts: true }).map((one) => (one.type === "call.state"
      ? { ...one, data: { ...one.data, sides: { ...one.data.sides, them: { lang: "ar", name: "James" } } } } : one));
    const hear = (messages: readonly unknown[]) => act(async () => {
      messages.forEach((message) => Channel.instances[0].onmessage(message));
      await new Promise((done) => setTimeout(done, 200));
    });
    await emitEvent("call:yes", RUNS);
    await hear(call.slice(0, 40));
    expect(screen.queryByRole("heading", { name: "Nothing is recorded yet" })).toBeNull();
    expect(button("They said yes").getAttribute("aria-expanded")).toBe("false");
    expect(document.querySelectorAll(".mdw-line").length).toBeGreaterThan(0);

    // It is over and its lines stay. The next call waits: its step stands there, and nothing of the call before beside it.
    await emitEvent("call:yes", NOTHING);
    await hear([call.at(-1)]);
    expect(document.querySelectorAll(".mdw-line").length).toBeGreaterThan(0);
    expect(document.body.textContent).toContain("James");
    await emitEvent("call:yes", ASKS);
    await hear([]);
    expect(screen.getByRole("heading", { name: "Nothing is recorded yet" })).not.toBeNull();
    // Nowhere in the window: not in the bar, the page or the side panel.
    expect(document.querySelectorAll(".mdw-line")).toHaveLength(0);
    expect(document.body.innerHTML).not.toContain("James");
    // It comes back as it was when nothing waits any more.
    await emitEvent("call:yes", NOTHING);
    await hear([]);
    expect(document.body.textContent).toContain("James");
  });
});
