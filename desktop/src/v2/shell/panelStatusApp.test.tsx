// UX-05: the panel's Retry in the app (MainApp), apart from the status line's own tests: pressed twice, one retry of
// the failed uploads and one notice, which opens Activity.
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import MainApp from "../../views/main/MainApp";
import { callsOf, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeEntitlements, makeItem, makeSettings, makeStatus, makeTranscript } from "../../test/fixtures";
import { resetEntitlementsForTests } from "../../lib/entitlements";
import { restartForTests } from "../../components/StateBanner";
import { resetSyncClock } from "../library/syncClock";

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

  it("pressed twice: one retry of the failed uploads, and one notice, which opens Activity", async () => {
    let answer: (a: unknown) => void = () => undefined;
    respond("app_status", makeStatus({ failedUploads: 2 }));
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
    respondWith("activity_retry_all", () => new Promise((r) => { answer = r; }));
    render(<MainApp />);
    for (let i = 0; i < 6; i++) await act(flushAsync);
    await waitFor(() => expect(document.querySelector('nav[data-nav="main"]')).not.toBeNull(), { timeout: 15_000 });
    for (let i = 0; i < 4; i++) await act(flushAsync);
    const line = await screen.findByTestId("panel-status");
    const retry = within(line).getByRole("button", { name: "Retry" });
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
});
