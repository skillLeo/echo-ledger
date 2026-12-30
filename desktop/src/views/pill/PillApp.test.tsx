import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import PillApp, { SCREEN_PRESS_WORDS, shareHideOf } from "./PillApp";
import { callsOf, currentWindow, emitEvent, fail, flushAsync, listenerCount, resetTauriMock, respond, respondAll, respondWith, setWindowLabel } from "../../test/tauri";
import { makeRecording, makeRecordingState, makeSettings, makeStatus } from "../../test/fixtures";
import type { RecordingState } from "../../lib/ipc";
import { keepsFlagsAsSet, oldNameNow, runHas } from "../../test/caFlags";
import { resetLanguageForTests } from "../../i18n";
import { KEPT_LANGUAGE_KEY } from "../../i18n/language";
import UR from "../../i18n/ur.json";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);
vi.mock("@tauri-apps/api/webviewWindow", async () => (await import("../../test/tauri")).windowModule);

/** The menu items' words, in order (menuitem and menuitemradio). */
const menuItems = (root: Element) => [...root.querySelectorAll("[role^=menuitem]")].map((i) => i.textContent);

class NoopResizeObserver {
  observe() {}
  unobserve() {}
  disconnect() {}
}

const recordingStatus = (overrides = {}) => makeStatus({ recording: makeRecording(), ...overrides });

async function renderPill(state: RecordingState = makeRecordingState()) {
  respond("recording_state", state);
  const view = render(<PillApp />);
  // Settled inside act: the state read, the run's flags read and the drawing that follows them all finish before the
  // test looks. (waitFor leaves act while it waits, so that work ran on React's own scheduler and raced waitFor's 0 ms
  // timer: on a slow machine the test could look while the pill was still blank.)
  await flushAsync();
  expect(callsOf("recording_state").length).toBeGreaterThan(0);
  return view;
}

const pill = () => screen.queryByTestId("recording-pill");
const button = (name: string) => screen.getByRole("button", { name });

describe("recording pill", () => {
  beforeEach(() => {
    resetTauriMock();
    setWindowLabel("pill");
    vi.stubGlobal("ResizeObserver", NoopResizeObserver);
    respondAll({
      overlay_set_hit_regions: undefined,
      pause_recording: recordingStatus({ paused: true }),
      resume_recording: recordingStatus(),
      stop_recording: makeStatus(),
      cancel_recording: makeStatus(),
      toggle_captions: recordingStatus({ captionsLive: true }),
      set_pill_hidden: recordingStatus({ pillHidden: true }),
      pill_moved: undefined,
      pill_expanded: undefined,
    });
  });

  afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
  });

  it("asks the core for the current state on mount and shows REC, timer, source and meters", async () => {
    await renderPill(makeRecordingState({ elapsedMs: 65_000, sourceApp: "zoom", levels: [0.1, 0.2] }));
    expect(pill()).toBeInTheDocument();
    expect(screen.getByText("REC")).toBeInTheDocument();
    expect(screen.getByTestId("pill-timer")).toHaveTextContent("1:05");
    expect(screen.getByText("Zoom")).toBeInTheDocument();
    const bars = screen.getByTestId("pill-meters").querySelectorAll(".rec-meter > span");
    expect([...bars].map((b) => (b as HTMLElement).style.transform)).toEqual(["scaleY(0.4)", "scaleY(0.8)"]);
    for (const name of ["Pause recording", "Stop recording", "Turn captions on", "Hide controls"]) {
      expect(button(name)).toHaveAttribute("title", name);
    }
    expect(screen.queryByRole("button", { name: "Cancel recording" }), "Stop and delete is on the menu now, with Undo").toBeNull();
  });

  it("the language chip steps to the next language and tells the core, which reconnects captions", async () => {
    respond("set_recording_language", undefined);
    await renderPill(makeRecordingState({ language: "ur", captions: true }));
    const chip = screen.getByTestId("pill-language");
    expect(chip).toHaveTextContent("UR");
    respond("recording_state", makeRecordingState({ language: "ar", captions: true }));
    fireEvent.click(chip);
    expect(chip).toHaveTextContent("AR");
    await waitFor(() => expect(callsOf("set_recording_language")).toEqual([{ language: "ar" }]));
    await flushAsync();
    expect(pill()).toBeInTheDocument();
    expect(screen.getByTestId("pill-language")).toHaveTextContent("AR");
    expect(callsOf("stop_recording")).toHaveLength(0);
  });

  it("renders nothing while no recording runs, and appears with the first recording:state", async () => {
    await renderPill(makeRecordingState({ active: false, elapsedMs: 0, sourceApp: null, mode: null }));
    expect(pill()).not.toBeInTheDocument();
    await emitEvent("recording:state", makeRecordingState({ elapsedMs: 0 }));
    expect(pill()).toBeInTheDocument();
    expect(screen.getByTestId("pill-timer")).toHaveTextContent("0:00");
    await emitEvent("recording:state", makeRecordingState({ active: false }));
    expect(pill()).not.toBeInTheDocument();
  });

  it("stays hidden while the recording is hidden and follows pill:visibility", async () => {
    await renderPill(makeRecordingState({ hidden: true }));
    expect(pill()).not.toBeInTheDocument();
    respond("recording_state", makeRecordingState({ hidden: false }));
    await emitEvent("pill:visibility", true);
    await flushAsync();
    expect(pill()).toBeInTheDocument();
    await emitEvent("pill:visibility", false);
    expect(pill()).not.toBeInTheDocument();
  });

  it("Pause calls pauseRecording and shows the paused state at once", async () => {
    await renderPill();
    respond("recording_state", makeRecordingState({ paused: true }));
    fireEvent.click(button("Pause recording"));
    expect(screen.getByText("Paused")).toBeInTheDocument();
    expect(screen.queryByText("REC")).not.toBeInTheDocument();
    expect(button("Resume recording")).toBeInTheDocument();
    await waitFor(() => expect(callsOf("pause_recording")).toHaveLength(1));
    expect(callsOf("resume_recording")).toHaveLength(0);
  });

  it("in the paused state shows Paused, the resume label, and Resume calls resumeRecording", async () => {
    await renderPill(makeRecordingState({ paused: true, elapsedMs: 125_000 }));
    expect(screen.getByText("Paused")).toBeInTheDocument();
    expect(pill()).toHaveClass("paused");
    expect(screen.getByTestId("pill-timer")).toHaveTextContent("2:05");
    respond("recording_state", makeRecordingState({ elapsedMs: 125_000 }));
    fireEvent.click(button("Resume recording"));
    await waitFor(() => expect(callsOf("resume_recording")).toHaveLength(1));
    expect(callsOf("pause_recording")).toHaveLength(0);
    await flushAsync();
    expect(screen.getByText("REC")).toBeInTheDocument();
  });

  it("Stop calls stopRecording and the pill goes away at once", async () => {
    let finish: (value: unknown) => void = () => undefined;
    respondWith("stop_recording", () => new Promise((resolve) => (finish = resolve)));
    await renderPill();
    fireEvent.click(button("Stop recording"));
    expect(pill()).not.toBeInTheDocument();
    await waitFor(() => expect(callsOf("stop_recording")).toHaveLength(1));
    // the once-a-second event sent while the core is still stopping does not bring it back
    await emitEvent("recording:state", makeRecordingState());
    expect(pill()).not.toBeInTheDocument();
    respond("recording_state", makeRecordingState({ active: false }));
    await act(async () => finish(makeStatus()));
    await flushAsync();
    expect(pill()).not.toBeInTheDocument();
    expect(callsOf("cancel_recording")).toHaveLength(0);
  });

  it("a press on REC and the timer opens the call choice's menu; Stop and delete ends it at once, with Undo after", async () => {
    respond("call_choice", makeStatus());
    await renderPill();
    const opener = screen.getByTestId("pill-choice");
    expect(opener).toHaveAttribute("aria-expanded", "false");
    fireEvent.click(opener);
    await flushAsync();
    expect(opener).toHaveAttribute("aria-expanded", "true");
    const menu = screen.getByRole("menu", { name: "After each call" });
    expect(menuItems(menu)).toEqual(["Transcribe this call", "Save audio only", "Stop and delete"]);
    expect(menu).toHaveAttribute("data-hit");
    respond("recording_state", makeRecordingState({ active: false }));
    fireEvent.click(within(menu).getByRole("menuitem", { name: "Stop and delete" }));
    expect(pill()).not.toBeInTheDocument();
    await waitFor(() => expect(callsOf("call_choice")).toEqual([{ choice: "delete" }]));
    expect(callsOf("stop_recording")).toHaveLength(0);
    expect(callsOf("cancel_recording")).toHaveLength(0);
  });

  it("ticks nothing on the menu before a choice is made", async () => {
    await renderPill(makeRecordingState({ callChoice: null }));
    fireEvent.click(screen.getByTestId("pill-choice"));
    await flushAsync();
    for (const name of ["Transcribe this call", "Save audio only"]) expect(screen.getByRole("menuitemradio", { name })).toHaveAttribute("aria-checked", "false");
    expect(screen.getByRole("menu").querySelector("[aria-checked=true]")).toBeNull();
  });

  it("Transcribe this call and Save audio only go to the core and stay marked; the recording goes on", async () => {
    respond("call_choice", recordingStatus());
    await renderPill();
    respond("recording_state", makeRecordingState({ callChoice: "transcribe" }));
    fireEvent.click(screen.getByTestId("pill-choice"));
    await flushAsync();
    fireEvent.click(screen.getByRole("menuitemradio", { name: "Transcribe this call" }));
    expect(screen.queryByRole("menu")).not.toBeInTheDocument();
    await waitFor(() => expect(callsOf("call_choice")).toEqual([{ choice: "transcribe" }]));
    await flushAsync();
    expect(pill()).toBeInTheDocument();
    fireEvent.click(screen.getByTestId("pill-choice"));
    await flushAsync();
    expect(screen.getByRole("menuitemradio", { name: "Transcribe this call" })).toHaveAttribute("aria-checked", "true");
    expect(screen.getByRole("menuitemradio", { name: "Save audio only" })).toHaveAttribute("aria-checked", "false");
    respond("recording_state", makeRecordingState({ callChoice: "audio" }));
    fireEvent.click(screen.getByRole("menuitemradio", { name: "Save audio only" }));
    await waitFor(() => expect(callsOf("call_choice")).toEqual([{ choice: "transcribe" }, { choice: "audio" }]));
    expect(callsOf("stop_recording")).toHaveLength(0);
  });

  it("Esc from the core closes the menu without choosing (the pill's window never has the keyboard)", async () => {
    await renderPill();
    fireEvent.click(screen.getByTestId("pill-choice"));
    await flushAsync();
    expect(screen.getByRole("menu")).toBeInTheDocument();
    await emitEvent("pill:escape", null);
    expect(screen.queryByRole("menu")).not.toBeInTheDocument();
    expect(callsOf("call_choice")).toEqual([]);
  });

  it("Escape closes the menu without choosing; a voice note's menu has only Stop and delete", async () => {
    await renderPill();
    fireEvent.click(screen.getByTestId("pill-choice"));
    await flushAsync();
    fireEvent.keyDown(window, { key: "Escape" });
    expect(screen.queryByRole("menu")).not.toBeInTheDocument();
    expect(callsOf("call_choice")).toHaveLength(0);
    await emitEvent("recording:state", makeRecordingState({ mode: "mic_note", sourceApp: "voice_note" }));
    fireEvent.click(screen.getByTestId("pill-choice"));
    await flushAsync();
    expect(menuItems(document.body)).toEqual(["Stop and delete"]);
  });

  it("At the start of the call: Recording this call · Don't record for its first 5 s; Don't record stops and deletes", async () => {
    respond("call_choice", makeStatus());
    await renderPill(makeRecordingState({ startBanner: true }));
    const banner = screen.getByTestId("start-banner");
    expect(banner).toHaveTextContent("Recording this call");
    expect(banner).toHaveAttribute("data-hit");
    respond("recording_state", makeRecordingState({ active: false }));
    fireEvent.click(within(banner).getByRole("button", { name: "Don't record" }));
    await waitFor(() => expect(callsOf("call_choice")).toEqual([{ choice: "delete" }]));
    expect(pill()).not.toBeInTheDocument();
  });

  it("grows the window first and only then draws the menu, so it is never clipped for a frame", async () => {
    let grown: () => void = () => undefined;
    respondWith("pill_expanded", () => new Promise<void>((r) => { grown = r; }));
    await renderPill();
    fireEvent.click(screen.getByTestId("pill-choice"));
    await flushAsync();
    expect(callsOf("pill_expanded")).toEqual([{ expanded: true, warning: false }]);
    expect(screen.queryByRole("menu"), "not drawn before the window has room").not.toBeInTheDocument();
    await act(async () => grown());
    expect(await screen.findByRole("menu")).toBeInTheDocument();
  });

  it("the window keeps its old size while the menu is closed and grows only while the menu shows; the one-line start banner fits it closed", async () => {
    respond("pill_expanded", undefined);
    await renderPill();
    expect(callsOf("pill_expanded"), "closed: nothing to grow").toEqual([]);
    fireEvent.click(screen.getByTestId("pill-choice"));
    await flushAsync();
    await waitFor(() => expect(callsOf("pill_expanded")).toEqual([{ expanded: true, warning: false }]));
    fireEvent.keyDown(window, { key: "Escape" });
    await waitFor(() => expect(callsOf("pill_expanded")).toEqual([{ expanded: true, warning: false }, { expanded: false, warning: false }]));
    await emitEvent("recording:state", makeRecordingState({ startBanner: true }));
    await flushAsync();
    expect(screen.getByTestId("start-banner")).toBeInTheDocument();
    expect(callsOf("pill_expanded"), "the banner's one line fits the closed window").toEqual([{ expanded: true, warning: false }, { expanded: false, warning: false }]);
    await emitEvent("recording:state", makeRecordingState({ startBanner: false }));
    await flushAsync();
    expect(screen.queryByTestId("start-banner")).not.toBeInTheDocument();
    expect(callsOf("pill_expanded")).toHaveLength(2);
  });

  it("while the computer has not opened its sound, says what is recorded with nothing to press, for as long as it is so", async () => {
    const notYet = [{ kind: "system_audio" as const, sentence: "Only your microphone is recorded. The other person is not recorded yet.", otherSide: "not_yet" as const }];
    await renderPill(makeRecordingState({ missing: notYet }));
    for (let second = 0; second < 3; second++) await emitEvent("recording:state", makeRecordingState({ missing: notYet }));
    const warning = screen.getByTestId("missing-permission");
    expect(warning).toHaveTextContent(notYet[0].sentence);
    expect(within(warning).queryByRole("button")).toBeNull();
    expect(callsOf("pill_expanded").at(-1)).toMatchObject({ warning: true });
    await emitEvent("recording:state", makeRecordingState({ missing: [] }));
    await flushAsync();
    expect(screen.queryByTestId("missing-permission")).toBeNull();
  });

  it("with the other side not recorded, the warning stays above the open menu and the window grows for both", async () => {
    const notRecorded = [{ kind: "system_audio" as const, sentence: "The other side isn't being recorded. Allow System Audio Recording for EchoLedger.", otherSide: "permission" as const }];
    await renderPill(makeRecordingState({ missing: notRecorded }));
    expect(screen.getByTestId("missing-permission")).toHaveTextContent("The other side isn't being recorded");
    fireEvent.click(screen.getByTestId("pill-choice"));
    await flushAsync();
    // Both on screen, each a hit region, the warning first (right under the pill), and the window asked for room for both.
    const warning = screen.getByTestId("missing-permission");
    const menu = screen.getByRole("menu");
    expect(warning.compareDocumentPosition(menu) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(warning).toHaveAttribute("data-hit");
    expect(menu).toHaveAttribute("data-hit");
    expect(within(warning).getByRole("button", { name: "Open System Settings" })).toBeInTheDocument();
    expect(within(warning).getByRole("button", { name: "Try again" })).toBeInTheDocument();
    expect(callsOf("pill_expanded").at(-1)).toEqual({ expanded: true, warning: true });
    fireEvent.click(within(warning).getByRole("button", { name: "Try again" }));
    expect(callsOf("capture_retry_system")).toHaveLength(1);
    // The menu closes: the window gives back the menu's room; the warning stays.
    fireEvent.keyDown(window, { key: "Escape" });
    await waitFor(() => expect(callsOf("pill_expanded").at(-1)).toEqual({ expanded: false, warning: true }));
    expect(screen.getByTestId("missing-permission")).toBeInTheDocument();
    expect(screen.queryByRole("menu")).not.toBeInTheDocument();
  });

  it("says it can't hear the computer's sound with Open System Settings, until the computer's sound is heard", async () => {
    const noSound = [{ kind: "system_audio" as const, sentence: "Can't hear your computer's sound. Allow System Audio Recording for EchoLedger, and check that the call's sound plays on this Mac.", otherSide: "no_sound" as const }];
    await renderPill(makeRecordingState({ missing: noSound }));
    const warning = screen.getByTestId("missing-permission");
    expect(warning).toHaveTextContent("Can't hear your computer's sound");
    expect(warning).toHaveAttribute("role", "alert");
    expect(within(warning).queryByRole("button", { name: "Dismiss warning" })).toBeNull();
    fireEvent.click(within(warning).getByRole("button", { name: "Open System Settings" }));
    expect(callsOf("open_privacy_settings")).toEqual([{ kind: "system_audio" }]);
    await emitEvent("recording:state", makeRecordingState({ missing: [] }));
    await flushAsync();
    expect(screen.queryByTestId("missing-permission")).toBeNull();
  });

  it("closed, the window grows to 132 only for not recorded; a one-row warning that can be dismissed stays at 84", async () => {
    const noSystemAudio = [{ kind: "system_audio" as const, sentence: "System audio is off for EchoLedger: a recording will have your voice, not the other side of the call." }];
    await renderPill(makeRecordingState({ missing: noSystemAudio }));
    expect(screen.getByTestId("missing-permission")).toHaveTextContent("No system audio: recording your voice");
    expect(screen.getByRole("button", { name: "Dismiss warning" })).toBeInTheDocument();
    await flushAsync();
    expect(callsOf("pill_expanded"), "a one-row line: the closed size, nothing asked").toEqual([]);
    // With the menu open it keeps its row above the menu, so the window makes room for both.
    fireEvent.click(screen.getByTestId("pill-choice"));
    await flushAsync();
    expect(callsOf("pill_expanded")).toEqual([{ expanded: true, warning: true }]);
    fireEvent.keyDown(window, { key: "Escape" });
    await waitFor(() => expect(callsOf("pill_expanded").at(-1)).toEqual({ expanded: false, warning: false }));
    // Not recorded, closed: the window grows for its sentence and buttons.
    const notRecorded = [{ kind: "system_audio" as const, sentence: "The other side isn't being recorded. Allow System Audio Recording for EchoLedger.", otherSide: "permission" as const }];
    await emitEvent("recording:state", makeRecordingState({ missing: notRecorded }));
    await waitFor(() => expect(callsOf("pill_expanded").at(-1)).toEqual({ expanded: false, warning: true }));
  });

  it("doing nothing records: the banner goes when the core says its 5 s are over", async () => {
    await renderPill(makeRecordingState({ startBanner: true }));
    expect(screen.getByTestId("start-banner")).toBeInTheDocument();
    await emitEvent("recording:state", makeRecordingState({ startBanner: false, elapsedMs: 70_000 }));
    expect(screen.queryByTestId("start-banner")).not.toBeInTheDocument();
    expect(pill()).toBeInTheDocument();
    expect(callsOf("call_choice")).toHaveLength(0);
  });

  it("Captions calls toggleCaptions and reports its pressed state", async () => {
    await renderPill(makeRecordingState({ captions: false }));
    expect(button("Turn captions on")).toHaveAttribute("aria-pressed", "false");
    respond("recording_state", makeRecordingState({ captions: true }));
    fireEvent.click(button("Turn captions on"));
    expect(button("Turn captions off")).toHaveAttribute("aria-pressed", "true");
    await waitFor(() => expect(callsOf("toggle_captions")).toHaveLength(1));
    await flushAsync();
    expect(button("Turn captions off")).toHaveAttribute("aria-pressed", "true");
  });

  it("Hide calls setPillHidden(true) and the pill goes away", async () => {
    await renderPill();
    respond("recording_state", makeRecordingState({ hidden: true }));
    fireEvent.click(button("Hide controls"));
    expect(pill()).not.toBeInTheDocument();
    await waitFor(() => expect(callsOf("set_pill_hidden")).toEqual([{ hidden: true }]));
  });

  it("is drawn when the test looks, on a slow machine too (React's scheduler yielding between units of work)", async () => {
    // Each read of the clock is 5 ms on: React's scheduler yields after every unit of work, as on a slow CI runner.
    const realNow = performance.now.bind(performance);
    let skew = 0;
    performance.now = () => (skew += 5) + realNow();
    try {
      await renderPill();
      expect(button("Hide controls")).toBeInTheDocument();
    } finally {
      performance.now = realNow;
    }
  });

  it("shows a failed action's message and resyncs with the core", async () => {
    fail("resume_recording", "The microphone is in use by another app.");
    await renderPill(makeRecordingState({ paused: true }));
    fireEvent.click(button("Resume recording"));
    expect(await screen.findByRole("alert")).toHaveTextContent("The microphone is in use by another app.");
    await flushAsync();
    expect(screen.getByText("Paused")).toBeInTheDocument();
    expect(button("Resume recording")).toBeInTheDocument();
  });

  it("brings the pill back when Stop fails", async () => {
    fail("stop_recording", "Nothing is recording.");
    await renderPill();
    fireEvent.click(button("Stop recording"));
    expect(await screen.findByRole("alert")).toHaveTextContent("Nothing is recording.");
    expect(pill()).toBeInTheDocument();
  });

  it("hides the meters for single-channel voice notes and labels them", async () => {
    await renderPill(makeRecordingState({ mode: "mic_note", sourceApp: "voice_note" }));
    expect(screen.queryByTestId("pill-meters")).not.toBeInTheDocument();
    expect(screen.getByText("Voice note")).toBeInTheDocument();
  });

  it("formats long recordings as h:mm:ss", async () => {
    await renderPill(makeRecordingState({ elapsedMs: 3_725_000 }));
    expect(screen.getByTestId("pill-timer")).toHaveTextContent("1:02:05");
  });

  it("interpolates the timer between events and freezes it while paused", async () => {
    await renderPill(makeRecordingState({ active: false }));
    vi.useFakeTimers({ toFake: ["setInterval", "clearInterval", "Date"] });
    await emitEvent("recording:state", makeRecordingState({ elapsedMs: 10_000 }));
    expect(screen.getByTestId("pill-timer")).toHaveTextContent("0:10");
    await act(async () => {
      await vi.advanceTimersByTimeAsync(2_100);
    });
    expect(screen.getByTestId("pill-timer")).toHaveTextContent("0:12");
    await emitEvent("recording:state", makeRecordingState({ elapsedMs: 12_100, paused: true }));
    await act(async () => {
      await vi.advanceTimersByTimeAsync(5_000);
    });
    expect(screen.getByTestId("pill-timer")).toHaveTextContent("0:12");
  });

  it("a press on the pill's body becomes the core's system drag once it has moved 4 px, once per press", async () => {
    respond("pill_drag", undefined);
    await renderPill();
    const body = screen.getByText("Zoom");
    fireEvent.mouseDown(body, { button: 0, buttons: 1, screenX: 100, screenY: 100 });
    fireEvent.mouseMove(window, { buttons: 1, screenX: 102, screenY: 101 });
    await flushAsync();
    expect(callsOf("pill_drag"), "under 4 px it is still a click").toHaveLength(0);
    fireEvent.mouseMove(window, { buttons: 1, screenX: 104, screenY: 100 });
    await flushAsync();
    expect(callsOf("pill_drag")).toHaveLength(1);
    fireEvent.mouseMove(window, { buttons: 1, screenX: 140, screenY: 130 });
    fireEvent.mouseMove(window, { buttons: 1, screenX: 180, screenY: 160 });
    await flushAsync();
    expect(callsOf("pill_drag"), "the system moves the window from there: never a position per move").toHaveLength(1);
    expect(currentWindow.startDragging, "the core starts it, where the press is still known to be held").not.toHaveBeenCalled();
    expect(callsOf("pill_moved"), "the core saves where it was dropped").toHaveLength(0);
    fireEvent.mouseUp(window, { button: 0, buttons: 0, screenX: 180, screenY: 160 });
    fireEvent.mouseDown(body, { button: 0, buttons: 1, screenX: 180, screenY: 160 });
    fireEvent.mouseMove(window, { buttons: 1, screenX: 190, screenY: 160 });
    await flushAsync();
    expect(callsOf("pill_drag"), "the next press drags again").toHaveLength(2);
  });

  it("a click on the pill's body, or a move after the button came up, is never a drag", async () => {
    respond("pill_drag", undefined);
    await renderPill();
    const body = screen.getByText("Zoom");
    fireEvent.mouseDown(body, { button: 0, buttons: 1, screenX: 100, screenY: 100 });
    fireEvent.mouseUp(window, { button: 0, buttons: 0, screenX: 100, screenY: 100 });
    fireEvent.mouseMove(window, { buttons: 0, screenX: 130, screenY: 100 });
    fireEvent.mouseDown(body, { button: 0, buttons: 1, screenX: 100, screenY: 100 });
    fireEvent.mouseMove(window, { buttons: 0, screenX: 130, screenY: 100 });
    await flushAsync();
    expect(callsOf("pill_drag")).toHaveLength(0);
    expect(currentWindow.startDragging).not.toHaveBeenCalled();
  });

  it("does not start a drag from a button or with another mouse button", async () => {
    respond("pill_drag", undefined);
    await renderPill();
    fireEvent.mouseDown(button("Hide controls"), { button: 0, buttons: 1, screenX: 10, screenY: 10 });
    fireEvent.mouseMove(window, { buttons: 1, screenX: 40, screenY: 10 });
    fireEvent.mouseUp(window, { button: 0, buttons: 0 });
    fireEvent.mouseDown(screen.getByText("Zoom"), { button: 2, buttons: 2, screenX: 10, screenY: 10 });
    fireEvent.mouseMove(window, { buttons: 2, screenX: 40, screenY: 10 });
    await flushAsync();
    expect(callsOf("pill_drag")).toHaveLength(0);
    expect(currentWindow.startDragging).not.toHaveBeenCalled();
  });

  it("the new look's pill moves from its face (the summary, nearly all of it): 4 px tell a drag from a click", async () => {
    respondAll({ pill_drag: undefined, pill_anchor: null, ui_flags: { ui_flags: { "ui_v2.recording_controls": true } }, window_ready: null });
    await renderPill();
    await emitEvent("pill:visibility", true);
    await flushAsync();
    const summary = await screen.findByRole("button", { name: /Show the controls$/ });
    fireEvent.mouseDown(summary, { button: 0, buttons: 1, screenX: 10, screenY: 10 });
    fireEvent.mouseMove(window, { buttons: 1, screenX: 16, screenY: 10 });
    await flushAsync();
    expect(callsOf("pill_drag"), "a press on the summary that moves is the system's drag").toHaveLength(1);
    fireEvent.mouseUp(window, { button: 0, buttons: 0 });
    fireEvent.click(summary);
    await flushAsync();
    expect(document.getElementById("el-pill-controls"), "the drag's own click opens nothing").toBeNull();
    fireEvent.mouseDown(summary, { button: 0, buttons: 1, screenX: 10, screenY: 10 });
    fireEvent.mouseUp(window, { button: 0, buttons: 0 });
    fireEvent.click(summary);
    await flushAsync();
    expect(callsOf("pill_drag"), "a press that did not move is a click").toHaveLength(1);
    expect(document.getElementById("el-pill-controls"), "and it opens the controls").not.toBeNull();
    fireEvent.mouseDown(screen.getByRole("button", { name: "Pause recording" }), { button: 0, buttons: 1, screenX: 10, screenY: 10 });
    fireEvent.mouseMove(window, { buttons: 1, screenX: 40, screenY: 10 });
    await flushAsync();
    expect(callsOf("pill_drag"), "the other buttons stay buttons").toHaveLength(1);
  });

  it("removes its event listeners on unmount", async () => {
    const { unmount } = await renderPill();
    await waitFor(() => expect(listenerCount("recording:state")).toBe(1));
    expect(listenerCount("pill:visibility")).toBe(1);
    unmount();
    await waitFor(() => expect(listenerCount("recording:state")).toBe(0));
    expect(listenerCount("pill:visibility")).toBe(0);
  });
});

describe("pill hit regions", () => {
  const rect = (x: number, y: number, w: number, h: number) => ({ left: x, top: y, width: w, height: h, right: x + w, bottom: y + h, x, y, toJSON: () => ({}) }) as DOMRect;

  beforeEach(() => {
    resetTauriMock();
    vi.stubGlobal("ResizeObserver", NoopResizeObserver);
    vi.stubGlobal("devicePixelRatio", 1);
    vi.spyOn(HTMLElement.prototype, "getBoundingClientRect").mockImplementation(function (this: HTMLElement) {
      if (this.classList.contains("share-toggle")) return rect(150, 8, 26, 28);
      return this.hasAttribute("data-hit") ? rect(4, 4, 272, 36) : rect(0, 0, 0, 0);
    });
    respond("overlay_set_hit_regions", undefined);
  });

  afterEach(() => {
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
  });

  const lastRegions = () => {
    const calls = callsOf("overlay_set_hit_regions");
    return calls[calls.length - 1]?.regions;
  };

  it("reports the whole pill while recording and nothing once it stops", async () => {
    // With ca_privacy_v2 its screen-share switch is a region of its own, on the pill's.
    const share = runHas("ca_privacy_v2") ? [{ x: 150 - 6, y: 8 - 6, w: 26 + 12, h: 28 + 12 }] : [];
    await renderPill(makeRecordingState({ active: false }));
    await waitFor(() => expect(lastRegions()).toEqual([]));
    await emitEvent("recording:state", makeRecordingState());
    await waitFor(() => expect(lastRegions()).toEqual([{ x: 4 - 6, y: 4 - 6, w: 272 + 12, h: 36 + 12 }, ...share]));
    await emitEvent("recording:state", makeRecordingState({ active: false }));
    await waitFor(() => expect(lastRegions()).toEqual([]));
  });
});

describe("bookmarks and the silent-other-side warning on the pill", () => {
  beforeEach(() => {
    resetTauriMock();
    setWindowLabel("pill");
    vi.stubGlobal("ResizeObserver", NoopResizeObserver);
    respondAll({
      overlay_set_hit_regions: undefined,
      mark_moment: { atMs: 65_000, tag: null, note: null, count: 1 },
      tag_last_mark: undefined,
      undo_mark: undefined,
      marker_tags: ["Requirement", "Budget", "Deadline"],
    });
  });

  afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
  });

  const marked = (overrides = {}) => emitEvent("recording:marked", { atMs: 65_000, tag: null, note: null, count: 1, ...overrides });

  it("has a Mark button that bookmarks the recording", async () => {
    await renderPill();
    fireEvent.click(button("Bookmark this moment"));
    await waitFor(() => expect(callsOf("mark_moment")).toHaveLength(1));
  });

  it("shows the bookmark time with the tag presets after a bookmark, also one made by the shortcut", async () => {
    await renderPill();
    await marked();
    await flushAsync();
    const tray = screen.getByTestId("mark-tray");
    expect(tray).toHaveTextContent("Bookmarked 1:05");
    await waitFor(() => expect(screen.getByRole("button", { name: "Budget" })).toHaveAttribute("aria-pressed", "false"));
  });

  it("tags the bookmark with one click and clears the tag with a second", async () => {
    await renderPill();
    await marked();
    await flushAsync();
    fireEvent.click(await screen.findByRole("button", { name: "Budget" }));
    expect(callsOf("tag_last_mark").at(-1)).toEqual({ tag: "Budget", note: null });
    expect(screen.getByRole("button", { name: "Budget" })).toHaveAttribute("aria-pressed", "true");
    fireEvent.click(screen.getByRole("button", { name: "Budget" }));
    expect(callsOf("tag_last_mark").at(-1)).toEqual({ tag: null, note: null });
  });

  it("undoes the bookmark and closes the tray", async () => {
    await renderPill();
    await marked();
    await flushAsync();
    fireEvent.click(button("Undo"));
    expect(callsOf("undo_mark")).toHaveLength(1);
    expect(screen.queryByTestId("mark-tray")).not.toBeInTheDocument();
  });

  it("closes the tray by itself after a few seconds", async () => {
    await renderPill();
    vi.useFakeTimers();
    await act(async () => {
      await marked();
    });
    expect(screen.getByTestId("mark-tray")).toBeInTheDocument();
    await act(async () => {
      vi.advanceTimersByTime(6_100);
    });
    expect(screen.queryByTestId("mark-tray")).not.toBeInTheDocument();
  });

  it("warns when the other side has been silent and hides the warning when it is heard again", async () => {
    await renderPill();
    await emitEvent("capture:far_side", { silent: true, seconds: 30 });
    expect(screen.getByRole("alert")).toHaveTextContent("Not hearing the other side for 30 s");
    await emitEvent("capture:far_side", { silent: false, seconds: 0 });
    expect(screen.queryByTestId("far-side-warning")).not.toBeInTheDocument();
  });

  it("lets the user dismiss the warning, and shows nothing while paused", async () => {
    await renderPill();
    await emitEvent("capture:far_side", { silent: true, seconds: 31 });
    fireEvent.click(button("Dismiss warning"));
    expect(screen.queryByTestId("far-side-warning")).not.toBeInTheDocument();
    await emitEvent("recording:state", makeRecordingState({ paused: true }));
    await emitEvent("capture:far_side", { silent: true, seconds: 40 });
    expect(screen.queryByTestId("far-side-warning")).not.toBeInTheDocument();
  });

  it("forgets the tray and the warning when the recording ends", async () => {
    await renderPill();
    await marked();
    await emitEvent("capture:far_side", { silent: true, seconds: 30 });
    await emitEvent("recording:state", makeRecordingState({ active: false, sourceApp: null, mode: null }));
    await emitEvent("recording:state", makeRecordingState());
    expect(screen.queryByTestId("mark-tray")).not.toBeInTheDocument();
    expect(screen.queryByTestId("far-side-warning")).not.toBeInTheDocument();
  });
});

describe("Bluetooth microphone notice (v1.5)", () => {
  beforeEach(() => {
    resetTauriMock();
    setWindowLabel("pill");
    vi.stubGlobal("ResizeObserver", NoopResizeObserver);
    respondAll({ overlay_set_hit_regions: undefined, recording_marked_tag: undefined });
  });
  afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
  });
  const notice = () => screen.queryByTestId("bluetooth-notice");

  it("says once, quietly, when the core finds the recording's microphone is Bluetooth", async () => {
    await renderPill(makeRecordingState({ bluetoothMic: false }));
    expect(notice()).not.toBeInTheDocument();
    await emitEvent("recording:state", makeRecordingState({ bluetoothMic: true }));
    expect(notice()).toHaveTextContent("Accuracy is lower with Bluetooth mics");
    expect(notice()).toHaveAttribute("role", "status");
    fireEvent.click(button("Dismiss notice"));
    expect(notice()).not.toBeInTheDocument();
    await emitEvent("recording:state", makeRecordingState({ bluetoothMic: true, elapsedMs: 70_000 }));
    expect(notice()).not.toBeInTheDocument();
  });

  it("goes by itself after a few seconds and comes back for the next recording", async () => {
    // Rendered before the timers are faked (waitFor drains with a real setTimeout); the notice comes after.
    await renderPill(makeRecordingState({ bluetoothMic: false }));
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    await emitEvent("recording:state", makeRecordingState({ bluetoothMic: true }));
    expect(notice()).toBeInTheDocument();
    await act(async () => {
      await vi.advanceTimersByTimeAsync(8_100);
    });
    expect(notice()).not.toBeInTheDocument();
    await emitEvent("recording:state", makeRecordingState({ active: false, sourceApp: null, mode: null, bluetoothMic: false }));
    await emitEvent("recording:state", makeRecordingState({ bluetoothMic: true, elapsedMs: 1_000 }));
    expect(notice()).toBeInTheDocument();
  });

  it("gives way to a bookmark and to the silent-other-side warning", async () => {
    await renderPill(makeRecordingState({ bluetoothMic: true }));
    expect(notice()).toBeInTheDocument();
    await emitEvent("capture:far_side", { silent: true, seconds: 30 });
    expect(notice()).not.toBeInTheDocument();
    expect(screen.getByTestId("far-side-warning")).toBeInTheDocument();
  });
});

describe("Recording reminder (PR-H07): let them know you're recording", () => {
  beforeEach(() => {
    resetTauriMock();
    setWindowLabel("pill");
    vi.stubGlobal("ResizeObserver", NoopResizeObserver);
    respondAll({ overlay_set_hit_regions: undefined, pill_expanded: undefined, recording_marked_tag: undefined });
  });
  afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
  });
  const reminder = () => screen.queryByTestId("consent-reminder");
  const call = (over: Partial<RecordingState> = {}) => makeRecordingState({ recordingId: "rec-1", sourceApp: "whatsapp", consentReminder: true, ...over });

  it("says it once a call starts recording, with OK; not again for the same call", async () => {
    await renderPill(call());
    expect(reminder()).toHaveTextContent("Let them know you're recording");
    expect(reminder()).toHaveAttribute("role", "status");
    fireEvent.click(within(reminder()!).getByRole("button", { name: "OK" }));
    expect(reminder()).not.toBeInTheDocument();
    await emitEvent("recording:state", call({ elapsedMs: 70_000 }));
    expect(reminder()).not.toBeInTheDocument();
  });

  it("nothing when the reminder is off, or for a voice note", async () => {
    await renderPill(call({ consentReminder: false }));
    expect(reminder()).not.toBeInTheDocument();
  });

  it("waits for the start banner's Don't record, then shows for a few seconds; the next call says it again", async () => {
    await renderPill(call({ startBanner: true }));
    expect(screen.getByTestId("start-banner")).toBeInTheDocument();
    expect(reminder(), "one line at a time: Don't record first").not.toBeInTheDocument();
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    await act(async () => {
      await vi.advanceTimersByTimeAsync(12_000);
    });
    await emitEvent("recording:state", call({ startBanner: false }));
    expect(reminder(), "its time starts once it shows").toBeInTheDocument();
    await act(async () => {
      await vi.advanceTimersByTimeAsync(8_100);
    });
    expect(reminder()).not.toBeInTheDocument();
    await emitEvent("recording:state", makeRecordingState({ active: false, recordingId: null, sourceApp: null, mode: null }));
    await emitEvent("recording:state", call({ recordingId: "rec-2", elapsedMs: 1_000 }));
    expect(reminder()).toBeInTheDocument();
  });

  it("in the new look: a row under the pill with OK, the window given the row's room", async () => {
    respondAll({ pill_drag: undefined, pill_anchor: null, ui_flags: { ui_flags: { "ui_v2.recording_controls": true } }, window_ready: null });
    await renderPill(call());
    await emitEvent("pill:visibility", true);
    await flushAsync();
    expect(await screen.findByTestId("recording-pill-v2")).toBeInTheDocument();
    expect(reminder()).toHaveTextContent("Let them know you're recording");
    expect(callsOf("pill_expanded").at(-1)).toEqual({ expanded: false, warning: true });
    fireEvent.click(within(reminder()!).getByRole("button", { name: "OK" }));
    expect(reminder()).not.toBeInTheDocument();
    await flushAsync();
    expect(callsOf("pill_expanded").at(-1)).toEqual({ expanded: false, warning: false });
  });
});

describe("Screens button (v1.5, SCR-01)", () => {
  beforeEach(() => {
    resetTauriMock();
    setWindowLabel("pill");
    vi.stubGlobal("ResizeObserver", NoopResizeObserver);
    respondAll({ overlay_set_hit_regions: undefined });
  });
  afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
  });

  const chip = () => screen.queryByTestId("pill-screens");
  const on = (count = 3) => makeRecordingState({ screens: { on: true, reason: null, count } });

  it("shows only while screens can be kept for the recording, and says how many", async () => {
    await renderPill(makeRecordingState({ screens: null }));
    expect(chip()).not.toBeInTheDocument();
    await emitEvent("recording:state", on());
    expect(chip()).toHaveAccessibleName("Turn screens off");
    expect(chip()).toHaveAttribute("title", "Turn screens off · 3 screens kept");
    expect(chip()).toHaveClass("on");
  });

  it("turns screens off in one click and on again the same way; the recording goes on", async () => {
    respondWith("screens_pause", ({ paused }) => makeRecordingState({ screens: { on: !paused, reason: paused ? "you" : null, count: 3 } }));
    await renderPill(on());
    fireEvent.click(chip()!);
    expect(chip()).toHaveAccessibleName("Turn screens on");
    expect(chip(), "muted, the monitor slashed").toHaveClass("off");
    await flushAsync();
    expect(callsOf("screens_pause")).toEqual([{ paused: true }]);
    expect(callsOf("pause_recording")).toEqual([]);
    await emitEvent("recording:state", makeRecordingState({ screens: { on: false, reason: "you", count: 3 } }));
    fireEvent.click(chip()!);
    await flushAsync();
    expect(callsOf("screens_pause")).toEqual([{ paused: true }, { paused: false }]);
  });

  it("says why screens wait in its tooltip: a minimised meeting window, an excluded app, the permission", async () => {
    await renderPill(makeRecordingState({ screens: { on: false, reason: "minimised", count: 1 } }));
    expect(chip()).toHaveAccessibleName("Turn screens off");
    expect(chip()).toHaveAttribute("title", "Turn screens off · Paused: meeting window hidden");
    expect(chip()).toHaveClass("held");
    await emitEvent("recording:state", makeRecordingState({ screens: { on: false, reason: "excluded_app", count: 1 } }));
    expect(chip()).toHaveAttribute("title", "Turn screens off · Paused: an excluded app is showing");
    await emitEvent("recording:state", makeRecordingState({ screens: { on: false, reason: "permission", count: 0 } }));
    expect(chip()).toHaveAttribute("title", "Turn screens off · Paused: allow Screen Recording");
  });

  it("off for a meeting started by hand: Turn screens on, and the click asks the core to turn them on", async () => {
    respondWith("screens_pause", ({ paused }) => makeRecordingState({ screens: { on: !paused, reason: paused ? "you" : null, count: 0 } }));
    await renderPill(makeRecordingState({ sourceApp: "other", screens: { on: false, reason: "you", count: 0 } }));
    expect(chip()).toHaveAccessibleName("Turn screens on");
    expect(chip()).toHaveAttribute("title", "Turn screens on · 0 screens kept");
    fireEvent.click(chip()!);
    expect(chip()).toHaveAccessibleName("Turn screens off");
    await flushAsync();
    expect(callsOf("screens_pause")).toEqual([{ paused: false }]);
  });

  it("says Screens on under the pill once per recording, with Pause", async () => {
    respondWith("screens_pause", () => makeRecordingState({ screens: { on: false, reason: "you", count: 0 } }));
    await renderPill(makeRecordingState({ screens: { on: false, reason: "starting", count: 0 } }));
    expect(screen.queryByTestId("screens-notice")).not.toBeInTheDocument();
    await emitEvent("recording:state", on(0));
    expect(screen.getByTestId("screens-notice")).toHaveTextContent("Screens on for this meeting");
    fireEvent.click(within(screen.getByTestId("screens-notice")).getByRole("button", { name: "Pause" }));
    expect(screen.queryByTestId("screens-notice")).not.toBeInTheDocument();
    await flushAsync();
    expect(callsOf("screens_pause")).toEqual([{ paused: true }]);
    await emitEvent("recording:state", on(1));
    expect(screen.queryByTestId("screens-notice")).not.toBeInTheDocument();
  });

  it("lets the notice go by itself after a few seconds", async () => {
    await renderPill(makeRecordingState({ screens: null }));
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    await emitEvent("recording:state", on(0));
    expect(screen.getByTestId("screens-notice")).toBeInTheDocument();
    await act(async () => {
      await vi.advanceTimersByTimeAsync(6_100);
    });
    expect(screen.queryByTestId("screens-notice")).not.toBeInTheDocument();
  });

  describe("what a missing permission or a device means for the recording (since v1.5)", () => {
    const noSystem = [{ kind: "system_audio" as const, sentence: "System audio is off for EchoLedger: a recording will have your voice, not the other side of the call." }];

    it("says what the recording holds, can be dismissed, and is back for the next recording", async () => {
      await renderPill(makeRecordingState({ missing: noSystem }));
      await emitEvent("pill:visibility", true);
      const warning = screen.getByTestId("missing-permission");
      expect(warning).toHaveTextContent("No system audio: recording your voice");
      expect(warning).toHaveAttribute("title", noSystem[0].sentence);
      fireEvent.click(within(warning).getByRole("button", { name: "Dismiss warning" }));
      expect(screen.queryByTestId("missing-permission")).not.toBeInTheDocument();
      await emitEvent("recording:state", makeRecordingState({ active: false }));
      await emitEvent("recording:state", makeRecordingState({ missing: noSystem }));
      await emitEvent("pill:visibility", true);
      expect(screen.getByTestId("missing-permission")).toBeInTheDocument();
    });

    it("the other side not being recorded (2.0.6): stays, opens System Audio Recording and tries again", async () => {
      const notRecorded = [{ kind: "system_audio" as const, sentence: "The other side isn't being recorded. Allow System Audio Recording for EchoLedger.", otherSide: "permission" as const }];
      respond("capture_retry_system", true);
      await renderPill(makeRecordingState({ missing: notRecorded }));
      await emitEvent("pill:visibility", true);
      const warning = screen.getByTestId("missing-permission");
      expect(warning).toHaveTextContent("The other side isn't being recorded");
      expect(warning).toHaveAttribute("title", notRecorded[0].sentence);
      expect(within(warning).queryByRole("button", { name: "Dismiss warning" })).toBeNull();
      fireEvent.click(within(warning).getByRole("button", { name: "Open System Settings" }));
      expect(callsOf("open_privacy_settings")).toEqual([{ kind: "system_audio" }]);
      fireEvent.click(within(warning).getByRole("button", { name: "Try again" }));
      expect(callsOf("capture_retry_system")).toHaveLength(1);
      // Heard again: the line goes.
      await emitEvent("recording:state", makeRecordingState({ missing: [] }));
      expect(screen.queryByTestId("missing-permission")).not.toBeInTheDocument();
    });

    it("hears a prompt answered after the start, and says more when more goes during the recording", async () => {
      const noMic = [{ kind: "microphone" as const, sentence: "The microphone is off for EchoLedger: a recording will have the other side of the call, not your voice." }];
      await renderPill(makeRecordingState({ missing: [] }));
      await emitEvent("pill:visibility", true);
      expect(screen.queryByTestId("missing-permission")).not.toBeInTheDocument();

      await emitEvent("recording:state", makeRecordingState({ missing: noMic }));
      expect(screen.getByTestId("missing-permission")).toHaveTextContent("No microphone: recording the other side");

      // Dismissed, then the other side goes too: that is new.
      fireEvent.click(within(screen.getByTestId("missing-permission")).getByRole("button", { name: "Dismiss warning" }));
      expect(screen.queryByTestId("missing-permission")).not.toBeInTheDocument();
      await emitEvent("recording:state", makeRecordingState({ missing: [...noMic, { kind: "system_audio", sentence: "Both off." }] }));
      expect(screen.getByTestId("missing-permission")).toHaveTextContent("Nothing is being recorded: no permission");

      // Allowed after all: the line goes.
      await emitEvent("recording:state", makeRecordingState({ missing: [] }));
      expect(screen.queryByTestId("missing-permission")).not.toBeInTheDocument();
    });

    it("says a note without its one side records nothing", async () => {
      await renderPill(makeRecordingState({ mode: "mic_note", missing: [{ kind: "microphone", sentence: "No note." }] }));
      await emitEvent("pill:visibility", true);
      expect(screen.getByTestId("missing-permission")).toHaveTextContent("Nothing is being recorded: no permission");
    });

    it("says nothing when the recording has everything", async () => {
      await renderPill(makeRecordingState({ missing: [] }));
      await emitEvent("pill:visibility", true);
      expect(screen.queryByTestId("missing-permission")).not.toBeInTheDocument();
    });

    it("says when a microphone changes and when one is gone", async () => {
      await renderPill(makeRecordingState({ deviceNote: { text: "Microphone changed to AirPods Pro. Still recording.", warning: false } }));
      await emitEvent("pill:visibility", true);
      expect(screen.getByTestId("device-notice")).toHaveTextContent("AirPods Pro");
      expect(screen.getByTestId("device-notice")).toHaveClass("note");
      await emitEvent("recording:state", makeRecordingState({ deviceNote: { text: "No microphone: recording the other side only.", warning: true } }));
      expect(screen.getByTestId("device-notice")).toHaveClass("warn");
      expect(screen.getByRole("alert")).toHaveTextContent("other side only");
      await emitEvent("recording:state", makeRecordingState({ deviceNote: null }));
      expect(screen.queryByTestId("device-notice")).not.toBeInTheDocument();
    });

    it("a device gone comes before a permission note, and a bookmark before both", async () => {
      await renderPill(makeRecordingState({ missing: noSystem, deviceNote: { text: "No microphone: recording the other side only.", warning: true } }));
      await emitEvent("pill:visibility", true);
      expect(screen.getByTestId("device-notice")).toBeInTheDocument();
      expect(screen.queryByTestId("missing-permission")).not.toBeInTheDocument();
    });
  });
});

describe("one pill, one recording", () => {
  beforeEach(() => {
    resetTauriMock();
    setWindowLabel("pill");
    vi.stubGlobal("ResizeObserver", NoopResizeObserver);
    respondAll({ overlay_set_hit_regions: undefined, pill_expanded: undefined, stop_recording: makeStatus() });
  });
  afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
  });

  const note = makeRecordingState({ recordingId: "note-1", mode: "mic_note", sourceApp: "voice_note", elapsedMs: 12_000, auto: false });
  const call = makeRecordingState({ recordingId: "call-1", mode: "call", sourceApp: "whatsapp", elapsedMs: 0 });
  const stoppedLine = () => screen.queryByTestId("pill-stopped");

  it("a call that starts during a voice note carries on in the same pill, which says the note was saved", async () => {
    await renderPill(note);
    expect(screen.getByText("Voice note")).toBeInTheDocument();
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    await emitEvent("recording:state", call);
    await emitEvent("pill:notice", "Voice note saved");
    expect(screen.getAllByTestId("recording-pill")).toHaveLength(1);
    expect(screen.getByTestId("pill-timer")).toHaveTextContent("0:00");
    expect(screen.getByTestId("pill-notice")).toHaveTextContent("Voice note saved");
    expect(screen.getByTestId("pill-notice")).toHaveAttribute("role", "status");
    await act(async () => {
      await vi.advanceTimersByTimeAsync(3_100);
    });
    expect(screen.queryByTestId("pill-notice"), "briefly").not.toBeInTheDocument();
    expect(screen.getByText("WhatsApp")).toBeInTheDocument();
    expect(screen.queryByText("Voice note")).not.toBeInTheDocument();
  });

  it("the core's notice is said in the window's language: an Urdu line is not marked English and reads right to left", async () => {
    await renderPill(note);
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    await emitEvent("recording:state", call);
    await emitEvent("pill:notice", "ریکارڈنگ محفوظ ہو گئی");
    const notice = screen.getByTestId("pill-notice");
    expect(notice).toHaveTextContent("ریکارڈنگ محفوظ ہو گئی");
    expect(notice).not.toHaveAttribute("lang", "en");
    expect(notice.querySelector(".mark-text")).toHaveAttribute("dir", "auto");
  });

  it("what was said once for the voice note is said again for the call that took its pill", async () => {
    await renderPill({ ...note, bluetoothMic: true });
    fireEvent.click(button("Dismiss notice"));
    await emitEvent("recording:state", { ...call, bluetoothMic: true });
    expect(screen.getByTestId("bluetooth-notice"), "a new recording in the same pill").toBeInTheDocument();
  });

  it("with no word from the recorder for 3 s it asks the core; a recording that stopped says so for 5 s, then the pill closes", async () => {
    respond("pill_check", makeRecordingState({ active: false, recordingId: null, sourceApp: null, mode: null, elapsedMs: 0 }));
    // Rendered before the timers are faked (waitFor drains with a real setTimeout); the recording comes after.
    await renderPill(makeRecordingState({ active: false }));
    vi.useFakeTimers({ toFake: ["setInterval", "clearInterval", "setTimeout", "clearTimeout", "Date"] });
    await emitEvent("recording:state", note);
    await act(async () => {
      await vi.advanceTimersByTimeAsync(2_000);
    });
    expect(callsOf("pill_check"), "not before 3 s").toHaveLength(0);
    await act(async () => {
      await vi.advanceTimersByTimeAsync(1_500);
    });
    expect(callsOf("pill_check")).toHaveLength(1);
    expect(pill()).not.toBeInTheDocument();
    expect(stoppedLine()).toHaveTextContent("Recording stopped · saved 0:12");
    expect(stoppedLine()).toHaveAttribute("role", "status");
    await act(async () => {
      await vi.advanceTimersByTimeAsync(5_100);
    });
    expect(stoppedLine()).not.toBeInTheDocument();
    expect(pill()).not.toBeInTheDocument();
  });

  it("a recording that is still running answers the watchdog and the pill carries on", async () => {
    respond("pill_check", { ...note, elapsedMs: 15_000 });
    await renderPill(makeRecordingState({ active: false }));
    vi.useFakeTimers({ toFake: ["setInterval", "clearInterval", "setTimeout", "clearTimeout", "Date"] });
    await emitEvent("recording:state", note);
    await act(async () => {
      await vi.advanceTimersByTimeAsync(3_500);
    });
    expect(callsOf("pill_check")).toHaveLength(1);
    expect(pill()).toBeInTheDocument();
    expect(stoppedLine()).not.toBeInTheDocument();
    expect(screen.getByTestId("pill-timer")).toHaveTextContent("0:15");
  });

  it("while a call takes over from the voice note the core says it is switching: never \"Recording stopped\", the pill stays for the call", async () => {
    respond("pill_check", makeRecordingState({ active: false, recordingId: null, sourceApp: null, mode: null, elapsedMs: 0, switching: true }));
    await renderPill(makeRecordingState({ active: false }));
    vi.useFakeTimers({ toFake: ["setInterval", "clearInterval", "setTimeout", "clearTimeout", "Date"] });
    await emitEvent("recording:state", note);
    await act(async () => {
      await vi.advanceTimersByTimeAsync(3_500);
    });
    expect(callsOf("pill_check")).toHaveLength(1);
    expect(stoppedLine(), "a switch is no stop").not.toBeInTheDocument();
    expect(pill()).toBeInTheDocument();
    await emitEvent("recording:state", makeRecordingState({ active: false, recordingId: null, sourceApp: null, mode: null, switching: true }));
    expect(pill(), "nor does a state sent in between close it").toBeInTheDocument();
    expect(stoppedLine()).not.toBeInTheDocument();
    await emitEvent("recording:state", call);
    expect(screen.getAllByTestId("recording-pill")).toHaveLength(1);
    expect(screen.getByText("WhatsApp")).toBeInTheDocument();
  });

  it("the classic look keeps the call's start banner for its 5 s, then says the note was saved for about 2 s", async () => {
    // "Voice note saved" comes a few seconds into the call: "Don't record" is never hidden for it.
    await renderPill(note);
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    await emitEvent("recording:state", { ...call, startBanner: true });
    await act(async () => {
      await vi.advanceTimersByTimeAsync(3_000);
    });
    await emitEvent("pill:notice", "Voice note saved");
    expect(screen.getByTestId("start-banner"), "the banner wins while it shows").toBeInTheDocument();
    expect(screen.queryByTestId("pill-notice"), "one line at a time").not.toBeInTheDocument();
    await act(async () => {
      await vi.advanceTimersByTimeAsync(2_500);
    });
    await emitEvent("recording:state", { ...call, startBanner: false });
    expect(screen.queryByTestId("start-banner")).not.toBeInTheDocument();
    expect(screen.getByTestId("pill-notice"), "then the notice, whole").toHaveTextContent("Voice note saved");
    await act(async () => {
      await vi.advanceTimersByTimeAsync(2_100);
    });
    expect(screen.queryByTestId("pill-notice"), "about 2 s").not.toBeInTheDocument();
  });


  it("the new look shows \"✓ Voice note saved\" alone (no dot, no timer) for about 2 s, then the call's time and app", async () => {
    respondAll({ ui_flags: { ui_flags: { "ui_v2.recording_controls": true } }, window_ready: null });
    await renderPill(note);
    await emitEvent("pill:visibility", true);
    await flushAsync();
    expect(await screen.findByTestId("recording-pill-v2")).toBeInTheDocument();
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    await emitEvent("recording:state", call);
    await emitEvent("pill:notice", "Voice note saved");
    const summary = screen.getByTestId("recording-pill-v2").querySelector(".el-pill__summary") as HTMLElement;
    expect(summary).toHaveTextContent(/^Voice note saved$/);
    expect(within(summary).getByTestId("pill-notice").querySelector("svg"), "with its tick").not.toBeNull();
    expect(summary.querySelector(".el-pill__dot"), "no dot").toBeNull();
    expect(summary.querySelector(".el-pill__time"), "no timer").toBeNull();
    await act(async () => {
      await vi.advanceTimersByTimeAsync(2_100);
    });
    expect(screen.queryByTestId("pill-notice")).toBeNull();
    expect(summary.querySelector(".el-pill__dot")).not.toBeNull();
    expect(summary.querySelector(".el-pill__time")).toHaveTextContent(/^0:0\d$/);
    expect(summary).toHaveTextContent("WhatsApp");
  });

  it("a paused recording's timer stands still without the watchdog asking", async () => {
    respond("pill_check", makeRecordingState({ active: false }));
    await renderPill(makeRecordingState({ active: false }));
    vi.useFakeTimers({ toFake: ["setInterval", "clearInterval", "setTimeout", "clearTimeout", "Date"] });
    await emitEvent("recording:state", { ...note, paused: true });
    await act(async () => {
      await vi.advanceTimersByTimeAsync(10_000);
    });
    expect(callsOf("pill_check")).toHaveLength(0);
    expect(pill()).toBeInTheDocument();
  });

  it("a recording whose writer stopped: the core says so on the pill for 5 s, then it closes", async () => {
    await renderPill(note);
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    await emitEvent("pill:stopped", { elapsedMs: 12_000 });
    await emitEvent("recording:state", makeRecordingState({ active: false, recordingId: null, sourceApp: null, mode: null }));
    await emitEvent("pill:visibility", false);
    expect(pill()).not.toBeInTheDocument();
    expect(stoppedLine()).toHaveTextContent("Recording stopped · saved 0:12");
    await act(async () => {
      await vi.advanceTimersByTimeAsync(5_100);
    });
    expect(stoppedLine()).not.toBeInTheDocument();
  });

  it("the next recording takes the pill at once, even during the stopped line", async () => {
    await renderPill(note);
    await emitEvent("pill:stopped", { elapsedMs: 12_000 });
    await emitEvent("recording:state", makeRecordingState({ active: false, recordingId: null }));
    expect(stoppedLine()).toBeInTheDocument();
    await emitEvent("recording:state", call);
    await emitEvent("pill:visibility", true);
    expect(stoppedLine()).not.toBeInTheDocument();
    expect(screen.getAllByTestId("recording-pill")).toHaveLength(1);
  });

  it("the new look says the same: the note saved, and a recording that stopped", async () => {
    respondAll({ ui_flags: { ui_flags: { "ui_v2.recording_controls": true } }, window_ready: null });
    await renderPill(note);
    await emitEvent("pill:visibility", true);
    await flushAsync();
    expect(await screen.findByTestId("recording-pill-v2")).toBeInTheDocument();
    await emitEvent("recording:state", call);
    await emitEvent("pill:notice", "Voice note saved");
    expect(screen.getAllByTestId("recording-pill-v2")).toHaveLength(1);
    expect(screen.getByTestId("pill-notice")).toHaveTextContent("Voice note saved");
    await emitEvent("pill:stopped", { elapsedMs: 12_000 });
    await emitEvent("recording:state", makeRecordingState({ active: false, recordingId: null }));
    expect(screen.queryByTestId("recording-pill-v2")).toBeNull();
    expect(stoppedLine()).toHaveTextContent("Recording stopped · saved 0:12");
  });

  it("Stop on a recording that heard nothing: the pill says so in plain words for 8 s as it closes, in both looks", async () => {
    const line = "Nothing was recorded: no sound came in. Check the microphone.";
    for (const v2 of [false, true]) {
      if (v2) respondAll({ ui_flags: { ui_flags: { "ui_v2.recording_controls": true } }, window_ready: null });
      const view = await renderPill(note);
      await emitEvent("pill:visibility", true);
      await flushAsync();
      vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
      // Stop: the pill closes with the recording, then the core finds it held no sound and says so.
      await emitEvent("recording:state", makeRecordingState({ active: false, recordingId: null, sourceApp: null, mode: null }));
      await emitEvent("pill:visibility", false);
      await emitEvent("pill:nothing", line);
      const said = screen.getByRole("alert");
      expect(said, v2 ? "the new look" : "the classic look").toHaveTextContent(line);
      expect(said).toHaveAttribute("data-testid", "pill-nothing");
      expect(said.querySelector("[data-hit]"), "nothing to click").toBeNull();
      await act(async () => {
        await vi.advanceTimersByTimeAsync(7_900);
      });
      expect(screen.getByTestId("pill-nothing"), "long enough to read").toBeInTheDocument();
      await act(async () => {
        await vi.advanceTimersByTimeAsync(200);
      });
      expect(screen.queryByTestId("pill-nothing")).toBeNull();
      vi.useRealTimers();
      view.unmount();
      resetTauriMock();
    }
  });

  it("a line that fits the closed window asks for no more room", async () => {
    await renderPill(note);
    await emitEvent("pill:visibility", true);
    await flushAsync();
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    await emitEvent("recording:state", makeRecordingState({ active: false, recordingId: null, sourceApp: null, mode: null }));
    await emitEvent("pill:visibility", false);
    await emitEvent("pill:nothing", "Nothing was recorded: your computer gave only silence. Allow EchoLedger in System Settings.");
    await flushAsync();
    expect(screen.getByTestId("pill-nothing")).toBeInTheDocument();
    expect(callsOf("pill_expanded").filter((c) => (c as { warning?: boolean }).warning), "jsdom lays nothing out: it fits").toEqual([]);
    vi.useRealTimers();
  });

  it("a line taller than the closed window (the longer one in Urdu, three lines) gets the warning's room until it goes", async () => {
    const tall = vi.spyOn(HTMLElement.prototype, "getBoundingClientRect").mockImplementation(function (this: HTMLElement) {
      const bottom = this.dataset.testid === "pill-nothing" ? 104 : 40;
      return { x: 0, y: 0, top: 0, left: 0, bottom, right: 300, width: 300, height: bottom, toJSON: () => ({}) } as DOMRect;
    });
    const height = window.innerHeight;
    Object.defineProperty(window, "innerHeight", { configurable: true, value: 84 });
    try {
      await renderPill(note);
      await emitEvent("pill:visibility", true);
      await flushAsync();
      vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
      await emitEvent("recording:state", makeRecordingState({ active: false, recordingId: null, sourceApp: null, mode: null }));
      await emitEvent("pill:visibility", false);
      await emitEvent("pill:nothing", "کچھ ریکارڈ نہیں ہوا: آپ کے کمپیوٹر نے صرف خاموشی دی۔ System Settings میں EchoLedger کو اجازت دیں۔");
      await flushAsync();
      expect(callsOf("pill_expanded").at(-1)).toEqual({ expanded: false, warning: true });
      await act(async () => {
        await vi.advanceTimersByTimeAsync(8_100);
      });
      expect(callsOf("pill_expanded").at(-1), "given back when it goes").toEqual({ expanded: false, warning: false });
      vi.useRealTimers();
    } finally {
      tall.mockRestore();
      Object.defineProperty(window, "innerHeight", { configurable: true, value: height });
    }
  });

  it("the same line said again within its 8 s stays its whole 8 s from then", async () => {
    const line = "Nothing was recorded: no sound came in. Check the microphone.";
    await renderPill(note);
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    await emitEvent("recording:state", makeRecordingState({ active: false, recordingId: null }));
    await emitEvent("pill:visibility", false);
    await emitEvent("pill:nothing", line);
    await act(async () => {
      await vi.advanceTimersByTimeAsync(6_000);
    });
    await emitEvent("pill:nothing", line);
    await act(async () => {
      await vi.advanceTimersByTimeAsync(7_000);
    });
    expect(screen.getByTestId("pill-nothing"), "13 s after the first, 7 s after the second").toBeInTheDocument();
    await act(async () => {
      await vi.advanceTimersByTimeAsync(1_100);
    });
    expect(screen.queryByTestId("pill-nothing")).toBeNull();
    vi.useRealTimers();
  });

  it("a next recording takes the pill at once, even while it says nothing was recorded", async () => {
    await renderPill(note);
    await emitEvent("recording:state", makeRecordingState({ active: false, recordingId: null }));
    await emitEvent("pill:visibility", false);
    await emitEvent("pill:nothing", "Nothing was recorded: no sound came in. Check the microphone.");
    expect(screen.getByTestId("pill-nothing")).toBeInTheDocument();
    await emitEvent("recording:state", call);
    await emitEvent("pill:visibility", true);
    expect(screen.queryByTestId("pill-nothing")).toBeNull();
    expect(screen.getAllByTestId("recording-pill")).toHaveLength(1);
  });

  it("Stop, Stop and delete and Quit close the pill with no stopped line (the person ended it)", async () => {
    for (const end of ["stop", "quit"] as const) {
      const view = await renderPill(note);
      if (end === "stop") {
        respond("recording_state", makeRecordingState({ active: false }));
        fireEvent.click(button("Stop recording"));
        await flushAsync();
      } else {
        await emitEvent("pill:visibility", false);
        await emitEvent("recording:state", makeRecordingState({ active: false }));
      }
      expect(pill(), end).not.toBeInTheDocument();
      expect(stoppedLine(), end).not.toBeInTheDocument();
      view.unmount();
    }
  });
});

describe("the pill opens towards the middle of the screen", () => {
  beforeEach(() => {
    resetTauriMock();
    setWindowLabel("pill");
    vi.stubGlobal("ResizeObserver", NoopResizeObserver);
    respondAll({ overlay_set_hit_regions: undefined, pill_anchor: { up: true, side: "right" }, pill_expanded: { up: true, side: "right" } });
  });
  afterEach(() => vi.unstubAllGlobals());

  it("a pill low on the screen near its right edge sits at its window's bottom right from the start, so opening never moves it", async () => {
    await renderPill();
    await flushAsync();
    const root = document.querySelector(".pill-root")!;
    expect(callsOf("pill_anchor").length, "asked where it is drawn as soon as it shows").toBeGreaterThan(0);
    expect(root, "at its window's bottom, against the right").toHaveClass("pill-root--up", "pill-root--right");
    fireEvent.click(screen.getByTestId("pill-choice"));
    await flushAsync();
    expect(screen.getByRole("menu")).toBeInTheDocument();
    expect(callsOf("pill_expanded")[0]).toEqual({ expanded: true, warning: false });
    expect(root, "the window grew upwards around it: the menu over it").toHaveClass("pill-root--up", "pill-root--right");
    fireEvent.click(screen.getByTestId("pill-choice"));
    await flushAsync();
    expect(root, "closed again, still where it was").toHaveClass("pill-root--up", "pill-root--right");
    await emitEvent("pill:anchor", { up: false, side: "left" });
    expect(root, "dropped at the top left: drawn there").not.toHaveClass("pill-root--up");
    expect(root).toHaveClass("pill-root--left");
  });

  it("the new look asks where it opens when the pointer comes onto it, and grows towards the middle", async () => {
    respondAll({ ui_flags: { ui_flags: { "ui_v2.recording_controls": true } }, window_ready: null });
    await renderPill();
    await emitEvent("pill:visibility", true);
    await flushAsync();
    const pillV2 = await screen.findByTestId("recording-pill-v2");
    const asked = callsOf("pill_anchor").length;
    fireEvent.pointerEnter(pillV2);
    await flushAsync();
    expect(callsOf("pill_anchor"), "asked again as the pointer comes onto it").toHaveLength(asked + 1);
    const stack = document.querySelector(".el-pill-stack")!;
    expect(stack, "at the right edge it grows to the left").toHaveClass("el-pill-stack--right");
    expect(stack, "low on the screen: at its window's bottom from the start, what opens goes over it").toHaveClass("el-pill-stack--up");
    fireEvent.click(screen.getByRole("button", { name: /Show the controls$/ }));
    await flushAsync();
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    await flushAsync();
    expect(screen.getByRole("menu")).toBeInTheDocument();
    expect(stack).toHaveClass("el-pill-stack--up");
    expect(document.querySelector(".pill-root")).toHaveClass("pill-root--up");
  });
});

describe("one layout for every recording (the new look)", () => {
  beforeEach(() => {
    resetTauriMock();
    setWindowLabel("pill");
    vi.stubGlobal("ResizeObserver", NoopResizeObserver);
    document.documentElement.dataset.platform = "macos";
    respondAll({
      overlay_set_hit_regions: undefined, pill_expanded: undefined, window_ready: null,
      ui_flags: { ui_flags: { "ui_v2.recording_controls": true } },
      get_settings: { shortcuts: { toggle_saving: "CommandOrControl+Alt+Shift+R", capture_screen: "CommandOrControl+Alt+Shift+M", toggle_captions: "CommandOrControl+Shift+Space" } },
    });
  });
  afterEach(() => {
    vi.unstubAllGlobals();
    delete document.documentElement.dataset.platform;
  });

  it("gives any warning row the warning's room, so the Urdu pill and the shadows fit (PILL-07)", async () => {
    const noSystemAudio = [{ kind: "system_audio" as const, sentence: "System audio is off for EchoLedger: a recording will have your voice, not the other side of the call." }];
    await renderPill(makeRecordingState({ missing: noSystemAudio }));
    await emitEvent("pill:visibility", true);
    await flushAsync();
    expect(screen.getByTestId("missing-permission")).toBeInTheDocument();
    await waitFor(() => expect(callsOf("pill_expanded").at(-1)).toEqual({ expanded: false, warning: true }));
  });

  it("names the person and the app, and every control says its key from Settings", async () => {
    await renderPill(makeRecordingState({ sourceApp: "whatsapp", callerName: "Muneeb", elapsedMs: 100_000 }));
    await emitEvent("pill:visibility", true);
    await flushAsync();
    const summary = await screen.findByRole("button", { name: /Show the controls$/ });
    expect(summary).toHaveTextContent("1:40Muneeb · WhatsApp");
    fireEvent.click(summary);
    await flushAsync();
    expect(screen.getByRole("button", { name: "Stop and save" })).toHaveAttribute("data-tip", "Stop and save (⌥⇧⌘R)");
    expect(screen.getByRole("button", { name: "Capture screen now" })).toHaveAttribute("data-tip", "Capture screen now (⌥⇧⌘M)");
    expect(screen.getByRole("button", { name: "Turn captions on" })).toHaveAttribute("data-tip", "Turn captions on (⇧⌘Space)");
  });

  it("writes the keys in a Mac's symbols even when its page hears it is on a Mac only after it opened", async () => {
    delete document.documentElement.dataset.platform;
    respondAll({ window_appearance: { material: "none", accent: null, platform: "macos" } });
    respond("get_settings", makeSettings({ shortcuts: { toggle_saving: "Control+Alt+Super+R", capture_screen: "Control+Alt+Super+M", toggle_captions: "CommandOrControl+Shift+Space" } }));
    await renderPill(makeRecordingState({ sourceApp: "whatsapp", elapsedMs: 100_000 }));
    await emitEvent("pill:visibility", true);
    await flushAsync();
    fireEvent.click(await screen.findByRole("button", { name: /Show the controls$/ }));
    await flushAsync();
    expect(screen.getByRole("button", { name: "Stop and save" })).toHaveAttribute("data-tip", "Stop and save (⌃⌥⌘R)");
    expect(screen.getByRole("button", { name: "Capture screen now" })).toHaveAttribute("data-tip", "Capture screen now (⌃⌥⌘M)");
  });

  it("writes Windows keys in the menu form, as every other menu does, not Settings' spaced form", async () => {
    document.documentElement.dataset.platform = "windows";
    respondAll({ window_appearance: { material: "none", accent: null, platform: "windows" } });
    await renderPill(makeRecordingState({ sourceApp: "whatsapp", elapsedMs: 100_000 }));
    await emitEvent("pill:visibility", true);
    await flushAsync();
    fireEvent.click(await screen.findByRole("button", { name: /Show the controls$/ }));
    await flushAsync();
    expect(screen.getByRole("button", { name: "Stop and save" })).toHaveAttribute("data-tip", "Stop and save (Ctrl+Alt+Shift+R)");
    expect(screen.getByRole("button", { name: "Turn captions on" })).toHaveAttribute("data-tip", "Turn captions on (Ctrl+Shift+Space)");
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    await flushAsync();
    expect(screen.getByRole("menuitem", { name: /Capture screen now/ })).toHaveTextContent("Ctrl+Alt+Shift+M");
    expect(document.body.textContent).not.toContain("Ctrl + ");
  });

  // With the flag More has Show in screen shares › in its place (below).
  describe("Hide from screen shares, without ca_privacy_v2", () => {
    keepsFlagsAsSet(["ca_privacy_v2"]);

    it("Hide from screen shares runs on the pill's own command, and a failure is said on the pill", async () => {
      respondAll({ pill_hide_from_shares: undefined });
      await renderPill(makeRecordingState({ sourceApp: "whatsapp" }));
      await emitEvent("pill:visibility", true);
      await flushAsync();
      fireEvent.click(await screen.findByRole("button", { name: /Show the controls$/ }));
      await flushAsync();
      fireEvent.click(screen.getByRole("button", { name: "More" }));
      await flushAsync();
      fireEvent.click(screen.getByRole("menuitem", { name: "Hide from screen shares" }));
      fireEvent.click(screen.getByRole("menuitemradio", { name: "For 15 minutes" }));
      await flushAsync();
      expect(callsOf("pill_hide_from_shares")).toEqual([{ choice: { kind: "minutes15" } }]);
      fail("pill_hide_from_shares", "Could not hide the window.");
      fireEvent.click(await screen.findByRole("button", { name: /Show the controls$/ }));
      await flushAsync();
      fireEvent.click(screen.getByRole("button", { name: "More" }));
      await flushAsync();
      fireEvent.click(screen.getByRole("menuitem", { name: "Hide from screen shares" }));
      fireEvent.click(screen.getByRole("menuitemradio", { name: "Until I quit" }));
      await flushAsync();
      expect(screen.getByTestId("recording-pill-v2")).toHaveTextContent("Couldn't hide from screen shares");
      expect(screen.getByTestId("recording-pill-v2")).not.toHaveTextContent("Could not hide the window.");
    });

    it("a failed Stop hiding says the main window could not be shown in shares again", async () => {
      respondAll({ get_settings: makeSettings({ mainShareHide: { until: { kind: "until_off" }, sinceMs: 0 } }) });
      fail("pill_hide_from_shares", "Could not show the window.");
      await renderPill(makeRecordingState({ sourceApp: "whatsapp" }));
      await emitEvent("pill:visibility", true);
      await flushAsync();
      fireEvent.click(await screen.findByRole("button", { name: /Show the controls$/ }));
      await flushAsync();
      fireEvent.click(screen.getByRole("button", { name: "More" }));
      await flushAsync();
      fireEvent.click(screen.getByRole("menuitem", { name: "Hide from screen shares" }));
      fireEvent.click(screen.getByRole("menuitem", { name: "Stop hiding" }));
      await flushAsync();
      expect(callsOf("pill_hide_from_shares")).toEqual([{ choice: null }]);
      expect(screen.getByTestId("recording-pill-v2")).toHaveTextContent("Couldn't show in screen shares");
      expect(screen.getByTestId("recording-pill-v2")).not.toHaveTextContent("Couldn't hide from screen shares");
    });
  });

  describe("Show in screen shares, with ca_privacy_v2", () => {
    afterEach(() => {
      localStorage.removeItem(KEPT_LANGUAGE_KEY);
      resetLanguageForTests();
    });
    const english = (words: string) => words;
    const urdu = (words: string) => {
      const line = (UR as Record<string, string>)[words];
      expect(line, `"${words}" in Urdu`).toMatch(/[\u0600-\u06FF]/);
      return line;
    };

    /** A pill whose menu has the main window private and the captions shown. */
    async function newPill() {
      const open = { open: true, held: true };
      respondAll({
        privacy_share_windows: { line: "Unticked windows are private", names: true, windows: [
          { which: "main", shown: false, ...open }, { which: "pill", shown: false, ...open }, { which: "captions", shown: true, ...open }, { which: "card", shown: false, open: false, held: true },
        ] },
        pill_share_window: undefined,
      });
      await renderPill(makeRecordingState({ sourceApp: "whatsapp" }));
      await emitEvent("pill:visibility", true);
      await flushAsync();
    }

    /** More › Show in screen shares › a window, by the words the pill shows (`say`). */
    async function pick(name: string, say: (words: string) => string = english) {
      fireEvent.click(await screen.findByRole("button", { name: new RegExp(`${say("Show the controls")}$`) }));
      await flushAsync();
      fireEvent.click(screen.getByRole("button", { name: say("More") }));
      await flushAsync();
      expect(screen.queryByRole("menuitem", { name: say("Hide from screen shares") })).toBeNull();
      fireEvent.click(screen.getByRole("menuitem", { name: say("Show in screen shares") }));
      fireEvent.click(screen.getByRole("menuitemcheckbox", { name: say(name) }));
      await flushAsync();
    }

    it("a pick is the core's own for that window, never the timed hide's command", async () => {
      await newPill();
      await pick("Main window");
      expect(callsOf("pill_share_window")).toEqual([{ which: "main" }]);
      expect(callsOf("pill_hide_from_shares")).toHaveLength(0);
    });

    it.each([["English", english], ["Urdu", urdu]] as const)("a pick that failed says what didn't happen, in %s: a private window couldn't be shown, a shown one couldn't be hidden", async (language, say) => {
      if (language === "Urdu") {
        resetLanguageForTests(UR as Record<string, string>);
        // The main window speaks Urdu, as kept on this computer: the pill's words follow it.
        localStorage.setItem(KEPT_LANGUAGE_KEY, JSON.stringify({ on: true, account: "ur" }));
      }
      await newPill();
      fail("pill_share_window", "Could not set the window's flag.");
      const pill = screen.getByTestId("recording-pill-v2");
      await pick("Main window", say);
      expect(callsOf("pill_share_window").at(-1)).toEqual({ which: "main" });
      expect(pill).toHaveTextContent(say("Couldn't show in screen shares"));
      expect(pill).not.toHaveTextContent(say("Couldn't hide from screen shares"));
      await pick("Captions", say);
      expect(callsOf("pill_share_window").at(-1)).toEqual({ which: "captions" });
      expect(pill).toHaveTextContent(say("Couldn't hide from screen shares"));
      expect(pill).not.toHaveTextContent(say("Couldn't show in screen shares"));
      expect(pill, "never the core's own words").not.toHaveTextContent("Could not set the window's flag.");
    });
  });

  it("the share menu's tick follows the main window's hiding: 15 minutes, 1 hour, until quit or off, else another time", () => {
    const at = (minutes: number) => ({ until: { kind: "at" as const, at_ms: 1_000 + minutes * 60_000 }, sinceMs: 1_000 });
    expect(shareHideOf(null)).toBeNull();
    expect(shareHideOf(undefined)).toBeNull();
    expect(shareHideOf(at(15))).toBe("minutes15");
    expect(shareHideOf(at(60))).toBe("hour1");
    expect(shareHideOf(at(45)), "a time only Settings offers").toBe("other");
    expect(shareHideOf({ until: { kind: "call_ends" }, sinceMs: 0 })).toBe("other");
    expect(shareHideOf({ until: { kind: "until_quit" }, sinceMs: 0 })).toBe("until_quit");
    expect(shareHideOf({ until: { kind: "until_off" }, sinceMs: 0 })).toBe("until_off");
  });

  it("a failed control is one calm line on the pill with Retry, never the core's own words", async () => {
    fail("pause_recording", "Os { code: 5, kind: PermissionDenied }");
    await renderPill(makeRecordingState({ sourceApp: "whatsapp" }));
    await emitEvent("pill:visibility", true);
    await flushAsync();
    fireEvent.click(await screen.findByRole("button", { name: /Show the controls$/ }));
    await flushAsync();
    fireEvent.click(screen.getByRole("button", { name: "Pause recording" }));
    await flushAsync();
    const pill = screen.getByTestId("recording-pill-v2");
    expect(pill).toHaveTextContent("Couldn't pause");
    expect(pill).not.toHaveTextContent("PermissionDenied");
    respond("pause_recording", undefined);
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    await flushAsync();
    expect(callsOf("pause_recording")).toHaveLength(2);
    expect(screen.queryByRole("button", { name: "Try again" })).toBeNull();
    expect(pill).not.toHaveTextContent("Couldn't pause");
  });

  it("automatic slides that didn't change say so in their own line, with Retry, never as a failed capture", async () => {
    fail("screens_set_automatic", "settings: disk full");
    await renderPill(makeRecordingState({ sourceApp: "zoom", screens: { on: true, reason: null, count: 3 } }));
    await emitEvent("pill:visibility", true);
    await flushAsync();
    fireEvent.click(await screen.findByRole("button", { name: /Show the controls$/ }));
    await flushAsync();
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    await flushAsync();
    fireEvent.click(screen.getByRole("menuitemcheckbox", { name: "Capture slides automatically" }));
    await flushAsync();
    const pill = screen.getByTestId("recording-pill-v2");
    expect(pill).toHaveTextContent("Couldn't change automatic slides");
    expect(pill).not.toHaveTextContent("Couldn't capture the screen");
    expect(pill).not.toHaveTextContent("disk full");
    respond("screens_set_automatic", makeRecordingState({ sourceApp: "zoom", screens: { on: true, reason: null, count: 3 } }));
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    await flushAsync();
    expect(callsOf("screens_set_automatic")).toEqual([{ on: false }, { on: false }]);
    expect(pill).not.toHaveTextContent("Couldn't change automatic slides");
  });

  it("a lost device is said on the pill in the core's calm words, with no button (it is reopened on its own)", async () => {
    await renderPill(makeRecordingState({ sourceApp: "whatsapp", deviceNote: { text: "No microphone: recording the other side only.", warning: true } }));
    await emitEvent("pill:visibility", true);
    await flushAsync();
    const summary = await screen.findByRole("button", { name: /Show the controls$/ });
    expect(summary).toHaveTextContent("No microphone: recording the other side only.");
    expect(screen.queryByRole("button", { name: "Try again" })).toBeNull();
    await emitEvent("recording:state", makeRecordingState({ sourceApp: "whatsapp", deviceNote: null }));
    await flushAsync();
    expect(summary).not.toHaveTextContent("No microphone");
    expect(summary).toHaveTextContent("WhatsApp");
  });

  it("no sound coming in at all is said on the pill in a few words, the whole sentence on hover and for screen readers", async () => {
    // A Mac that recorded 0 bytes for 40 s; the line must fit the closed pill (its name's room).
    const note = { text: "No sound is coming in. Check the microphone.", short: "No sound coming in", warning: true };
    await renderPill(makeRecordingState({ mode: "mic_note", deviceNote: note }));
    await emitEvent("pill:visibility", true);
    await flushAsync();
    const summary = await screen.findByRole("button", { name: /No sound is coming in\. Check the microphone\./ });
    expect(summary).toHaveTextContent("No sound coming in");
    expect(summary.querySelector(".el-pill__name--problem")).toHaveAttribute("title", "No sound is coming in. Check the microphone.");
    expect(screen.queryByRole("button", { name: "Try again" })).toBeNull();
  });

  it("a microphone that gives no sound while the other side is recorded is said with what to do, and goes when sound comes", async () => {
    const text = "Your microphone gives no sound: your voice is not recorded. Choose your real microphone in Settings.";
    const live = (deviceNote: object | null) => makeRecordingState({ mode: "call", sourceApp: "whatsapp", deviceNote } as never);
    await renderPill(live({ text, short: "Check mic", warning: true, device: "mic" }));
    await emitEvent("pill:visibility", true);
    await flushAsync();
    const summary = await screen.findByRole("button", { name: /Your microphone gives no sound: .* Choose your real microphone in Settings\./ });
    expect(summary).toHaveTextContent("Check mic");
    expect(summary.querySelector(".el-pill__name--problem")).toHaveAttribute("title", text);
    await emitEvent("recording:state", live(null));
    await flushAsync();
    expect(summary).not.toHaveTextContent("Check mic");
    expect(summary).toHaveTextContent("WhatsApp");
  });

  it("not hearing the other side is one calm line on the pill until it is heard again", async () => {
    await renderPill(makeRecordingState({ sourceApp: "whatsapp" }));
    await emitEvent("pill:visibility", true);
    await flushAsync();
    await emitEvent("capture:far_side", { silent: true, seconds: 30 });
    await flushAsync();
    const summary = await screen.findByRole("button", { name: /Show the controls$/ });
    expect(summary).toHaveTextContent("Not hearing the other side");
    await emitEvent("capture:far_side", { silent: false, seconds: 0 });
    await flushAsync();
    expect(summary).not.toHaveTextContent("Not hearing the other side");
  });

  it("the one-line start banner fits the closed pill window: it never asks for the open size", async () => {
    await renderPill(makeRecordingState({ sourceApp: "whatsapp", startBanner: true }));
    await emitEvent("pill:visibility", true);
    await flushAsync();
    expect(screen.getByTestId("start-banner")).toBeInTheDocument();
    expect(callsOf("pill_expanded").filter((c) => (c as { expanded: boolean }).expanded)).toEqual([]);
  });

  it("Stop and save says Saving… on the pill until the recording is kept, then it closes", async () => {
    let finish: (value: unknown) => void = () => undefined;
    respondWith("stop_recording", () => new Promise((resolve) => (finish = resolve)));
    await renderPill(makeRecordingState({ sourceApp: "zoom" }));
    await emitEvent("pill:visibility", true);
    await flushAsync();
    fireEvent.click(await screen.findByRole("button", { name: /Show the controls$/ }));
    await flushAsync();
    fireEvent.click(screen.getByRole("button", { name: "Stop and save" }));
    await flushAsync();
    expect(screen.getByTestId("recording-pill-v2")).toHaveTextContent("Saving…");
    expect(screen.queryByRole("button", { name: "Stop and save" }), "nothing to press twice").toBeNull();
    respond("recording_state", makeRecordingState({ active: false }));
    await act(async () => finish(makeStatus()));
    await flushAsync();
    expect(screen.queryByTestId("recording-pill-v2")).toBeNull();
  });

  it("a voice note follows the same layout, named Voice note", async () => {
    await renderPill(makeRecordingState({ sourceApp: "voice_note", mode: "mic_note", callerName: null, elapsedMs: 12_000 }));
    await emitEvent("pill:visibility", true);
    await flushAsync();
    const summary = await screen.findByRole("button", { name: /Show the controls$/ });
    expect(summary).toHaveTextContent("0:12Voice note");
    fireEvent.click(summary);
    await flushAsync();
    expect([...document.querySelectorAll("#el-pill-controls button")].map((b) => b.getAttribute("aria-label"))).toEqual(["Pause recording", "Stop and save", "More"]);
  });
});

describe("Capture screen now's own sentences", () => {
  it("are the core's, word for word, so the new look says them as they are", async () => {
    const { readFileSync } = await import("node:fs");
    const { dirname, join } = await import("node:path");
    const { fileURLToPath } = await import("node:url");
    const core = join(dirname(fileURLToPath(import.meta.url)), "../../../src-tauri/src");
    const rust = readFileSync(join(core, "actions.rs"), "utf8") + readFileSync(join(core, "screens/mod.rs"), "utf8");
    for (const words of SCREEN_PRESS_WORDS) expect(rust, words).toContain(`"${words}"`);
    const said = [...readFileSync(join(core, "screens/mod.rs"), "utf8").matchAll(/HoldReason::\w+ => "([^"]+)"/g)].map((m) => m[1]);
    expect(said.length).toBeGreaterThan(2);
    expect(said.filter((w) => !SCREEN_PRESS_WORDS.includes(w)), "every hold's sentence is listed").toEqual([]);
  });
});

describe("the pill and a full storage (STO-C)", () => {
  beforeEach(() => {
    resetTauriMock();
    setWindowLabel("pill");
    vi.stubGlobal("ResizeObserver", NoopResizeObserver);
    respondAll({ overlay_set_hit_regions: undefined, pill_moved: undefined, pill_expanded: undefined, storage_open_free_up: undefined });
  });
  afterEach(() => vi.unstubAllGlobals());

  it("while recording at urgent or full it says so", async () => {
    await renderPill(makeRecordingState({ storage: "urgent" }));
    expect(screen.getByTestId("pill-storage")).toHaveTextContent("Storage almost full");
    await emitEvent("recording:state", makeRecordingState({ storage: "full" }));
    expect(screen.getByTestId("pill-storage")).toHaveTextContent("Storage full");
    await emitEvent("recording:state", makeRecordingState({ storage: null }));
    expect(screen.queryByTestId("pill-storage")).toBeNull();
  });

  it("a call not recorded for full storage: Not recorded · storage full, and Free up space opens the sheet", async () => {
    await renderPill(makeRecordingState({ active: false }));
    expect(screen.queryByTestId("pill-blocked")).toBeNull();
    await emitEvent("pill:blocked", {});
    await emitEvent("pill:visibility", true);
    const blocked = screen.getByTestId("pill-blocked");
    expect(blocked).toHaveTextContent("Not recorded · storage full");
    fireEvent.click(within(blocked).getByRole("button", { name: "Free up space" }));
    await act(flushAsync);
    expect(callsOf("storage_open_free_up")).toHaveLength(1);
    await emitEvent("pill:visibility", false);
    expect(screen.queryByTestId("pill-blocked")).toBeNull();
  });
});

describe("the Live Assist button on a call's pill", () => {
  beforeEach(() => {
    resetTauriMock();
    setWindowLabel("pill");
    respondAll({ ui_flags: { ui_flags: { "ui_v2.recording_controls": true } }, window_ready: null, pill_anchor: null });
  });
  const call = makeRecordingState({ recordingId: "call-1", mode: "call", sourceApp: "whatsapp", assistButton: true });
  const shown = async (state: RecordingState) => {
    await renderPill(state);
    await emitEvent("pill:visibility", true);
    await flushAsync();
    return screen.findByRole("button", { name: oldNameNow("Live Assist") });
  };

  it("shows for a call while Live Assist is on for the person, and one click asks the core for the card", async () => {
    respond("assist_open", undefined);
    fireEvent.click(await shown(call));
    await flushAsync();
    expect(callsOf("assist_open")).toHaveLength(1);
    expect(screen.queryByText(oldNameNow("Live Assist didn't start"))).toBeNull();
  });

  it("is not there for a voice note, nor when the core says Live Assist isn't on for the person", async () => {
    await renderPill(makeRecordingState({ recordingId: "call-1", mode: "call", sourceApp: "whatsapp", assistButton: false }));
    await emitEvent("pill:visibility", true);
    await flushAsync();
    expect(await screen.findByTestId("recording-pill-v2")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: oldNameNow("Live Assist") })).toBeNull();
    await emitEvent("recording:state", makeRecordingState({ recordingId: "note-1", mode: "mic_note", sourceApp: "voice_note", assistButton: true }));
    expect(screen.queryByRole("button", { name: oldNameNow("Live Assist") })).toBeNull();
  });

  it("a plan without Live Assist says the plan's own sentence under the pill with no Retry; a session asking on the card is no failure", async () => {
    const sentence = "Live Assist is in the Pro plan. Open Settings → Account → Plan & usage to ask for it.";
    respondWith("assist_open", () => Promise.reject({ code: "assist_plan", text: sentence, message: sentence }));
    fireEvent.click(await shown(call));
    await flushAsync();
    const face = screen.getByTestId("recording-pill-v2").querySelector(".el-pill__summary")!;
    const before = face.textContent;
    expect(screen.getByTestId("pill-problem")).toHaveTextContent(sentence);
    expect(face.textContent, "the face as it was: the button stays under the pointer").toBe(before);
    expect(screen.queryByRole("button", { name: "Try again" }), "a press again won't change the plan").toBeNull();
    // Its short row fits the closed window: the window never grows, so the captions and the card never move.
    expect(callsOf("pill_expanded").filter((c) => c.warning === true)).toEqual([]);
    // Another start under way, or this one stopped while it waited for the server's busy minute: nothing failed.
    for (const code of ["session_active", "assist_starting", "assist_start_stopped"]) {
      respondWith("assist_open", () => Promise.reject({ code, text: "x", message: "x" }));
      fireEvent.click(screen.getByRole("button", { name: oldNameNow("Live Assist") }));
      await flushAsync();
      expect(screen.queryByTestId("pill-problem"), code).toBeNull();
    }
    // Anything else: it didn't start, and Retry (in its row) tries again.
    fail("assist_open", "relay unavailable");
    fireEvent.click(screen.getByRole("button", { name: oldNameNow("Live Assist") }));
    await flushAsync();
    expect(screen.getByTestId("pill-problem")).toHaveTextContent(oldNameNow("Live Assist didn't start"));
    expect(face.textContent).toBe(before);
    expect(within(screen.getByTestId("pill-problem")).getByRole("button", { name: "Try again" })).toBeInTheDocument();
  });

  it("the other side not heard is said in the face: the window never grows and the windows around the pill never move", async () => {
    await shown(call);
    const before = callsOf("pill_expanded").length;
    await emitEvent("capture:far_side", { silent: true, seconds: 30 });
    await flushAsync();
    const face = screen.getByTestId("recording-pill-v2").querySelector(".el-pill__summary")!;
    expect(face.querySelector(".el-pill__status:not(.el-pill__sizer)")).toHaveTextContent("No sound");
    expect(face).toHaveAttribute("data-tip", "Not hearing the other side");
    expect(screen.queryByTestId("pill-problem")).toBeNull();
    expect(callsOf("pill_expanded").slice(before), "no resize, no restack").toEqual([]);
  });

  it("the core's device line says which device: the microphone's Check mic, this computer's sound No sound", async () => {
    await shown(call);
    const status = () => screen.getByTestId("recording-pill-v2").querySelector(".el-pill__summary .el-pill__status:not(.el-pill__sizer)");
    for (const [deviceNote, word] of [
      [{ text: "No computer sound: recording your voice only.", warning: true, device: "sound" }, "No sound"],
      [{ text: "No sound devices: nothing is recorded until one returns.", warning: true, device: "sound" }, "No sound"],
      [{ text: "No microphone: recording the other side only.", warning: true, device: "mic" }, "Check mic"],
    ] as const) {
      await emitEvent("recording:state", { ...call, deviceNote });
      expect(status(), deviceNote.text).toHaveTextContent(word);
      expect(screen.getByTestId("recording-pill-v2").querySelector(".el-pill__summary")).toHaveAttribute("data-tip", deviceNote.text);
    }
  });

  it("More › Get help on this call goes the button's way: the card, or Live Assist on this call", async () => {
    respond("assist_open", undefined);
    await shown(makeRecordingState({ recordingId: "call-1", mode: "call", sourceApp: "whatsapp", assistButton: true, assistHelp: true }));
    fireEvent.click(screen.getByTestId("recording-pill-v2").querySelector(".el-pill__summary")!);
    await flushAsync();
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    await flushAsync();
    fireEvent.click(screen.getByRole("menuitem", { name: "Get help on this call" }));
    await flushAsync();
    expect(callsOf("assist_open")).toHaveLength(1);
    expect(callsOf("assist_start")).toHaveLength(0);
  });

  it("busy while its click is on its way or the captions' start runs: a second click asks the core nothing", async () => {
    let answer: () => void = () => undefined;
    respondWith("assist_open", () => new Promise<void>((done) => { answer = done; }));
    const button = await shown(call);
    fireEvent.click(button);
    await flushAsync();
    expect(button).toHaveAttribute("aria-busy", "true");
    fireEvent.click(button);
    await flushAsync();
    expect(callsOf("assist_open")).toHaveLength(1);
    await act(async () => { answer(); });
    await flushAsync();
    expect(button).not.toHaveAttribute("aria-busy");
    await emitEvent("recording:state", { ...call, assistStarting: true });
    expect(screen.getByRole("button", { name: oldNameNow("Live Assist") })).toHaveAttribute("aria-busy", "true");
  });
});

describe("their voice following the device the call app plays on (Windows 10)", () => {
  beforeEach(() => {
    resetTauriMock();
    setWindowLabel("pill");
    vi.stubGlobal("ResizeObserver", NoopResizeObserver);
  });
  afterEach(() => {
    vi.unstubAllGlobals();
  });
  const followed = { text: "Now using Headset (Jabra Evolve2) for their voice", warning: false, followed: true, name: "Headset (Jabra Evolve2)" };
  const moved = { text: "Sound output changed to Speakers. Still recording.", warning: false };
  const call = (over: Partial<RecordingState> = {}) => makeRecordingState({ recordingId: "call-1", mode: "call", sourceApp: "whatsapp", ...over });

  it("the classic pill says it in its tray with the sound icon, the name its own piece; any other news as before", async () => {
    respondAll({ overlay_set_hit_regions: undefined, pill_expanded: undefined });
    await renderPill(call({ deviceNote: followed }));
    await emitEvent("pill:visibility", true);
    const tray = screen.getByTestId("device-notice");
    expect(tray).toHaveClass("note");
    expect(tray).toHaveAttribute("role", "status");
    expect(tray).toHaveTextContent(followed.text);
    expect(tray.querySelector("bdi")).toHaveTextContent(followed.name);
    expect(tray.querySelector(".mark-text")).toHaveAttribute("dir", "ltr");
    expect(tray.querySelector("svg path")?.getAttribute("d"), "the sound icon").toBe("M2 10v3");
    await emitEvent("recording:state", call({ deviceNote: moved }));
    const before = screen.getByTestId("device-notice");
    expect(before).toHaveTextContent(moved.text);
    expect(before.querySelector("bdi")).toBeNull();
    expect(before.querySelector(".mark-text")?.hasAttribute("dir"), "the line as it was").toBe(false);
    expect(before.querySelector("svg path")?.getAttribute("d")).not.toBe("M2 10v3");
  });

  it("in Urdu the classic tray reads right to left, its icon at the start, with room at both ends (it has no button)", async () => {
    respondAll({ overlay_set_hit_regions: undefined, pill_expanded: undefined });
    const urdu = { ...followed, text: "ان کی آواز اب \u2068Headset (Jabra Evolve2)\u2069 سے" };
    await renderPill(call({ deviceNote: urdu }));
    await emitEvent("pill:visibility", true);
    const tray = screen.getByTestId("device-notice");
    expect(tray).toHaveAttribute("dir", "rtl");
    expect(tray).toHaveAttribute("lang", "ur");
    expect(tray.firstElementChild?.tagName.toLowerCase(), "the icon first, at the right").toBe("svg");
    expect(tray.querySelector(".mark-text")).toHaveAttribute("dir", "rtl");
    expect(tray.querySelector("bdi")).toHaveTextContent(followed.name);
    expect(within(tray).queryByRole("button")).toBeNull();
    expect(tray).toHaveClass("mark-device");
    // An English line keeps the page's direction.
    await emitEvent("recording:state", call({ deviceNote: followed }));
    expect(screen.getByTestId("device-notice").hasAttribute("dir")).toBe(false);
    const { readFileSync } = await import("node:fs");
    const { dirname, join } = await import("node:path");
    const { fileURLToPath } = await import("node:url");
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "controls.css"), "utf8");
    // The other trays end with a button: this one has the same room at its end as at its start, either way round.
    expect(css).toContain("\n.mark-tray.mark-device { padding-inline: var(--space-3); }");
    expect(css.indexOf(".mark-tray.mark-device"), "after the tray's own padding").toBeGreaterThan(css.indexOf("padding: 0 4px 0 var(--space-3);"));
  });

  it("the new look says it in one quiet row under the pill while the core does; the window never grows for it", async () => {
    respondAll({ ui_flags: { ui_flags: { "ui_v2.recording_controls": true } }, window_ready: null, pill_anchor: null, overlay_set_hit_regions: undefined, pill_expanded: undefined });
    await renderPill(call());
    await emitEvent("pill:visibility", true);
    await flushAsync();
    expect(await screen.findByTestId("recording-pill-v2")).toBeInTheDocument();
    const sized = callsOf("pill_expanded").length;
    await emitEvent("recording:state", call({ deviceNote: followed }));
    const row = screen.getByTestId("pill-news");
    expect(row).toHaveTextContent(followed.text);
    expect(row.querySelector("bdi")).toHaveTextContent(followed.name);
    expect(screen.queryByTestId("pill-problem")).toBeNull();
    // The sound output's news stays out of the row (a changed microphone's is said there: the next describe).
    await emitEvent("recording:state", call({ deviceNote: moved }));
    expect(screen.queryByTestId("pill-news")).toBeNull();
    // A lost device's warning is the line while it lasts.
    await emitEvent("recording:state", call({ deviceNote: { text: "No computer sound: recording your voice only.", warning: true, device: "sound" } }));
    expect(screen.queryByTestId("pill-news")).toBeNull();
    await emitEvent("recording:state", call({ deviceNote: followed }));
    expect(screen.getByTestId("pill-news")).toBeInTheDocument();
    // Gone when the core's 3 s are over.
    await emitEvent("recording:state", call({ deviceNote: null }));
    expect(screen.queryByTestId("pill-news")).toBeNull();
    expect(callsOf("pill_expanded").slice(sized), "no resize, no restack").toEqual([]);
  });
});

describe("the new pill's passing line: a changed microphone, a Bluetooth one", () => {
  const micMoved = { text: "Microphone changed to AirPods Pro. Still recording.", warning: false };
  const call = (over: Partial<RecordingState> = {}) => makeRecordingState({ recordingId: "call-1", mode: "call", sourceApp: "whatsapp", ...over });
  const NO_SYSTEM_AUDIO = { kind: "system_audio" as const, sentence: "System audio is off for EchoLedger: a recording will have your voice, not the other side of the call." };
  const news = () => screen.queryByTestId("pill-news");
  beforeEach(() => {
    resetTauriMock();
    setWindowLabel("pill");
    vi.stubGlobal("ResizeObserver", NoopResizeObserver);
    respondAll({ ui_flags: { ui_flags: { "ui_v2.recording_controls": true } }, window_ready: null, pill_anchor: null, overlay_set_hit_regions: undefined, pill_expanded: undefined });
  });
  afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
    localStorage.removeItem(KEPT_LANGUAGE_KEY);
    resetLanguageForTests();
  });
  async function newPill(state: RecordingState) {
    await renderPill(state);
    await emitEvent("pill:visibility", true);
    await flushAsync();
    expect(await screen.findByTestId("recording-pill-v2")).toBeInTheDocument();
    // Rendered before the timers are faked (waitFor drains with a real setTimeout); the lines come after.
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
  }
  /** The row's icon is the microphone's (its first path, as the icon family draws it). */
  async function micIcon(row: HTMLElement) {
    const { LucideMicIcon } = await import("../../components/Icons");
    const { container } = render(<LucideMicIcon />);
    const d = container.querySelector("svg path")?.getAttribute("d");
    container.remove();
    return !!d && row.querySelector("svg path")?.getAttribute("d") === d;
  }

  it("a microphone that changed is said in one row for about 6 s, beside the microphone, never over an error", async () => {
    await newPill(call());
    await emitEvent("recording:state", call({ deviceNote: micMoved }));
    const row = news()!;
    expect(row).toHaveTextContent("Mic changed to AirPods Pro. Still recording.");
    expect(row.querySelector("bdi"), "the name its own piece, cut before the sentence").toHaveTextContent("AirPods Pro");
    expect(await micIcon(row)).toBe(true);
    expect(within(row).queryByRole("button"), "nothing to press").toBeNull();
    // An error while it shows: the error's line, not the news; the news back when the error goes, inside its 6 s.
    await emitEvent("recording:state", call({ deviceNote: micMoved, missing: [NO_SYSTEM_AUDIO] }));
    expect(news()).toBeNull();
    expect(screen.getByTestId("missing-permission")).toBeInTheDocument();
    await emitEvent("recording:state", call({ deviceNote: micMoved }));
    expect(news()).toBeInTheDocument();
    await act(async () => {
      await vi.advanceTimersByTimeAsync(6_100);
    });
    expect(news(), "gone after about 6 s, though the core keeps its line for 8 s").toBeNull();
    await emitEvent("recording:state", call({ deviceNote: micMoved, elapsedMs: 1_000 }));
    expect(news(), "the same line is said once").toBeNull();
    // The core lets it go; the next change is said again.
    await emitEvent("recording:state", call({ deviceNote: null }));
    await emitEvent("recording:state", call({ deviceNote: { text: "Microphone changed. Still recording.", warning: false } }));
    expect(news()).toHaveTextContent("Mic changed. Still recording.");
    // A microphone that is lost is a problem, said by the pill itself: never the passing row with it.
    await emitEvent("recording:state", call({ deviceNote: { text: "No microphone: recording the other side only.", warning: true, device: "mic" } }));
    expect(news()).toBeNull();
    expect(screen.getByTestId("recording-pill-v2")).toHaveTextContent("No microphone: recording the other side only.");
  });

  it("a Bluetooth microphone is said once, for about 6 s, in the row and not in the classic tray", async () => {
    await newPill(call({ bluetoothMic: false }));
    expect(news()).toBeNull();
    await emitEvent("recording:state", call({ bluetoothMic: true }));
    expect(news()).toHaveTextContent("Accuracy is lower with Bluetooth mics");
    expect(await micIcon(news()!)).toBe(true);
    expect(screen.queryByTestId("bluetooth-notice")).toBeNull();
    // Errors win while it lasts.
    await emitEvent("recording:state", call({ bluetoothMic: true, missing: [NO_SYSTEM_AUDIO] }));
    expect(news()).toBeNull();
    await emitEvent("recording:state", call({ bluetoothMic: true }));
    expect(news()).toBeInTheDocument();
    await act(async () => {
      await vi.advanceTimersByTimeAsync(6_100);
    });
    expect(news()).toBeNull();
    await emitEvent("recording:state", call({ bluetoothMic: true, elapsedMs: 70_000 }));
    expect(news(), "once per recording").toBeNull();
  });

  it("in Urdu both lines are Urdu, right to left, the microphone's name kept whole in its own piece", async () => {
    const ur = UR as Record<string, string>;
    resetLanguageForTests(ur);
    // The main window speaks Urdu, as kept on this computer: the pill's words follow it.
    localStorage.setItem(KEPT_LANGUAGE_KEY, JSON.stringify({ on: true, account: "ur" }));
    await newPill(call({ bluetoothMic: true }));
    expect(news()).toHaveTextContent(ur["Accuracy is lower with Bluetooth mics"]);
    expect(news()).toHaveAttribute("dir", "rtl");
    // It starts with the Latin "Bluetooth": still read right to left, never taken for a left-to-right line.
    expect(news()!.querySelector(".el-pill-news__text")).toHaveAttribute("dir", "rtl");
    expect(news()).toHaveAttribute("lang", "ur");
    await emitEvent("recording:state", call({ bluetoothMic: true, deviceNote: micMoved }));
    const row = news()!;
    expect(row.textContent).toBe(ur["Mic changed to :device. Still recording."].replace(":device", "AirPods Pro"));
    expect(row.querySelector("bdi")).toHaveTextContent("AirPods Pro");
    expect(row).toHaveAttribute("dir", "rtl");
  });
});
