import { beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { ALLOWED_BEFORE, CANNOT_TELL, OtherSideBanner, PERMISSION_KINDS, REOPEN, SWITCH_OFF_ON, PERMISSION_STEP, PermissionBanner, PermissionGuide, PermissionLossNotice, PermissionStep, accessOf } from "./Permissions";
import { MAC_STEPS, OnboardingView, STEPS, stepsFor } from "./OnboardingView";
import { RecordView } from "./RecordView";
import { MicrophonePage as MicrophoneCard } from "./CaptureSettings";
import { callsOf, emitEvent, fail, flushAsync, resetTauriMock, respond, respondAll } from "../../test/tauri";
import { makeRecording, makeRecordingState, makeSettings, makeStatus } from "../../test/fixtures";
import type { PermissionsStatus } from "../../lib/ipc";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const mac = (overrides: Partial<PermissionsStatus> = {}): PermissionsStatus => ({
  microphone: "allowed",
  systemAudio: "allowed",
  screen: "allowed",
  browserAutomation: false,
  platform: "macos",
  missing: [],
  lost: null,
  ...overrides,
});
const NO_SYSTEM = { kind: "system_audio" as const, sentence: "System audio is off for EchoLedger: a recording will have your voice, not the other side of the call." };

beforeEach(() => {
  resetTauriMock();
  respondAll({ open_privacy_settings: undefined, permission_notice_dismiss: undefined });
});

describe("a guided step per permission", () => {
  it("says what each is for and where it lives", () => {
    expect(PERMISSION_KINDS).toEqual(["microphone", "system_audio", "screen"]);
    expect(PERMISSION_STEP.microphone.forWhat).toMatch(/only the other side/);
    expect(PERMISSION_STEP.system_audio.forWhat).toMatch(/only your voice/);
    expect(PERMISSION_STEP.screen.forWhat).toMatch(/Recordings work without it/);
    expect(PERMISSION_STEP.system_audio.where).toContain("Screen & System Audio Recording");
  });

  it("explains the monthly question in plain words where screen recording is set up", () => {
    render(<PermissionStep kind="screen" permissions={mac({ screen: "denied" })} onChange={vi.fn()} />);
    expect(screen.getByTestId("permission-note")).toHaveTextContent(/about once a month/);
    expect(screen.getByTestId("permission-note")).toHaveTextContent(/recording goes on/);
  });

  it("asks macOS while it has not asked yet, and offers System Settings", async () => {
    respond("permission_request", mac({ microphone: "allowed" }));
    const onChange = vi.fn();
    render(<PermissionStep kind="microphone" permissions={mac({ microphone: "unknown" })} onChange={onChange} />);
    expect(screen.getByTestId("permission-state-microphone")).toHaveTextContent("Not asked yet");
    fireEvent.click(screen.getByRole("button", { name: "Allow" }));
    await flushAsync();
    expect(callsOf("permission_request")).toEqual([{ kind: "microphone" }]);
    expect(onChange).toHaveBeenCalledTimes(1);
    fireEvent.click(screen.getByRole("button", { name: "Open System Settings" }));
    expect(callsOf("open_privacy_settings")).toEqual([{ kind: "microphone" }]);
  });

  it("only offers System Settings once macOS has been told no", () => {
    render(<PermissionStep kind="system_audio" permissions={mac({ systemAudio: "denied" })} onChange={vi.fn()} />);
    expect(screen.getByTestId("permission-state-system_audio")).toHaveTextContent("Off");
    expect(screen.queryByRole("button", { name: "Allow" })).not.toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Open System Settings" })).toBeInTheDocument();
  });

  it("offers nothing when it is allowed", () => {
    render(<PermissionStep kind="microphone" permissions={mac()} onChange={vi.fn()} />);
    expect(screen.getByTestId("permission-state-microphone")).toHaveTextContent("Allowed");
    expect(screen.queryByRole("button")).not.toBeInTheDocument();
  });

  it("reads an older core's answer as not asked", () => {
    expect(accessOf({ microphone: "allowed", browserAutomation: false, platform: "macos" }, "system_audio")).toBe("unknown");
    expect(accessOf(null, "microphone")).toBe("unknown");
  });
});

describe("onboarding on a Mac", () => {
  const props = { onStatus: vi.fn(), onFinished: vi.fn(), notify: vi.fn() };
  const next = () => fireEvent.click(screen.getByRole("button", { name: "Continue" }));

  it("walks one step per permission; a PC keeps its one page", () => {
    expect(stepsFor("macos")).toEqual(MAC_STEPS);
    expect(stepsFor("windows")).toEqual(STEPS);
    expect(MAC_STEPS.slice(1, 4)).toEqual(["Microphone", "System audio", "Screen recording"]);
  });

  it("goes through welcome, microphone, system audio and screen recording, then signs in", async () => {
    respond("permissions_status", mac({ microphone: "unknown", systemAudio: "denied", screen: "denied" }));
    render(<OnboardingView status={makeStatus({ platform: "macos", paired: true })} {...props} />);
    await flushAsync();
    expect(screen.getByRole("heading", { name: "Welcome to EchoLedger" })).toBeInTheDocument();
    expect(screen.getByText(/recording/i, { selector: ".notice *" })).toBeInTheDocument();
    next();
    expect(screen.getByRole("heading", { name: "Microphone" })).toBeInTheDocument();
    expect(screen.getByTestId("permission-state-microphone")).toHaveTextContent("Not asked yet");
    next();
    expect(screen.getByRole("heading", { name: "System audio" })).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Open System Settings" }));
    expect(callsOf("open_privacy_settings")).toEqual([{ kind: "system_audio" }]);
    next();
    expect(screen.getByRole("heading", { name: "Screen recording" })).toBeInTheDocument();
    expect(screen.getByTestId("permission-note")).toHaveTextContent(/once a month/);
    next();
    expect(screen.getByRole("heading", { name: "Sign in or create your account" })).toBeInTheDocument();
    expect(screen.queryByText(/your server/i)).toBeNull();
  });

  it("reads the permissions again when the window comes back from System Settings", async () => {
    respond("permissions_status", mac({ microphone: "denied" }));
    render(<OnboardingView status={makeStatus({ platform: "macos" })} {...props} />);
    await flushAsync();
    next();
    expect(screen.getByTestId("permission-state-microphone")).toHaveTextContent("Off");
    respond("permissions_status", mac());
    fireEvent.focus(window);
    await flushAsync();
    expect(screen.getByTestId("permission-state-microphone")).toHaveTextContent("Allowed");
  });

  it("can be skipped at any step, as before", async () => {
    respond("permissions_status", mac({ microphone: "unknown" }));
    respond("update_settings", makeSettings({ onboardingDone: true }));
    const onFinished = vi.fn();
    render(<OnboardingView status={makeStatus({ platform: "macos" })} {...props} onFinished={onFinished} />);
    await flushAsync();
    next();
    fireEvent.click(screen.getByRole("button", { name: "Skip setup" }));
    await flushAsync();
    expect(onFinished).toHaveBeenCalled();
  });
});

describe("the banner on the Record page", () => {
  it("says what is missing and what a recording will contain, with the way to fix it", async () => {
    respond("permissions_status", mac({ systemAudio: "denied", missing: [NO_SYSTEM] }));
    render(<PermissionBanner recordingRef={null} />);
    await flushAsync();
    const banner = screen.getByTestId("permission-banner");
    expect(banner).toHaveTextContent("your voice, not the other side");
    fireEvent.click(within(banner).getByRole("button", { name: "Open System Settings" }));
    expect(callsOf("open_privacy_settings")).toEqual([{ kind: "system_audio" }]);
  });

  it("names Windows Settings on a PC", async () => {
    respond("permissions_status", { microphone: "denied", browserAutomation: false, platform: "windows", missing: [{ kind: "microphone", sentence: "The microphone is off." }] });
    render(<PermissionBanner recordingRef={null} />);
    await flushAsync();
    expect(screen.getByRole("button", { name: "Open Windows Settings" })).toBeInTheDocument();
  });

  it("is not there when nothing is missing, or with an older core", async () => {
    respond("permissions_status", mac());
    const { unmount } = render(<PermissionBanner recordingRef={null} />);
    await flushAsync();
    expect(screen.queryByTestId("permission-banner")).not.toBeInTheDocument();
    unmount();
    respond("permissions_status", { microphone: "allowed", browserAutomation: false, platform: "windows" });
    render(<PermissionBanner recordingRef={null} />);
    await flushAsync();
    expect(screen.queryByTestId("permission-banner")).not.toBeInTheDocument();
  });

  it("looks again when a recording starts", async () => {
    respond("permissions_status", mac());
    const { rerender } = render(<PermissionBanner recordingRef={null} />);
    await flushAsync();
    respond("permissions_status", mac({ missing: [NO_SYSTEM] }));
    rerender(<PermissionBanner recordingRef="rec-1" />);
    await flushAsync();
    expect(screen.getByTestId("permission-banner")).toBeInTheDocument();
  });

  it("looks again when a recording running says what it may use has changed, not on every tick", async () => {
    respond("permissions_status", mac());
    render(<PermissionBanner recordingRef="rec-1" />);
    await flushAsync();
    const reads = callsOf("permissions_status").length;
    await emitEvent("recording:state", { active: true, missing: [] });
    await flushAsync();
    expect(callsOf("permissions_status")).toHaveLength(reads);

    // Don't Allow was pressed after the start.
    respond("permissions_status", mac({ systemAudio: "denied", missing: [NO_SYSTEM] }));
    await emitEvent("recording:state", { active: true, missing: [NO_SYSTEM] });
    await flushAsync();
    expect(screen.getByTestId("permission-banner")).toHaveTextContent("your voice, not the other side");
    expect(callsOf("permissions_status")).toHaveLength(reads + 1);
    await emitEvent("recording:state", { active: true, missing: [NO_SYSTEM] });
    await flushAsync();
    expect(callsOf("permissions_status")).toHaveLength(reads + 1);
  });
});

describe("a permission allowed before on this Mac, \"not asked\" now (D-120)", () => {
  const buttons = (kind: string) => within(screen.getByTestId(`permission-${kind}`)).getAllByRole("button");

  it("says it as a possibility, with Open System Settings as the first, filled button, then Allow", () => {
    render(<PermissionStep kind="microphone" permissions={mac({ microphone: "unknown", allowedBefore: ["microphone"] })} onChange={vi.fn()} />);
    const state = screen.getByTestId("permission-state-microphone");
    expect(state).toHaveTextContent(/^Allowed before on this Mac\. If System Settings already lists EchoLedger, remove it there, then click Allow\.$/);
    expect(ALLOWED_BEFORE).not.toMatch(/older copy|has this permission/);
    expect(buttons("microphone").map((b) => b.textContent)).toEqual(["Open System Settings", "Allow"]);
    expect(buttons("microphone")[0]).toHaveClass("primary");
    expect(buttons("microphone")[1]).not.toHaveClass("primary");
  });

  it("keeps Not asked yet for what this computer never granted, and Off for what is turned off", () => {
    render(<PermissionStep kind="system_audio" permissions={mac({ systemAudio: "unknown", allowedBefore: ["microphone"] })} onChange={vi.fn()} />);
    expect(screen.getByTestId("permission-state-system_audio")).toHaveTextContent("Not asked yet");
    expect(buttons("system_audio").map((b) => b.textContent)).toEqual(["Allow", "Open System Settings"]);
    render(<PermissionStep kind="screen" permissions={mac({ screen: "denied", allowedBefore: ["screen"] })} onChange={vi.fn()} />);
    expect(screen.getByTestId("permission-state-screen")).toHaveTextContent(/^Off: turn on EchoLedger in System Settings$/);
  });
});

describe("system audio and Screen Recording when macOS does not say (D-136)", () => {
  it("says nothing it cannot read, with System Settings first, then Allow", () => {
    for (const kind of ["system_audio", "screen"] as const) {
      render(<PermissionStep kind={kind} permissions={mac({ systemAudio: "unknown", screen: "unknown", canTellNotAsked: false })} onChange={vi.fn()} />);
      const state = screen.getByTestId(`permission-state-${kind}`);
      expect(state).toHaveTextContent(CANNOT_TELL);
      expect(state).not.toHaveTextContent(/Not asked/);
      const buttons = within(screen.getByTestId(`permission-${kind}`)).getAllByRole("button");
      expect(buttons.map((b) => b.textContent)).toEqual(["Open System Settings", "Allow"]);
      expect(buttons[0]).toHaveClass("primary");
    }
  });

  it("keeps Not asked yet for the microphone, which macOS always says, and where the call is there", () => {
    render(<PermissionStep kind="microphone" permissions={mac({ microphone: "unknown", canTellNotAsked: false })} onChange={vi.fn()} />);
    expect(screen.getByTestId("permission-state-microphone")).toHaveTextContent("Not asked yet");
    render(<PermissionStep kind="system_audio" permissions={mac({ systemAudio: "unknown", canTellNotAsked: true })} onChange={vi.fn()} />);
    expect(screen.getByTestId("permission-state-system_audio")).toHaveTextContent("Not asked yet");
  });
});

describe("Screen Recording switched on while EchoLedger ran (D-120)", () => {
  it("asks to quit and reopen to finish, never to remove it or to Allow, with Quit & reopen", async () => {
    respond("quit_and_reopen", null);
    render(<PermissionStep kind="screen" permissions={mac({ screen: "reopen", allowedBefore: [] })} onChange={vi.fn()} />);
    const state = screen.getByTestId("permission-state-screen");
    expect(state).toHaveTextContent(REOPEN);
    expect(state).toHaveTextContent("Quit and reopen EchoLedger to finish");
    expect(state).not.toHaveTextContent(/remove it|Not asked/);
    const step = screen.getByTestId("permission-screen");
    expect(within(step).getAllByRole("button").map((b) => b.textContent)).toEqual(["Quit & reopen"]);
    fireEvent.click(within(step).getByRole("button", { name: "Quit & reopen" }));
    await waitFor(() => expect(callsOf("quit_and_reopen")).toHaveLength(1));
  });

  it("after a reopen that did not apply it, says to switch EchoLedger off and on, never Quit & reopen again", () => {
    render(<PermissionStep kind="screen" permissions={mac({ screen: "reopen", reopenDidNotApply: true })} onChange={vi.fn()} />);
    const state = screen.getByTestId("permission-state-screen");
    expect(state).toHaveTextContent(SWITCH_OFF_ON);
    expect(state).not.toHaveTextContent("Quit and reopen");
    const step = screen.getByTestId("permission-screen");
    const buttons = within(step).getAllByRole("button");
    expect(buttons.map((b) => b.textContent)).toEqual(["Open System Settings"]);
    expect(buttons[0]).toHaveClass("primary");
    expect(step).toHaveTextContent("System Settings → Privacy & Security → Screen & System Audio Recording");
  });

  it("says why it does not quit in the middle of a recording", async () => {
    fail("quit_and_reopen", "Stop the recording first: EchoLedger quits and reopens to finish.");
    render(<PermissionStep kind="screen" permissions={mac({ screen: "reopen" })} onChange={vi.fn()} />);
    fireEvent.click(screen.getByRole("button", { name: "Quit & reopen" }));
    expect(await screen.findByRole("alert")).toHaveTextContent("Stop the recording first: EchoLedger quits and reopens to finish.");
  });
});

describe("a permission macOS forgot", () => {
  const lost = "macOS no longer lets EchoLedger use the microphone.";

  it("says so in one calm sentence and goes when dismissed", async () => {
    respond("permissions_status", mac({ microphone: "unknown", lost }));
    render(<PermissionLossNotice />);
    await flushAsync();
    expect(screen.getByTestId("permission-loss")).toHaveTextContent(lost);
    fireEvent.click(screen.getByRole("button", { name: "Dismiss" }));
    await flushAsync();
    expect(screen.queryByTestId("permission-loss")).not.toBeInTheDocument();
    expect(callsOf("permission_notice_dismiss")).toHaveLength(1);
  });

  it("offers the guided steps, and closing them counts as told", async () => {
    respond("permissions_status", mac({ microphone: "unknown", lost }));
    render(<PermissionLossNotice />);
    await flushAsync();
    fireEvent.click(screen.getByRole("button", { name: "Set up" }));
    const guide = screen.getByRole("dialog", { name: "Set up permissions" });
    for (const kind of PERMISSION_KINDS) expect(within(guide).getByTestId(`permission-${kind}`)).toBeInTheDocument();
    fireEvent.click(within(guide).getByRole("button", { name: "Done" }));
    await flushAsync();
    expect(screen.queryByRole("dialog")).not.toBeInTheDocument();
    expect(screen.queryByTestId("permission-loss")).not.toBeInTheDocument();
    expect(callsOf("permission_notice_dismiss")).toHaveLength(1);
  });

  it("is silent when nothing was lost", async () => {
    respond("permissions_status", mac({ microphone: "unknown" }));
    render(<PermissionLossNotice />);
    await flushAsync();
    expect(screen.queryByTestId("permission-loss")).not.toBeInTheDocument();
    expect(callsOf("permission_notice_dismiss")).toHaveLength(0);
  });

  it("closes the guide with Escape", () => {
    const onClose = vi.fn();
    render(<PermissionGuide permissions={mac()} onChange={vi.fn()} onClose={onClose} />);
    fireEvent.keyDown(window, { key: "Escape" });
    expect(onClose).toHaveBeenCalled();
  });
});

describe("the whole-system sentence of an old Windows, and the devices of a recording", () => {
  const WHOLE = "This Windows version records all sound playing on this computer, not just the call";
  const run = async <T,>(fn: () => Promise<T>) => fn();

  function record(status = makeStatus()) {
    respondAll({ mic_users: [], input_devices: [], get_settings: makeSettings(), permissions_status: { microphone: "allowed", browserAutomation: false, platform: "windows", missing: [] }, translate_status: { running: false }, translate_apps: [] });
    return render(<RecordView status={status} run={run} />);
  }

  it("says it on the Record page, before and during a recording", async () => {
    const { rerender } = record(makeStatus({ platform: "windows", systemAudioNote: WHOLE }));
    await flushAsync();
    expect(screen.getByTestId("whole-system-note")).toHaveTextContent(WHOLE);
    rerender(<RecordView status={makeStatus({ platform: "windows", systemAudioNote: WHOLE, recording: makeRecording({ backend: "endpoint_loopback" }) })} run={run} />);
    await flushAsync();
    expect(screen.getByTestId("whole-system-note")).toHaveTextContent(WHOLE);
  });

  it("says nothing where per-app capture works", async () => {
    record(makeStatus({ platform: "windows", systemAudioNote: null }));
    await flushAsync();
    expect(screen.queryByTestId("whole-system-note")).not.toBeInTheDocument();
  });

  it("says it in Settings", async () => {
    respondAll({ input_devices: [], permissions_status: { microphone: "allowed", browserAutomation: false, platform: "windows" } });
    render(<MicrophoneCard settings={makeSettings()} patch={vi.fn(async () => true)} disabled={false} systemAudioNote={WHOLE} />);
    await flushAsync();
    expect(screen.getByTestId("whole-system-note")).toHaveTextContent(WHOLE);
  });

  it("is quiet in Settings on a newer Windows", async () => {
    respondAll({ input_devices: [], permissions_status: { microphone: "allowed", browserAutomation: false, platform: "windows" } });
    render(<MicrophoneCard settings={makeSettings()} patch={vi.fn(async () => true)} disabled={false} systemAudioNote={null} />);
    await flushAsync();
    expect(screen.queryByTestId("whole-system-note")).not.toBeInTheDocument();
  });

  it("shows how system audio stands on a Mac", async () => {
    respondAll({ input_devices: [], permissions_status: mac({ systemAudio: "denied" }) });
    render(<MicrophoneCard settings={makeSettings()} patch={vi.fn(async () => true)} disabled={false} />);
    await flushAsync();
    expect(document.getElementById("setting-mic.perm.system_audio")).toHaveTextContent("Screen and system audioNot allowed");
    expect(screen.getAllByRole("button", { name: "Fix" })).toHaveLength(1);
  });

  it("says what happened to a device during a recording", async () => {
    record(makeStatus({ recording: makeRecording(), deviceNote: { text: "No microphone: recording the other side only.", warning: true } }));
    await flushAsync();
    expect(screen.getByTestId("device-note")).toHaveTextContent("other side only");
    expect(screen.getByTestId("device-note")).toHaveClass("warning-text");
  });

  it("does not show a stale device note with no recording", async () => {
    record(makeStatus({ recording: null, deviceNote: { text: "x", warning: false } }));
    await flushAsync();
    expect(screen.queryByTestId("device-note")).not.toBeInTheDocument();
  });
});

describe("the main window while a call's other side isn't being recorded (2.0.6)", () => {
  beforeEach(() => resetTauriMock());
  const sentence = "The other side isn't being recorded. Allow System Audio Recording for EchoLedger.";

  it("says it with Open System Settings (System Audio Recording) and Try again, until the other side is heard", async () => {
    respond("capture_retry_system", true);
    render(<OtherSideBanner />);
    await flushAsync();
    expect(screen.queryByTestId("other-side-not-recorded")).toBeNull();
    await emitEvent("recording:state", makeRecordingState({ active: true, missing: [{ kind: "system_audio", sentence, otherSide: "permission" }] }));
    const banner = screen.getByTestId("other-side-not-recorded");
    expect(banner).toHaveTextContent(sentence);
    fireEvent.click(within(banner).getByRole("button", { name: "Open System Settings" }));
    expect(callsOf("open_privacy_settings")).toEqual([{ kind: "system_audio" }]);
    fireEvent.click(within(banner).getByRole("button", { name: "Try again" }));
    expect(callsOf("capture_retry_system")).toHaveLength(1);
    // A try that did not help says to quit and reopen.
    await emitEvent("recording:state", makeRecordingState({ active: true, missing: [{ kind: "system_audio", sentence: "The other side still isn't being recorded. Allow System Audio Recording for EchoLedger, then quit and reopen EchoLedger.", otherSide: "permission" }] }));
    expect(screen.getByTestId("other-side-not-recorded")).toHaveTextContent("quit and reopen EchoLedger");
    await emitEvent("recording:state", makeRecordingState({ active: true, missing: [] }));
    expect(screen.queryByTestId("other-side-not-recorded")).toBeNull();
  });

  it("says that only the microphone is recorded while the computer has not opened its sound, with nothing to allow", async () => {
    render(<OtherSideBanner />);
    await flushAsync();
    const notYet = "Only your microphone is recorded. The other person is not recorded yet.";
    await emitEvent("recording:state", makeRecordingState({ active: true, missing: [{ kind: "system_audio", sentence: notYet, otherSide: "not_yet" }] }));
    const banner = screen.getByTestId("other-side-not-recorded");
    expect(banner).toHaveTextContent(notYet);
    expect(within(banner).queryByRole("button", { name: /System Settings|Try again/ })).toBeNull();
    await emitEvent("recording:state", makeRecordingState({ active: true, missing: [] }));
    expect(screen.queryByTestId("other-side-not-recorded")).toBeNull();
  });

  it("says it can't hear the computer's sound, with Open System Settings, when only silence came while the call played", async () => {
    render(<OtherSideBanner />);
    await flushAsync();
    const noSound = "Can't hear your computer's sound. Allow System Audio Recording for EchoLedger, and check that the call's sound plays on this Mac.";
    await emitEvent("recording:state", makeRecordingState({ active: true, missing: [{ kind: "system_audio", sentence: noSound, otherSide: "no_sound" }] }));
    const banner = screen.getByTestId("other-side-not-recorded");
    expect(banner).toHaveTextContent("Can't hear your computer's sound");
    fireEvent.click(within(banner).getByRole("button", { name: "Open System Settings" }));
    expect(callsOf("open_privacy_settings")).toEqual([{ kind: "system_audio" }]);
    await emitEvent("recording:state", makeRecordingState({ active: true, missing: [] }));
    expect(screen.queryByTestId("other-side-not-recorded")).toBeNull();
  });

  it("is not about a permission the person turned off (Record page says that) or a recording that ended", async () => {
    render(<OtherSideBanner />);
    await flushAsync();
    await emitEvent("recording:state", makeRecordingState({ active: true, missing: [{ kind: "system_audio", sentence: "System audio is off for EchoLedger: a recording will have your voice, not the other side of the call." }] }));
    expect(screen.queryByTestId("other-side-not-recorded")).toBeNull();
    await emitEvent("recording:state", makeRecordingState({ active: false, missing: [{ kind: "system_audio", sentence, otherSide: "permission" }] }));
    expect(screen.queryByTestId("other-side-not-recorded")).toBeNull();
  });
});
