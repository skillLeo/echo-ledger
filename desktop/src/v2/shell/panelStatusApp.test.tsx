// UX-05: the panel's Retry in the app (MainApp), apart from the status line's own tests: pressed twice, one retry of
// the failed uploads and one notice, which opens Activity.
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import MainApp from "../../views/main/MainApp";
import { callsOf, emitEvent, fail, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeEntitlements, makeItem, makePlan, makeRecording, makeSettings, makeStatus, makeTranscript } from "../../test/fixtures";
import { resetEntitlementsForTests } from "../../lib/entitlements";
import { restartForTests } from "../../components/StateBanner";
import { resetSyncClock } from "../library/syncClock";
import { SYNC_NOW_EVENT } from "../../lib/nativeFeel";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

describe("the panel's Retry in the app (UX-05)", () => {
  beforeEach(() => {
    resetTauriMock();
    resetSyncClock();
    Object.defineProperty(window, "innerWidth", { value: 1440, configurable: true, writable: true });
    restartForTests();
    resetEntitlementsForTests(makeEntitlements());
    try {
      localStorage.clear();
    } catch {
      // no storage here
    }
  });

  /** The app in the new design, its Library's panel open, with the status given; its status line. */
  async function app(status: ReturnType<typeof makeStatus>) {
    respond("app_status", status);
    respond("library_list", [makeItem("a", { title: "Bilal Qureshi" })]);
    respond("library_refresh", [makeItem("a", { title: "Bilal Qureshi" })]);
    respond("get_settings", makeSettings());
    respond("list_clients", { data: [] });
    respond("mic_users", []);
    respond("session_detail", {});
    respond("transcript_detail", makeTranscript({ id: "tr-a" }));
    respond("help_guides", { data: [] });
    respond("help_whats_new", { data: [] });
    respond("activity_list", { data: [] });
    respond("bin_list", { data: [] });
    respond("projects_list", { data: [] });
    respond("ui_flags", { ui_flags: { "ui_v2.shell": true, "ui_v2.library": true }, ui_classic: false });
    render(<MainApp />);
    for (let i = 0; i < 6; i++) await act(flushAsync);
    await waitFor(() => expect(document.querySelector('nav[data-nav="main"]')).not.toBeNull(), { timeout: 15_000 });
    for (let i = 0; i < 4; i++) await act(flushAsync);
    return screen.findByTestId("panel-status");
  }

  it("pressed twice: one retry of the failed uploads, and one notice, which opens Activity", async () => {
    let answer: (a: unknown) => void = () => undefined;
    respondWith("activity_retry_all", () => new Promise((r) => { answer = r; }));
    const line = await app(makeStatus({ failedUploads: 2 }));
    const retry = within(line).getByRole("button", { name: "Try again" });
    fireEvent.click(retry);
    fireEvent.click(retry);
    await act(async () => {
      answer({ retry_requested_at: "2026-12-11T09:00:00Z", here: 2 });
      await flushAsync();
    });
    await act(flushAsync);
    expect(callsOf("activity_retry_all")).toEqual([{ group: "upload_failed" }]);
    const notices = await screen.findAllByTestId("app-toast");
    expect(notices).toHaveLength(1);
    expect(notices[0]).toHaveTextContent("Trying again. Your other devices try theirs too.");
    fireEvent.click(within(notices[0]).getByRole("button", { name: "Trying again. Your other devices try theirs too." }));
    await act(flushAsync);
    expect(await screen.findByRole("heading", { level: 1, name: /^Activity/ })).toBeInTheDocument();
  }, 30_000);

  // The server holds the uploads until EchoLedger is updated: Update installs one that is downloaded (the title row's
  // Restart to update); otherwise it checks for one (the app menu's Check for updates…). While recording the line says
  // the recording, with no Update.
  const waitingForUpdate = (over: Parameters<typeof makeStatus>[0] = {}) => makeStatus({
    pendingUploads: 1, server: { appUpdate: null, announcement: null, maintenance: null, waiting: "update_required" }, ...over,
  });
  const update = (phase: string) => ({ phase, current: "1.6.0", version: phase === "ready" ? "1.7.0" : null, notes: null, checkedAt: null });

  it("Update with an update downloaded and nothing recording: restarts to install it", async () => {
    respond("update_status", update("ready"));
    respond("update_install", null);
    const line = await app(waitingForUpdate());
    expect(line).toHaveTextContent("1 waiting to upload · Update");
    fireEvent.click(within(line).getByRole("button", { name: "Update" }));
    for (let i = 0; i < 3; i++) await act(flushAsync);
    expect(callsOf("update_install")).toHaveLength(1);
    expect(callsOf("update_check")).toHaveLength(0);
  }, 30_000);

  it("Update with none downloaded: checks for updates, as the app menu's Check for updates…", async () => {
    respond("update_status", update("idle"));
    respond("update_check", update("checking"));
    const line = await app(waitingForUpdate());
    fireEvent.click(within(line).getByRole("button", { name: "Update" }));
    for (let i = 0; i < 3; i++) await act(flushAsync);
    expect(callsOf("update_check")).toHaveLength(1);
    expect(callsOf("update_install")).toHaveLength(0);
  }, 30_000);

  // A viewer records nothing (UX-10): the foot says so with a grey dot, never "Calls won't record · Fix", and the rail's
  // Setup has no dot, whatever the Ready check says.
  it("a viewer's foot: Recording is off for viewers, a grey dot, no Fix and no Setup dot", async () => {
    const line = await app(makeStatus({ callsReady: false, plan: makePlan({ role: "viewer", workspace: "Qureshi Textiles" }) }));
    expect(line).toHaveTextContent(/^Recording is off for viewers$/);
    expect(line.querySelector(".el-status--idle .el-status__dot")).not.toBeNull();
    expect(within(line).queryByRole("button", { name: "Fix" })).toBeNull();
    const rail = screen.getByRole("navigation", { name: "Main" });
    expect(within(rail).queryByRole("button", { name: /needs setup/ })).toBeNull();
  }, 30_000);

  it("someone who records, with something to set up, still has Fix and the Setup dot", async () => {
    const line = await app(makeStatus({ callsReady: false }));
    expect(line).toHaveTextContent("Calls won't record · Fix");
    expect(within(screen.getByRole("navigation", { name: "Main" })).getByRole("button", { name: /needs setup/ })).toBeInTheDocument();
  }, 30_000);

  // One voice for an asked sync (UX-05): ⌘R, F5 and File › Sync now are said by the panel's status line, so a sync that
  // failed is not said again by a notice.
  it("⌘R's Sync now that fails is said once, by the status line, with no notice", async () => {
    await app(makeStatus());
    fail("library_refresh", "The server didn't answer.");
    await act(async () => {
      window.dispatchEvent(new Event(SYNC_NOW_EVENT));
      await flushAsync();
    });
    for (let i = 0; i < 3; i++) await act(flushAsync);
    await act(() => new Promise<void>((r) => requestAnimationFrame(() => r())));
    expect(callsOf("library_refresh").length).toBeGreaterThan(0);
    expect(screen.getByTestId("panel-status-said")).toHaveTextContent("Couldn't sync");
    expect(screen.queryAllByTestId("app-toast")).toHaveLength(0);
  }, 30_000);

  // The line can't show the sync while it shows a recording or failed uploads: a failed ⌘R is then the notice's.
  it.each([
    ["during a recording", { recording: makeRecording({ sourceApp: "zoom" }), elapsedMs: 100_000 }],
    ["with uploads that failed", { failedUploads: 2 }],
  ])("⌘R's Sync now that fails %s: a notice says why (the line keeps its news)", async (_when, over) => {
    await app(makeStatus());
    // The news comes once the window is up (the design is never switched while a recording runs).
    await act(async () => {
      await emitEvent("app:status", makeStatus(over));
      await flushAsync();
    });
    expect(screen.getByTestId("panel-status")).not.toHaveTextContent(/^Synced/);
    fail("library_refresh", "The server didn't answer.");
    await act(async () => {
      window.dispatchEvent(new Event(SYNC_NOW_EVENT));
      await flushAsync();
    });
    for (let i = 0; i < 3; i++) await act(flushAsync);
    const notices = await screen.findAllByTestId("app-toast");
    expect(notices).toHaveLength(1);
    expect(notices[0]).toHaveTextContent("The server didn't answer.");
    expect(screen.getByTestId("panel-status-said")).not.toHaveTextContent("Couldn't sync");
  }, 30_000);
});
