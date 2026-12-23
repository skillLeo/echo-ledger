// V23-27's Check my setup: it passes and fails correctly with fixtures (the core's results), draws both meters from the
// core's local levels, stops only its own run, uses no minutes, and opens from the Assistant page and its first-run card.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import { callsOf, emitEvent, flushAsync, invoke, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeEntitlements, makeSettings } from "../../test/fixtures";
import { resetEntitlementsForTests } from "../../lib/entitlements";
import type { SetupResult } from "../../lib/ipc";
import { resetLanguageForTests, setLanguage, stripIsolates } from "../../i18n";
import ur from "../../i18n/ur.json";
import { Hub } from "./Hub";
import { SETUP_BUSY, SetupCheck, setupLines, setupPassed } from "./SetupCheck";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const result = (over: Partial<SetupResult> = {}): SetupResult => ({ me: "heard", them: "heard", echo: false, headphones: false, platform: "macos", stopped: false, ...over });

/** The core's check, answered when the test says (`finish`). */
function pendingCheck() {
  let finish: (r: SetupResult) => void = () => undefined;
  respondWith("assist_setup_check", () => new Promise<SetupResult>((done) => { finish = done; }));
  return { finish: (r: SetupResult) => act(async () => { finish(r); await flushAsync(); }) };
}

/** The core's own run counter (`assist_setup_check_start`), as it gives them: 41, 42, … */
let issued = 40;

beforeEach(() => {
  resetTauriMock();
  resetLanguageForTests();
  issued = 40;
  respondWith("assist_setup_check_start", () => ++issued);
  respond("assist_setup_check_stop", null);
  respond("open_privacy_settings", null);
});

describe("what the check found, as lines (fixtures)", () => {
  it("both sides heard with headphones: passed, two OK lines, no fix, no echo line", () => {
    const r = result({ headphones: true, echo: false });
    expect(setupPassed(r)).toBe(true);
    expect(setupLines(r).map((l) => [l.key, l.state, l.title, l.fix])).toEqual([["me", "ok", "You: heard", null], ["them", "ok", "The other side: heard", null]]);
  });

  it("a Mac that may not hear its sound and a silent microphone: not passed, each with its one fix", () => {
    const lines = setupLines(result({ me: "nothing", them: "not_allowed" }));
    expect(setupPassed(result({ me: "nothing", them: "not_allowed" }))).toBe(false);
    expect(lines.map((l) => [l.key, l.state, l.fix?.pane])).toEqual([["me", "problem", "microphone"], ["them", "problem", "call_audio"]]);
    expect(lines[1].detail).toBe("EchoLedger isn't allowed to hear this Mac's sound. Turn it on in System Audio Recording, then check again.");
    expect(lines[1].fix?.label).toBe("Open System Audio Recording");
  });

  it("nothing played: a Mac points to System Audio Recording, Windows to its sound output; a quiet voice has no button", () => {
    const mac = setupLines(result({ me: "quiet", them: "quiet" }));
    expect(mac.map((l) => [l.state, l.fix?.label ?? null])).toEqual([["limited", null], ["limited", "Open System Audio Recording"]]);
    const windows = setupLines(result({ them: "quiet", platform: "windows" }));
    expect(windows[1].fix).toEqual({ label: "Open sound output", pane: "call_audio" });
    expect(windows[1].detail).toContain("choose the speakers or headphones you use for calls");
    expect(setupLines(result({ them: "quiet", platform: "other" }))[1].fix).toBeNull();
  });

  it("the microphone hearing the speakers is a tip for headphones, not a fix; never with headphones on", () => {
    expect(setupLines(result({ echo: true })).at(-1)).toMatchObject({ key: "echo", state: "tip", title: "Tip: wear headphones", detail: "Your microphone hears your speakers, so the other person may hear themselves.", fix: null });
    expect(setupPassed(result({ echo: true })), "both sides are still heard").toBe(true);
    expect(setupLines(result({ echo: true, headphones: true })).some((l) => l.key === "echo")).toBe(false);
  });
});

describe("the check's dialog", () => {
  it("runs as it opens: both meters move with the core's levels, then it says it passed", async () => {
    const check = pendingCheck();
    render(<SetupCheck open onClose={vi.fn()} />);
    await act(flushAsync);
    const dialog = screen.getByRole("dialog", { name: "Check my setup" });
    expect(dialog).toHaveTextContent("About 20 seconds. Say a few words, then play any video to test the other side. Nothing is recorded and no minutes are used.");
    expect(within(dialog).getByText("Play any video to test the other side.")).toBeInTheDocument();
    await act(() => emitEvent("assist:setup_level", [0.05, 0.1]));
    expect(screen.getByRole("meter", { name: "Your microphone's level" })).toHaveAttribute("aria-valuenow", "20");
    expect(screen.getByRole("meter", { name: "The other side's level" })).toHaveAttribute("aria-valuenow", "40");
    expect(callsOf("assist_setup_check")).toHaveLength(1);
    // Its live region is there, empty, from the start: the verdict is announced as it comes.
    const said = screen.getByRole("status");
    expect(said).toBeEmptyDOMElement();
    await check.finish(result({ headphones: true }));
    expect(screen.getByRole("status")).toBe(said);
    expect(said).toHaveTextContent("You're ready. You and the other side are heard.");
    expect(screen.queryByRole("meter")).toBeNull();
    // Local only: nothing of a session, a recording or the server was asked for.
    for (const command of ["assist_start", "start_recording", "assist_preps_list"]) expect(callsOf(command)).toEqual([]);
  });

  it("fails with its fixes: each button opens its setting", async () => {
    const check = pendingCheck();
    render(<SetupCheck open onClose={vi.fn()} />);
    await act(flushAsync);
    await check.finish(result({ me: "nothing", them: "not_allowed" }));
    expect(screen.getByRole("status")).toHaveTextContent("Something needs a fix before your call.");
    fireEvent.click(screen.getByRole("button", { name: "Open microphone settings" }));
    fireEvent.click(screen.getByRole("button", { name: "Open System Audio Recording" }));
    await act(flushAsync);
    expect(callsOf("open_privacy_settings")).toEqual([{ kind: "microphone" }, { kind: "call_audio" }]);
  });

  it("Stop stops its own run; Check again starts a new one in the same place; closing a running check stops it", async () => {
    let check = pendingCheck();
    const onClose = vi.fn();
    const view = render(<SetupCheck open onClose={onClose} />);
    await act(flushAsync);
    const [{ run }] = callsOf("assist_setup_check") as { run: number }[];
    expect(run, "the core's number from its start call, not the clock").toBe(41);
    const stop = screen.getByRole("button", { name: "Stop" });
    fireEvent.click(stop);
    await act(flushAsync);
    expect(callsOf("assist_setup_check_stop")).toEqual([{ run }]);
    await check.finish(result({ them: "quiet", stopped: true }));
    expect(screen.getByRole("status")).toHaveTextContent("Stopped before the end. Here is what was heard.");
    // Check again takes Stop's place; Done keeps its own.
    const buttons = screen.getAllByRole("button").filter((b) => ["Check again", "Done"].includes(b.textContent ?? ""));
    expect(buttons.map((b) => b.textContent)).toEqual(["Check again", "Done"]);
    check = pendingCheck();
    fireEvent.click(screen.getByRole("button", { name: "Check again" }));
    await act(flushAsync);
    const runs = (callsOf("assist_setup_check") as { run: number }[]).map((c) => c.run);
    expect(runs).toEqual([41, 42]);
    expect(callsOf("assist_setup_check_start")).toHaveLength(2);
    view.unmount();
    await act(flushAsync);
    expect((callsOf("assist_setup_check_stop") as { run: number }[]).map((c) => c.run)).toContain(runs[1]);
    expect(onClose).not.toHaveBeenCalled();
  });

  it("Stop and Check again are one button: focus stays on it as the check ends", async () => {
    const check = pendingCheck();
    render(<SetupCheck open onClose={vi.fn()} />);
    await act(flushAsync);
    const stop = screen.getByRole("button", { name: "Stop" });
    stop.focus();
    await check.finish(result());
    expect(screen.getByRole("button", { name: "Check again" })).toBe(stop);
    expect(document.activeElement).toBe(stop);
  });

  it("passed with the speakers heard in the microphone: You're ready, and the echo row is a tip", async () => {
    const check = pendingCheck();
    render(<SetupCheck open onClose={vi.fn()} />);
    await act(flushAsync);
    await check.finish(result({ echo: true }));
    expect(screen.getByRole("status")).toHaveTextContent("You're ready. You and the other side are heard.");
    const tip = screen.getByRole("listitem", { name: "Tip: wear headphones" });
    expect(tip).toHaveAccessibleDescription(expect.stringContaining("Tip"));
    expect(tip).not.toHaveAccessibleDescription(expect.stringContaining("Needs a fix"));
    expect(screen.queryByText("Needs a fix")).toBeNull();
    // A neutral mark (the tip's own colour), never the warning's amber.
    expect(tip).toHaveClass("el-health--tip");
    expect(tip).not.toHaveClass("el-health--limited");
  });

  it("names each run by the core's own number: a Stop or close before the number came stops that run before it begins", async () => {
    let give: (n: number) => void = () => undefined;
    respondWith("assist_setup_check_start", () => new Promise<number>((done) => { give = done; }));
    const check = pendingCheck();
    const view = render(<SetupCheck open onClose={vi.fn()} />);
    await act(flushAsync);
    expect(callsOf("assist_setup_check"), "nothing runs before the core names it").toEqual([]);
    fireEvent.click(screen.getByRole("button", { name: "Stop" }));
    await act(async () => { give(7); await flushAsync(); });
    expect(callsOf("assist_setup_check_stop")).toEqual([{ run: 7 }]);
    expect(callsOf("assist_setup_check")).toEqual([{ run: 7 }]);
    const order = invoke.mock.calls.map(([name]) => name).filter((n) => n === "assist_setup_check_stop" || n === "assist_setup_check");
    expect(order, "stopped before it begins").toEqual(["assist_setup_check_stop", "assist_setup_check"]);
    await check.finish(result({ me: "quiet", them: "quiet", stopped: true }));
    expect(screen.getByRole("status")).toHaveTextContent("Stopped before the end. Here is what was heard.");
    // Closed while its number is on the way: stopped, and never run.
    fireEvent.click(screen.getByRole("button", { name: "Check again" }));
    await act(flushAsync);
    view.unmount();
    await act(async () => { give(8); await flushAsync(); });
    expect(callsOf("assist_setup_check_stop").at(-1)).toEqual({ run: 8 });
    expect(callsOf("assist_setup_check")).toEqual([{ run: 7 }]);
  });

  it("refused during a call, a recording, a dictation or a voice note: says so in its own words", async () => {
    respondWith("assist_setup_check", () => Promise.reject({ code: "setup_check_busy", message: SETUP_BUSY }));
    render(<SetupCheck open onClose={vi.fn()} />);
    await act(flushAsync);
    expect(screen.getByRole("alert")).toHaveTextContent("Finish the call, recording, dictation or voice note first, then check your setup.");
    expect(screen.getByRole("button", { name: "Check again" })).toBeInTheDocument();
  });

  it("in Urdu", async () => {
    resetLanguageForTests(ur as Record<string, string>);
    await act(() => setLanguage("ur", { root: false }));
    const check = pendingCheck();
    render(<SetupCheck open onClose={vi.fn()} />);
    await act(flushAsync);
    expect(screen.getByRole("dialog", { name: "میرا سیٹ اپ جانچیں" })).toBeInTheDocument();
    await check.finish(result({ them: "quiet", platform: "windows", echo: true }));
    expect(stripIsolates(screen.getByRole("status").textContent ?? "")).toBe("کال سے پہلے کچھ ٹھیک کرنا ہے۔");
    expect(screen.getByRole("button", { name: "آواز کا آؤٹ پٹ کھولیں" })).toBeInTheDocument();
    expect(document.body.textContent).toContain("ٹپ: ہیڈ فون لگائیں");
  });
});

describe("where it opens from", () => {
  beforeEach(() => {
    localStorage.clear();
    resetEntitlementsForTests(makeEntitlements());
    respond("get_settings", makeSettings());
    respond("account_get", null);
    respond("assist_preps_list", []);
  });
  afterEach(() => {
    localStorage.clear();
    resetEntitlementsForTests();
  });

  it("the Assistant page's Your setup row and the first-run card both open it", async () => {
    pendingCheck();
    render(<Hub projects={[]} call={null} run={(fn) => fn()} tiersOn={false} />);
    await act(flushAsync);
    const setup = screen.getByRole("region", { name: "Your setup" });
    expect(setup).toHaveTextContent("About 20 seconds. Makes sure you and the other side are heard. Uses no minutes.");
    fireEvent.click(within(setup).getByRole("button", { name: "Check" }));
    await act(flushAsync);
    expect(screen.getByRole("dialog", { name: "Check my setup" })).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Done" }));
    await act(flushAsync);
    expect(screen.queryByRole("dialog")).toBeNull();
    fireEvent.click(within(screen.getByTestId("how-it-works")).getByRole("button", { name: "Check my setup" }));
    await act(flushAsync);
    expect(screen.getByRole("dialog", { name: "Check my setup" })).toBeInTheDocument();
    expect(screen.getByTestId("how-it-works"), "checking leaves the first-run card as it was").toBeInTheDocument();
  });

  it("while a call records, Check can't be pressed and says why", async () => {
    render(<Hub projects={[]} call={{ clientRef: "rec-7", sourceApp: "zoom", startedAt: new Date().toISOString(), elapsedMs: 60_000 }} run={(fn) => fn()} tiersOn={false} />);
    await act(flushAsync);
    const setup = screen.getByRole("region", { name: "Your setup" });
    const check = within(setup).getByRole("button", { name: "Check" });
    expect(check).toBeDisabled();
    expect(check).toHaveAccessibleDescription("You can check your setup once this call ends.");
    expect(callsOf("assist_setup_check")).toEqual([]);
  });
});
