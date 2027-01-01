// Somebody signs in over the account that is there, without a sign-out (a link, a code): the core says the new status and sends no new
// lists, so the window itself has to forget the one before.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, render, screen } from "@testing-library/react";
import MainApp from "./MainApp";
import { callsOf, emitEvent, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeItem, makePendingItem, makeSettings, makeStatus, makeUploadItem } from "../../test/fixtures";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const V2 = { ui_flags: { "ui_v2.shell": true, "ui_v2.library": true }, ui_classic: false, ui_design: null, ui_heard: true };
const LOOKS: [string, unknown][] = [["new", V2], ["classic", { ui_flags: {}, ui_classic: true, ui_design: null, ui_heard: true }]];

async function open(flags: unknown) {
  respond("app_status", makeStatus());
  respond("ui_flags", flags);
  respond("library_list", [makeItem("a", { title: "Zoom with Acme" })]);
  respond("library_refresh", [makeItem("a", { title: "Zoom with Acme" })]);
  respond("get_settings", makeSettings());
  respond("list_clients", { data: [{ id: "c1", name: "Acme, unpaid", sessions_count: 2, parent_id: null, pinned: true, archived_at: null }] });
  respond("bin_list", { data: [] });
  respond("mic_users", []);
  respond("session_detail", {});
  respond("pending_list", [makePendingItem("p1", { title: "Call with Bilal's wife" })]);
  respond("upload_list", [makeUploadItem("u1", { imported: true, title: "Salary of Bilal", state: "failed", lastError: "x" })]);
  render(<MainApp />);
  await screen.findByText("Salary of Bilal", undefined, { timeout: 20_000 });
}

const width = window.innerWidth;
const wide = (to: number) => Object.defineProperty(window, "innerWidth", { configurable: true, value: to });
beforeEach(() => { resetTauriMock(); window.localStorage.clear(); });
afterEach(() => wide(width));

/** As the core answers from now on: no title, and whom it waits for. It sends no "uploads:changed" for a sign-in. */
async function signsInOver({ said = "App lock is off after a new sign-in. You can set a PIN in Settings.", slow = false }: { said?: string | null; slow?: boolean } = {}) {
  respond("upload_list", [makeUploadItem("u1", { imported: true, title: null, state: "failed", heldFor: "ayesha@example.test" })]);
  respond("pending_list", [makePendingItem("p1", { title: null, someoneElses: true })]);
  // `slow`: the new one's list doesn't come for a while, and nothing puts right what should not be there.
  for (const list of ["library_list", "library_refresh"]) respondWith(list, () => (slow ? new Promise(() => undefined) : []));
  respond("list_clients", { data: [] });
  if (said) await act(() => emitEvent("app:toast", said));
  await act(() => emitEvent("app:status", makeStatus({ signIn: "sign-in-2" })));
}
const LAST_ONES = /Salary of Bilal|Bilal's wife|Zoom with Acme|Acme, unpaid/;

describe("somebody signs in over the account that is there, with the Library open", () => {
  it.each(LOOKS)("%s look: nothing names a file, a call, a project or a recording of the one before", async (_, flags) => {
    await open(flags);
    expect(document.body.textContent).toMatch(LAST_ONES);
    await signsInOver();
    expect(document.body.textContent, "not for one moment under the new name").not.toMatch(LAST_ONES);
    await act(flushAsync);
    await act(flushAsync);
    expect(document.body.textContent).not.toMatch(LAST_ONES);
    expect(screen.getByText("App lock is off after a new sign-in. You can set a PIN in Settings."), "what was just said stays").toBeInTheDocument();
  });

  it.each(LOOKS)("%s look: the recording that stood open, kept for the window's next opening too, is not asked for", async (_, flags) => {
    respond("main_view_get", JSON.stringify({ tab: "library", recordingId: "a", scroll: {} }));
    await open(flags).catch(() => undefined);
    await vi.waitFor(() => expect(callsOf("session_detail").map(({ id }) => id)).toContain("a"));
    const before = callsOf("session_detail").length;
    await signsInOver({ slow: true });
    await act(flushAsync);
    await act(flushAsync);
    expect(callsOf("session_detail")).toHaveLength(before);
    await vi.waitFor(() => expect(JSON.parse(callsOf("main_view_set").at(-1)!.view as string)).toMatchObject({ tab: "library", recordingId: null }));
  });

  it("what was said of one of its recordings goes with it, and so does what the status line counts", async () => {
    wide(1440);
    await open(V2);
    const now = new Date().toISOString();
    respond("library_list", [makeItem("b", { title: "Zoom with Acme", status: "processing", started_at: now, updated_at: now, transcript: { final_status: "processing", final_transcript_id: null, live_available: false, preview: null } })]);
    await act(() => emitEvent("library:updated", 1));
    await act(flushAsync);
    respond("upload_list", []);
    await act(() => emitEvent("uploads:changed", null));
    await screen.findByText("Transcribing 1 recording…");
    await act(() => emitEvent("app:toast", { text: "Your call with Bilal is ready", target: { kind: "recording", id: "b" } }));
    screen.getByText("Your call with Bilal is ready");
    await signsInOver({ said: null, slow: true });
    for (let i = 0; i < 4; i++) {
      expect(document.body.textContent).not.toMatch(/Your call with Bilal|Transcribing/);
      await act(flushAsync);
    }
  });

  it("does not start anew for the same sign-in, nor for the first one", async () => {
    await open(V2);
    const row = screen.getByText("Salary of Bilal");
    await act(() => emitEvent("app:status", makeStatus({ pendingUploads: 1 })));
    await act(flushAsync);
    expect(screen.getByText("Salary of Bilal")).toBe(row);
  });
});
