import { act, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { callsOf, fail, resetTauriMock, respondAll, respondWith } from "../../test/tauri";
import { word } from "../words";
import type { Moment } from "./FrameView";
import { MARKED_MS, RECORDER, RecorderOf, SETTLES_MS } from "./Recorder";
import type { VoicesOff } from "./SwitchedOff";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const COMMANDS = { start: "start_recording", pause: "pause_recording", resume: "resume_recording", stop: "stop_recording", mark: "mark_moment", captions: "madad_captions" } as const;
const BOTH_ON: VoicesOff = { me: false, them: false };
const REFUSED = "The storage is full.";

function Bar({ moment, waits = false, captionsOn = true }: { moment: Moment; waits?: boolean; captionsOn?: boolean }) {
  return (
    <RecorderOf lang="en" moment={moment} waits={waits} captionsOn={captionsOn}>{({ press, busy, said, voicesOff }) => (
      <>
        {RECORDER.map((action) => <button key={action} type="button" aria-busy={busy === action} onClick={() => press(action)}>{action}</button>)}
        <p role="status" data-bad={said?.bad}>{said?.text}</p>
        <span data-testid="off">{voicesOff ? Object.entries(voicesOff).filter(([, off]) => off).map(([who]) => who).join() || "none" : "?"}</span>
      </>
    )}</RecorderOf>
  );
}
const button = (name: string) => screen.getByRole("button", { name });
const press = async (name: string) => { fireEvent.click(button(name)); await act(async () => { await vi.advanceTimersByTimeAsync(0); }); };
const later = (ms: number) => act(async () => { await vi.advanceTimersByTimeAsync(ms); });
const said = () => screen.getByRole("status").textContent;
const isBusy = (name: string) => button(name).getAttribute("aria-busy") === "true";

beforeEach(() => {
  vi.useFakeTimers();
  resetTauriMock();
  respondAll({ ...Object.fromEntries(Object.values(COMMANDS).map((command) => [command, {}])), madad_voice: BOTH_ON });
});
afterEach(() => vi.useRealTimers());

describe("Start, Pause, Resume, Stop, Mark and Captions", () => {
  it("each asks the core once, however often it is pressed before the answer", async () => {
    render(<Bar moment="live" />);
    for (const action of Object.keys(COMMANDS) as (keyof typeof COMMANDS)[]) {
      respondWith(COMMANDS[action], () => new Promise(() => undefined));
      await press(action);
      await press(action);
      expect(callsOf(COMMANDS[action]), action).toHaveLength(1);
      expect(isBusy(action), action).toBe(true);
    }
    // No app is named: which meeting it is, the core knows.
    expect(callsOf("start_recording")).toEqual([{ sourceApp: null }]);
  });

  it("waits for the call to say it, and takes a press again when it never does", async () => {
    const { rerender } = render(<Bar moment="live" />);
    await press("pause");
    expect(isBusy("pause")).toBe(true);
    rerender(<Bar moment="paused" />);
    expect(isBusy("pause")).toBe(false);
    await press("stop");
    await later(SETTLES_MS - 1);
    expect(isBusy("stop")).toBe(true);
    await later(1);
    expect(isBusy("stop")).toBe(false);
    await press("stop");
    expect(callsOf("stop_recording")).toHaveLength(2);
  });

  it("Stop goes through while a pause has no answer, and what the pause says then counts no more", async () => {
    let refuse = (_: string) => {};
    respondWith("pause_recording", () => new Promise((_, no) => { refuse = no; }));
    render(<Bar moment="live" />);
    await press("pause");
    await press("stop");
    expect(callsOf("stop_recording")).toHaveLength(1);
    refuse("Nothing is recording.");
    await later(0);
    expect([said(), isBusy("stop")]).toEqual(["", true]);
  });

  it("says that a moment is marked, and takes it away by itself", async () => {
    render(<Bar moment="live" />);
    await press("mark");
    expect(said()).toBe(word("bar.marked", "en"));
    expect(isBusy("mark")).toBe(false);
    await later(MARKED_MS);
    expect(said()).toBe("");
  });

  it("says why it did not work until something else is pressed, Esc is, or the call moves on", async () => {
    fail("stop_recording", REFUSED);
    const { rerender } = render(<Bar moment="live" />);
    const gone: [string, () => void][] = [
      ["a press", () => fireEvent.click(document.body)],
      ["Esc", () => fireEvent.keyDown(document.body, { key: "Escape" })],
      ["the call", () => rerender(<Bar moment="after" />)],
    ];
    for (const [what, leave] of gone) {
      await press("stop");
      expect([said(), screen.getByRole("status").dataset.bad], what).toEqual([REFUSED, "true"]);
      await later(60_000);
      expect(said(), what).toBe(REFUSED);
      act(leave);
      expect(said(), what).toBe("");
    }
  });

  it("a start that waits until everybody said yes did not go wrong, whichever comes first", async () => {
    let refuse = (_: string) => {};
    respondWith("start_recording", () => new Promise((_, no) => { refuse = no; }));
    const { rerender, unmount } = render(<Bar moment="before" />);
    await press("start");
    rerender(<Bar moment="before" waits />);
    refuse("The call window asks first.");
    await later(0);
    expect([said(), isBusy("start")]).toEqual(["", false]);
    unmount();

    const other = render(<Bar moment="before" />);
    await press("start");
    refuse("The call window asks first.");
    await later(0);
    other.rerender(<Bar moment="before" waits />);
    expect(said()).toBe("");
  });

  it("leaves nothing running when the window closes", async () => {
    const { unmount } = render(<Bar moment="live" />);
    await press("mark");
    await press("stop");
    unmount();
    expect(vi.getTimerCount()).toBe(0);
  });
});

describe("Captions", () => {
  it("asks for the other of what they are, and is done when the call says so", async () => {
    const { rerender } = render(<Bar moment="live" />);
    await press("captions");
    expect(isBusy("captions")).toBe(true);
    rerender(<Bar moment="live" captionsOn={false} />);
    expect(isBusy("captions")).toBe(false);
    await press("captions");
    expect(callsOf("madad_captions")).toEqual([{ on: false }, { on: true }]);
  });
});

describe("the two voices", () => {
  const off = () => screen.getByTestId("off").textContent;
  /** As the core does it: one voice changes, and it answers how both are. */
  const core = (at: VoicesOff = BOTH_ON) => {
    const state = { ...at };
    respondWith("madad_voice", (args) => { const { voice, off: isOff } = args as { voice: keyof VoicesOff | null; off: boolean }; if (voice) state[voice] = isOff; return { ...state }; });
    return state;
  };

  it("are as the core says when a window opens in the middle of a call, and a press turns one of them", async () => {
    core({ me: true, them: false });
    render(<Bar moment="live" />);
    await later(0);
    expect(off()).toBe("me");
    await press("their_voice");
    expect([off(), isBusy("their_voice"), said()]).toEqual(["me,them", false, ""]);
    await press("your_voice");
    expect(off()).toBe("them");
    expect(callsOf("madad_voice")).toEqual([{ voice: null, off: false }, { voice: "them", off: true }, { voice: "me", off: false }]);
  });

  it("stay as they are through a pause, are not known outside a call, and the next call is asked about anew", async () => {
    const state = core();
    const { rerender } = render(<Bar moment="before" />);
    await later(0);
    expect([off(), callsOf("madad_voice").length]).toEqual(["?", 0]);
    rerender(<Bar moment="live" />);
    await press("your_voice");
    rerender(<Bar moment="paused" />);
    await later(0);
    expect([off(), callsOf("madad_voice").length]).toEqual(["me", 2]);
    rerender(<Bar moment="after" />);
    expect(off()).toBe("?");
    state.me = false;
    rerender(<Bar moment="live" />);
    await later(0);
    expect(off()).toBe("none");
  });

  it("an answer that comes after its call says nothing about the next one", async () => {
    let answer = (_: VoicesOff) => {};
    const { rerender } = render(<Bar moment="live" />);
    await later(0);
    respondWith("madad_voice", () => new Promise((yes) => { answer = yes; }));
    await press("your_voice");
    rerender(<Bar moment="after" />);
    core();
    rerender(<Bar moment="live" />);
    await later(0);
    answer({ me: true, them: true });
    await later(0);
    expect(off()).toBe("none");
  });

  it("one that could not be turned stays as it was, and the bar says why", async () => {
    render(<Bar moment="live" />);
    await later(0);
    fail("madad_voice", "No recording is running.");
    await press("their_voice");
    expect([off(), said(), isBusy("their_voice")]).toEqual(["none", "No recording is running.", false]);
  });
});
