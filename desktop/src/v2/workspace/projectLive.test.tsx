// A project's open page follows its recordings live, as the Library does (owner's report, 24 Dec: an import into Omar
// Jamaica Client showed in the Library at once, on the project's page only after opening it again; PROJECT_LIVE.md).
// Its Recordings tab draws the Library's own rows from the Library's own live list, filtered to the project.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import type { ClientWorkspace, LibraryItem, UploadItem } from "../../lib/ipc";
import { callsOf, emitEvent, flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { makeEntitlements, makeItem } from "../../test/fixtures";
import { resetEntitlementsForTests } from "../../lib/entitlements";
import { resetImporting } from "../../lib/importing";
import { resetUploadsNow } from "../../lib/uploadsNow";
import { LIVE_FALLBACK_MS } from "../library/liveLibrary";
import { READY_MS } from "../library/QueueV2";
import { WorkspaceV2 } from "./WorkspaceV2";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const OMAR = { id: "c-omar", name: "Omar Jamaica Client", ai_notes: true };
const inOmar = { client: { id: "c-omar", name: "Omar Jamaica Client" } as LibraryItem["client"] };
const WS = (files: ClientWorkspace["files"] = []): ClientWorkspace => ({
  client: { id: "c-omar", name: "Omar Jamaica Client", ai_notes: true },
  ai: { configured: true, spent_usd: 0, budget_usd: 5, client_spent_usd: 0 },
  brief: null, memory: [], notes: [], files,
});
const THREE = [
  makeItem("a", { title: "Kickoff with Omar", ...inOmar }),
  makeItem("b", { title: "Pricing call", ...inOmar }),
  makeItem("c", { title: "Contract review", ...inOmar }),
  makeItem("z", { title: "Weekly Zoom", client: { id: "c-other", name: "Other" } as LibraryItem["client"] }),
];
const voiceNote = (over: Partial<LibraryItem> = {}) => makeItem("v", {
  title: "Voice note from Downloads", source_app: "imported", source_app_label: "Imported", started_at: new Date().toISOString(), ...inOmar, ...over,
});
const upload = (over: Partial<UploadItem> = {}): UploadItem => ({
  id: "u1", sourceApp: "imported", title: "Voice note from Downloads", startedAt: new Date().toISOString(), durationMs: 60_000, state: "uploading",
  lastError: null, attempts: 0, imported: true, progress: 40, clientId: "c-omar", ...over,
});
/** The core's library changed (an upload ended, a sync brought something): what the Library hears too. */
const changed = async (items: LibraryItem[]) => {
  respond("library_list", items);
  respond("library_refresh", items);
  await act(() => emitEvent("library:updated", 1));
  await act(flushAsync);
};
const titles = () => Array.from(within(screen.getByRole("list", { name: "Recordings" })).queryAllByRole("listitem"), (li) => li.querySelector(".el-rec__title")?.textContent).filter(Boolean);
const NO_WORDS = { final_status: null, final_transcript_id: null, live_available: false, preview: null };

beforeEach(() => {
  resetTauriMock();
  window.localStorage.clear();
  resetImporting();
  resetUploadsNow();
  resetEntitlementsForTests(makeEntitlements());
  respond("library_list", THREE);
  respond("library_refresh", THREE);
  respond("client_workspace", { data: WS() });
  respond("client_screens", null);
  respond("client_rules", { data: [] });
  respond("search_library", { data: [], next_page: null });
  respond("project_members", null);
  respond("pending_list", []);
  respond("upload_list", []);
  respond("list_clients", { data: [{ id: "c-omar", name: "Omar Jamaica Client" }] });
});
afterEach(() => {
  vi.restoreAllMocks();
  vi.useRealTimers();
});

const show = async () => {
  render(<WorkspaceV2 project={OMAR} projects={[OMAR]} onBack={vi.fn()} onOpenRecording={vi.fn()} onLibrary={vi.fn()} onOpenProject={vi.fn()} />);
  await act(flushAsync);
  await act(flushAsync);
};

describe("a project's open page, live", () => {
  it("an import into it appears at once, goes Waiting to upload → Transcribing… → its first words, and the counts follow", async () => {
    await show();
    expect(titles()).toEqual(["Kickoff with Omar", "Pricing call", "Contract review"]);
    expect(screen.getByRole("tab", { name: /^Recordings/ })).toHaveTextContent("3");

    // Imported into this project: the core made its recording and said the library changed.
    await changed([voiceNote({ status: "uploading", transcript: NO_WORDS }), ...THREE]);
    expect(titles()[0]).toBe("Voice note from Downloads");
    expect(screen.getByRole("tab", { name: /^Recordings/ })).toHaveTextContent("4");
    expect(screen.getAllByText(/^4 recordings/).length).toBeGreaterThan(0);
    const row = () => screen.getByText("Voice note from Downloads").closest("li")!;
    expect(row()).toHaveClass("el-rec--fresh");
    expect(row()).toHaveTextContent("Waiting to upload");

    // Uploaded, then transcribed: each state as the Library says it, without leaving the page.
    await changed([voiceNote({ status: "processing", transcript: { final_status: "processing", final_transcript_id: null, live_available: false, preview: null } }), ...THREE]);
    expect(row()).toHaveTextContent("Transcribing…");
    await changed([voiceNote({ status: "completed", title: "Omar's delivery dates", transcript: { final_status: "completed", final_transcript_id: "t-v", live_available: false, preview: "The shipment leaves Kingston on Friday." } }), ...THREE]);
    expect(screen.getByText("Omar's delivery dates").closest("li")).toHaveTextContent("The shipment leaves Kingston on Friday.");
    expect(screen.queryByText("Voice note from Downloads")).toBeNull();
  });

  it("a recording moved away or put in Trash leaves at once, and one moved here arrives", async () => {
    await show();
    await changed([THREE[0], { ...THREE[1], client: { id: "c-other", name: "Other" } as LibraryItem["client"] }, { ...THREE[2], deleted: true }, THREE[3]]);
    expect(titles()).toEqual(["Kickoff with Omar"]);
    expect(screen.getByRole("tab", { name: /^Recordings/ })).toHaveTextContent("1");
    await changed([THREE[0], { ...THREE[3], ...inOmar }]);
    expect(titles()).toEqual(expect.arrayContaining(["Kickoff with Omar", "Weekly Zoom"]));
    expect(screen.getByRole("tab", { name: /^Recordings/ })).toHaveTextContent("2");
  });

  it("an import on its way into this project shows its percent above the list; another project's doesn't", async () => {
    respond("upload_list", [upload(), upload({ id: "u2", title: "Someone else's file", clientId: "c-other" })]);
    await show();
    expect(screen.getByRole("progressbar", { name: "Upload of Voice note from Downloads" })).toHaveAttribute("aria-valuenow", "40");
    expect(screen.queryByText("Someone else's file")).toBeNull();
    // Done: it leaves the list on its way, and its recording is the project's.
    respond("upload_list", []);
    await act(() => emitEvent("uploads:changed", []));
    await changed([voiceNote(), ...THREE]);
    expect(screen.queryByRole("progressbar", { name: "Upload of Voice note from Downloads" })).toBeNull();
    expect(titles()[0]).toBe("Voice note from Downloads");
  });

  it("a file brought into it stays above the list, in Importing, until its recording is ready; then it is the list's", async () => {
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    respond("upload_list", [upload({ sessionId: "v", progress: 100 })]);
    await show();
    const above = () => Array.from(screen.queryByRole("list", { name: "Importing" })?.querySelectorAll(".el-rec__title") ?? [], (title) => title.textContent);
    respond("upload_list", []);
    await act(() => emitEvent("uploads:changed", []));
    await changed([voiceNote({ status: "processing", transcript: { ...NO_WORDS, final_status: "processing" } }), ...THREE]);
    expect(above()).toEqual(["Voice note from Downloads"]);
    expect(titles()).toEqual(["Kickoff with Omar", "Pricing call", "Contract review"]);
    expect(screen.getByRole("tab", { name: /^Recordings/ }), "it is one of the project's all the same").toHaveTextContent("4");
    await changed([voiceNote({ status: "completed", transcript: { ...NO_WORDS, final_status: "completed", final_transcript_id: "t-v", preview: "The shipment leaves Kingston on Friday." } }), ...THREE]);
    expect(above(), "ready where the eye has it").toEqual(["Voice note from Downloads"]);
    expect(screen.getByText("Voice note from Downloads").closest("li")).toHaveClass("el-rec--ready");
    await act(async () => void vi.advanceTimersByTime(READY_MS));
    expect(above()).toEqual([]);
    expect(titles()[0]).toBe("Voice note from Downloads");
  });

  it("a recording of the project whose upload failed stands once, in \"Not uploaded\", and opens from there; the count keeps it", async () => {
    const call = makeItem("s1", { title: "Board call", status: "uploading", transcript: { ...NO_WORDS, live_available: true, live_transcript_id: "t-live" }, ...inOmar });
    respond("library_list", [call, ...THREE]);
    respond("library_refresh", [call, ...THREE]);
    respond("upload_list", [upload({ title: "Board call", imported: false, state: "failed", sessionId: "s1" })]);
    const opened = vi.fn();
    render(<WorkspaceV2 project={OMAR} projects={[OMAR]} onBack={vi.fn()} onOpenRecording={opened} onLibrary={vi.fn()} onOpenProject={vi.fn()} />);
    await act(flushAsync);
    await act(flushAsync);
    expect(screen.getAllByText("Board call")).toHaveLength(1);
    expect(titles()).toEqual(["Kickoff with Omar", "Pricing call", "Contract review"]);
    expect(screen.getByRole("tab", { name: /^Recordings/ })).toHaveTextContent("4");
    fireEvent.click(within(screen.getByRole("list", { name: "Not uploaded" })).getByRole("button", { name: "Open" }));
    expect(opened).toHaveBeenCalledWith("s1");
    // Tried again, it is on its way: its own row is back.
    await act(() => emitEvent("uploads:changed", [upload({ title: "Board call", imported: false, state: "queued", sessionId: "s1" })]));
    await act(flushAsync);
    expect(screen.queryByRole("list", { name: "Not uploaded" })).toBeNull();
    expect(titles()).toContain("Board call");
  });

  it("a burst of changes is read once more at the end, never once each", async () => {
    await show();
    const before = callsOf("library_list").length;
    await act(async () => {
      for (let n = 0; n < 20; n++) void emitEvent("library:updated", 1);
    });
    await act(flushAsync);
    expect(callsOf("library_list").length - before).toBeLessThanOrEqual(2);
  });

  it("syncs at once when the window comes back to the front; not when it was only behind", async () => {
    await show();
    const front = vi.spyOn(document, "hasFocus").mockReturnValue(false);
    const before = callsOf("library_refresh").length;
    await act(async () => void window.dispatchEvent(new Event("focus")));
    await act(flushAsync);
    expect(callsOf("library_refresh").length).toBe(before);
    front.mockReturnValue(true);
    await act(async () => void window.dispatchEvent(new Event("focus")));
    await act(flushAsync);
    expect(callsOf("library_refresh").length).toBe(before + 1);
  });

  it("every 10 s while the window is in front it asks the server, so another device's recording arrives; not while it is behind", async () => {
    vi.useFakeTimers({ toFake: ["setInterval", "clearInterval"] });
    const front = vi.spyOn(document, "hasFocus").mockReturnValue(true);
    await show();
    const start = callsOf("library_refresh").length;
    respond("library_refresh", [makeItem("p", { title: "Call from the phone", ...inOmar }), ...THREE]);
    respond("library_list", [makeItem("p", { title: "Call from the phone", ...inOmar }), ...THREE]);
    await act(async () => void vi.advanceTimersByTime(LIVE_FALLBACK_MS));
    await act(flushAsync);
    expect(callsOf("library_refresh").length).toBe(start + 1);
    // Quiet: the window hears library:updated only when something changed (the core's library_refresh), and reads the
    // list then; a check that brought nothing leaves the list as it is.
    expect(callsOf("library_refresh").at(-1)).toEqual({ quiet: true });
    expect(titles()).not.toContain("Call from the phone");
    await act(() => emitEvent("library:updated", 1));
    await act(flushAsync);
    expect(titles()).toContain("Call from the phone");
    front.mockReturnValue(false);
    await act(async () => void vi.advanceTimersByTime(LIVE_FALLBACK_MS * 3));
    await act(flushAsync);
    expect(callsOf("library_refresh").length).toBe(start + 1);
  });

  it("a file sent with a request link shows in Files without opening the project again", async () => {
    await show();
    await act(async () => void screen.getByRole("tab", { name: /^Files/ }).click());
    await act(flushAsync);
    expect(screen.queryByText("Invoice from Omar.pdf")).toBeNull();
    respond("client_workspace", { data: WS([{ id: "f9", name: "Invoice from Omar.pdf", mime: "application/pdf", size_bytes: 9000, pages: 1, status: "ready", error: null, instructions: false }]) });
    await changed(THREE);
    expect(screen.getByText("Invoice from Omar.pdf")).toBeInTheDocument();
    expect(screen.getByRole("tab", { name: /^Files/ })).toHaveTextContent("1");
  });
});
