// LA-07: a call that goes on unrecorded after its "Record?" question went by. Where the window says "Ready to record" it
// says "Record this call?", and one press records it with both sides (the core's record_offered); no new place, no new
// words. The panel's line, the sidebar's foot, Home's strip and the classic top bar's chip.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import MainApp from "../../views/main/MainApp";
import { ReadyChip } from "../../views/main/ReadyCheck";
import { HomeV2 } from "../home/HomeV2";
import { resetEntitlementsForTests } from "../../lib/entitlements";
import { restartForTests } from "../../components/StateBanner";
import { resetLanguageForTests, setLanguage } from "../../i18n";
import { sourceAppLabel } from "../../lib/format";
import { callsOf, emitEvent, fail, flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { makeEntitlements, makeItem, makeRecording, makeSettings, makeStatus, makeTranscript } from "../../test/fixtures";
import { resetSyncClock } from "../library/syncClock";
import { lineShowsSync, panelLine, PanelStatus, type PanelLineInput } from "./PanelStatus";
import { Shell } from "./Shell";
import { shellChip, shellStatus } from "./status";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const OFFERED = { kind: "offered" as const, text: "Record this call?" };
const base: PanelLineInput = { status: OFFERED, auto: true, syncing: false, syncError: null, syncedAt: 1, pending: 0, waiting: null, failed: 0 };

beforeEach(() => {
  resetTauriMock();
  resetSyncClock();
});
afterEach(() => {
  cleanup();
  act(() => resetLanguageForTests());
});

describe("a call that goes on unrecorded after its question", () => {
  it("is what the status says, under a recording, a viewer's and a setup problem, before uploads and syncs", () => {
    const status = makeStatus({ callOffered: true });
    expect(shellStatus(status)).toEqual(OFFERED);
    expect(shellChip(status, sourceAppLabel)).toEqual(OFFERED);
    expect(shellStatus({ ...status, recording: makeRecording() }).kind).toBe("recording");
    expect(shellStatus({ ...status, canRecord: false }).kind).toBe("idle");
    expect(shellStatus({ ...status, callsReady: false }).kind).toBe("setup");
    expect(shellStatus(makeStatus({ callOffered: false })).kind).toBe("ready");
    const line = { tone: "offered", text: "Record this call?", action: "record" };
    expect(panelLine(base)).toEqual(line);
    expect(panelLine({ ...base, failed: 2, pending: 3, waiting: "maintenance", syncError: "offline", syncing: true })).toEqual(line);
    expect(lineShowsSync(base)).toBe(false);
  });

  const props = (over: Partial<Parameters<typeof PanelStatus>[0]> = {}) => ({
    status: OFFERED, auto: true, pending: 0, waiting: null, failed: 0, syncedAt: 1 as number | null,
    onSync: vi.fn(), onFix: vi.fn(), onRetry: vi.fn(), onUpdate: vi.fn(), onRecordOffered: vi.fn(), ...over,
  });

  it("records with one press on the panel's line, once however often it is pressed, and says so aloud when it comes", async () => {
    let done: () => void = () => undefined;
    const p = props({ onRecordOffered: vi.fn(() => new Promise<void>((r) => { done = r; })) });
    const { rerender } = render(<PanelStatus {...p} status={{ kind: "ready", text: "Ready to record" }} />);
    expect(screen.queryByRole("button", { name: "Record" })).toBeNull();
    rerender(<PanelStatus {...p} />);
    expect(screen.getByTestId("panel-status")).toHaveTextContent("Record this call? · Record");
    await waitFor(() => expect(screen.getByTestId("panel-status-said")).toHaveTextContent("Record this call?"));
    const record = screen.getByRole("button", { name: "Record" });
    fireEvent.click(record);
    fireEvent.click(record);
    expect(p.onRecordOffered).toHaveBeenCalledTimes(1);
    expect(record).toHaveAttribute("aria-disabled", "true");
    await act(async () => done());
    expect(record).not.toHaveAttribute("aria-disabled");
    // Its details have it too, before Sync now.
    fireEvent.click(screen.getByRole("button", { name: /^Record this call/ }));
    const menu = screen.getByRole("menu", { name: "Status and sync" });
    expect([...menu.querySelectorAll('[role^="menuitem"]')].map((m) => m.textContent)).toEqual(["Record", "Sync now"]);
    fireEvent.click(within(menu).getByRole("menuitem", { name: "Record" }));
    expect(p.onRecordOffered).toHaveBeenCalledTimes(2);
    expect(p.onRetry).not.toHaveBeenCalled();
  });

  it("speaks Urdu with the prompt's own words", async () => {
    await act(() => setLanguage("ur", { root: false }));
    render(<PanelStatus {...props()} status={shellStatus(makeStatus({ callOffered: true }))} />);
    expect(screen.getByTestId("panel-status")).toHaveTextContent("یہ کال ریکارڈ کریں؟");
    expect(screen.getByRole("button", { name: "ریکارڈ کریں" })).toBeInTheDocument();
  });

  it("is a button at the sidebar's foot and on Home, and the classic top bar's chip", () => {
    const record = vi.fn();
    const { unmount } = render(<Shell tab="library" onGo={vi.fn()} status={OFFERED} onRecordOffered={record}><p /></Shell>);
    fireEvent.click(screen.getByRole("button", { name: "Record this call?" }));
    expect(record).toHaveBeenCalledTimes(1);
    unmount();

    const run = vi.fn((fn: () => Promise<unknown>) => fn());
    const now = vi.fn();
    render(<HomeV2 status={makeStatus({ callOffered: true })} onRecord={now} onStop={vi.fn()} onSetup={vi.fn()} onReadyCheck={vi.fn()} onOpenRecording={vi.fn()} onLibrary={vi.fn()}
      onAction={vi.fn()} onPlan={vi.fn()} run={run as never} />);
    const strip = screen.getByText("Record this call?").closest(".el-home-strip") as HTMLElement;
    fireEvent.click(within(strip).getByRole("button"));
    expect(callsOf("record_offered")).toHaveLength(1);
    expect(now, "never the room alone").not.toHaveBeenCalled();
    cleanup();

    const ready = vi.fn();
    const chip = vi.fn();
    const { rerender } = render(<ReadyChip status={makeStatus({ callsReady: true, callOffered: true })} onOpen={ready} onRecordOffered={chip} />);
    expect(screen.getByTestId("ready-chip")).toHaveTextContent(/^Record this call\?$/);
    fireEvent.click(screen.getByTestId("ready-chip"));
    expect([chip.mock.calls.length, ready.mock.calls.length]).toEqual([1, 0]);
    rerender(<ReadyChip status={makeStatus({ callsReady: true })} onOpen={ready} onRecordOffered={chip} />);
    expect(screen.getByTestId("ready-chip")).toHaveTextContent("Calls: Ready");
    rerender(<ReadyChip status={makeStatus({ callsReady: false, callOffered: true })} onOpen={ready} onRecordOffered={chip} />);
    expect(screen.getByTestId("ready-chip"), "it could not record").toHaveTextContent("Not ready — Fix");
  });
});

describe("in the app", () => {
  beforeEach(() => {
    Object.defineProperty(window, "innerWidth", { value: 1440, configurable: true, writable: true });
    restartForTests();
    resetEntitlementsForTests(makeEntitlements());
    localStorage.clear();
  });

  it("comes with the core's status, records with one press, and a start that is refused says why and stays", async () => {
    const answers: Record<string, unknown> = {
      app_status: makeStatus({ callsReady: true }), library_list: [makeItem("a", {})], library_refresh: [makeItem("a", {})], get_settings: makeSettings(), list_clients: { data: [] },
      mic_users: [], session_detail: {}, transcript_detail: makeTranscript({ id: "tr-a" }), help_guides: { data: [] }, help_whats_new: { data: [] }, activity_list: { data: [] },
      bin_list: { data: [] }, projects_list: { data: [] }, ui_flags: { ui_flags: { "ui_v2.shell": true, "ui_v2.library": true }, ui_classic: false },
    };
    Object.entries(answers).forEach(([command, answer]) => respond(command, answer));
    render(<MainApp />);
    for (let i = 0; i < 6; i++) await act(flushAsync);
    const line = await screen.findByTestId("panel-status", undefined, { timeout: 15_000 });
    expect(within(line).queryByRole("button", { name: "Record" })).toBeNull();
    const offered = makeStatus({ callsReady: true, callOffered: true });
    respond("app_status", offered);
    await act(() => emitEvent("app:status", offered));
    fail("record_offered", "The microphone is off.");
    fireEvent.click(within(line).getByRole("button", { name: "Record" }));
    expect((await screen.findAllByText("The microphone is off.")).length).toBeGreaterThan(0);
    expect(line).toHaveTextContent("Record this call? · Record");
    const recording = makeStatus({ callsReady: true, recording: makeRecording({ sourceApp: "other" }), elapsedMs: 1_000 });
    respond("record_offered", recording);
    respond("app_status", recording);
    fireEvent.click(within(line).getByRole("button", { name: "Record" }));
    await waitFor(() => expect(line).toHaveTextContent(/^Recording/));
    expect(callsOf("record_offered")).toHaveLength(2);
    expect(callsOf("record_now")).toHaveLength(0);
  });
});
