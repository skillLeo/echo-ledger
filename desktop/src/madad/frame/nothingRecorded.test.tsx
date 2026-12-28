import { act, cleanup, render, screen } from "@testing-library/react";
import { afterAll, beforeEach, describe, expect, it, vi } from "vitest";
import type { MissingPermission, RecordingState } from "../../lib/ipc";
import { makeRecordingState } from "../../test/fixtures";
import { Channel, emitEvent, flushAsync, resetTauriMock, respond, respondAll, respondWith } from "../../test/tauri";
import { theCall } from "../live/LiveCall";
import { fastCall } from "../store/testCall";
import { word } from "../words";
import { CallFrame, SmallBar } from "./index";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const broken = vi.hoisted(() => ({ lines: false }));
vi.mock("../web/Lines", async (original) => {
  const real = await original<typeof import("../web/Lines")>();
  return { Lines: (props: Parameters<typeof real.Lines>[0]) => { if (broken.lines) throw new Error("broken"); return real.Lines(props); } };
});

/** What the core sends of a call when the person has said no to both questions (`permissions::missing_during`). */
const both: MissingPermission[] = [{ kind: "microphone", sentence: "" }, { kind: "system_audio", sentence: "" }];
const NOTHING = word("voice.nothing", "en");
const tell = (over: Partial<RecordingState>) => emitEvent("recording:state", makeRecordingState({ active: true, mode: "call", missing: both, ...over }));

beforeEach(() => {
  resetTauriMock();
  respondAll({ madad_follow: undefined, call_facts: null });
});
afterAll(() => theCall().stop());

describe("a call of which nothing is recorded, because the app may use neither side", () => {
  it("is said by the small bar in place of 'Recording continues', in both of its sentences, and never over a pause", async () => {
    for (const why of ["closed", "failed", "away"] as const) {
      render(<SmallBar news={{ paused: false, why }} onOpen={() => {}} />);
      await flushAsync();
      await tell({});
      expect(screen.getByRole("status").textContent, why).toBe(NOTHING);
      expect(document.body.textContent).not.toMatch(/Recording continues/);
      // The person allows one side: it is recorded again, and said so.
      await tell({ missing: [both[1]] });
      expect(screen.getByRole("status").textContent, why).toMatch(/Recording continues/);
      cleanup();
    }
    render(<SmallBar news={{ paused: true, why: "closed" }} onOpen={() => {}} />);
    await flushAsync();
    await tell({ paused: true });
    expect(screen.getByRole("status").textContent).toBe(word("window.closedPaused", "en"));
  });

  it("is known as soon as the bar is there, before the core's next word; an answer that comes late goes over nothing newer", async () => {
    respond("recording_state", makeRecordingState({ active: true, mode: "call", missing: both }));
    render(<SmallBar news={{ paused: false, why: "closed" }} onOpen={() => {}} />);
    await flushAsync();
    expect(screen.getByRole("status").textContent).toBe(NOTHING);
    cleanup();

    let answer: (state: RecordingState) => void = () => undefined;
    respondWith("recording_state", () => new Promise((done) => { answer = done; }));
    render(<SmallBar news={{ paused: false, why: "closed" }} onOpen={() => {}} />);
    await flushAsync();
    await tell({ missing: [] });
    await act(async () => answer(makeRecordingState({ active: true, mode: "call", missing: both })));
    expect(screen.getByRole("status").textContent).toMatch(/Recording continues/);
  });

  it("is said only then: one side is enough, silence is recorded too, and a recording in the room has the microphone alone", async () => {
    render(<SmallBar news={{ paused: false, why: "closed" }} onOpen={() => {}} />);
    await flushAsync();
    const says = async (over: Partial<RecordingState>) => { await tell(over); return screen.getByRole("status").textContent === NOTHING; };
    expect(await says({ missing: [] })).toBe(false);
    expect(await says({ missing: undefined })).toBe(false);
    expect(await says({ missing: [both[0]] })).toBe(false);
    expect(await says({ missing: [both[0], { ...both[1], otherSide: "no_sound" }] })).toBe(false);
    expect(await says({ missing: [both[0], { ...both[1], otherSide: "permission" }] })).toBe(true);
    expect(await says({ active: false })).toBe(false);
    expect(await says({ mode: "mic_note", missing: [both[0]] })).toBe(true);
    expect(await says({ mode: "mic_note", missing: [both[1]] })).toBe(false);
  });

  it("stands in the window under the captions, and nothing there says that the recording goes on", async () => {
    render(<CallFrame onClose={() => {}} onEnlarge={() => {}} />);
    await flushAsync();
    const line = Channel.instances[0];
    await act(async () => {
      for (const message of fastCall({ minutes: 1, facts: true }).slice(0, 20)) line.onmessage(message);
      await new Promise((done) => setTimeout(done, 200));
    });
    const lines = () => document.querySelector(".mdf-offs")!.textContent;
    expect(lines()).not.toContain(NOTHING);
    await tell({});
    expect(lines()).toContain(NOTHING);
    expect(document.body.textContent).not.toMatch(/Recording continues|The recording goes on/);
    await tell({ missing: [] });
    expect(lines()).not.toContain(NOTHING);
  });

  it("goes for the words in place of lines that broke, too: they say how to see them again, and no more", async () => {
    const said = vi.spyOn(console, "error").mockImplementation(() => undefined);
    broken.lines = true;
    // The call of the test before still runs: the page has one for as long as it lives.
    render(<CallFrame onClose={() => {}} onEnlarge={() => {}} />, { onCaughtError: () => undefined });
    await flushAsync();
    const inPlace = () => document.querySelector(".mdf-middle")!.textContent;
    await tell({ missing: [] });
    expect(inPlace()).toBe(word("window.crashedOften", "en"));
    await tell({});
    expect(inPlace()).toBe("Open the window again to see the captions.");
    expect(document.body.textContent).not.toMatch(/Recording continues|The recording goes on/);
    broken.lines = false;
    said.mockRestore();
  });
});
