// The Library's waiting line ("2 calls waiting · Review", v1.5) with its list, and "Uploads that need you" (contract
// 5.3 item 1), driven through the Library screen with the same commands and events the Rust core uses.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { act, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { LibraryView } from "./LibraryView";
import type { PendingFocus } from "./LibraryQueue";
import type { PendingItem, UploadItem } from "../../lib/ipc";
import { callsOf, emitEvent, fail, flushAsync, listenerCount, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeItem, makePendingItem, makeUploadItem, anyTarget } from "../../test/fixtures";
import { answerConfirm } from "../../test/confirm";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const NOW = new Date(2026, 9, 24, 12, 0, 0);
const local = (hour: number, minute = 0) => new Date(2026, 9, 24, hour, minute).toISOString();
const CLIENTS = { data: [{ id: "c1", name: "Acme Holdings", keyterm_count: 4 }, { id: "c2", name: "Northwind", keyterm_count: 0 }] };
const DISCARD = "Discard this recording? It can't be undone.";
/** The waiting list's Delete asks this (the call choice's words); a failed upload's Discard keeps DISCARD. */
const DELETE = "Delete this recording? You can undo it for a few seconds.";

const scrollIntoView = vi.fn();

function mockBackend(pending: PendingItem[] = [], uploads: UploadItem[] = []) {
  respond("library_list", [makeItem("a", { title: "Zoom with Acme" })]);
  respond("library_refresh", [makeItem("a", { title: "Zoom with Acme" })]);
  respond("transcript_detail", { id: "t", kind: "final", provider: "p", status: "completed", language: null, text: null, segments: [] });
  respond("session_detail", {});
  respond("pending_list", pending);
  respond("upload_list", uploads);
  respond("list_clients", CLIENTS);
  respond("pending_keep", undefined);
  respond("pending_discard", undefined);
  respond("pending_delete", 1);
  respond("pending_delete_undo", 1);
  respond("pending_keep_audio", undefined);
  respond("upload_retry", undefined);
  respond("upload_discard", undefined);
}

const reviewButton = () => screen.getByRole("button", { name: /^(Review|Hide)$/ });
/** The slim "N calls waiting · Review" line (the large waiting card is gone since v1.5). */
const waitingLine = () => screen.queryByTestId("waiting-line");

/**
 * Renders the Library and, unless `open: false`, opens the waiting list with Review (a focus request may already
 * have opened it), so the tests below can reach each row.
 */
async function renderLibrary(pending: PendingItem[] = [], uploads: UploadItem[] = [], focus: PendingFocus | null = null, { open = true } = {}) {
  mockBackend(pending, uploads);
  const notify = vi.fn();
  const view = render(<LibraryView notify={notify} focus={focus} />);
  await flushAsync();
  if (open && pending.length > 0 && reviewButton().getAttribute("aria-expanded") === "false") fireEvent.click(reviewButton());
  return { notify, ...view };
}

const row = (id: string) => screen.getByTestId(`pending-${id}`);
const uploadRow = (id: string) => screen.getByTestId(`upload-${id}`);

beforeEach(() => {
  resetTauriMock();
  vi.useFakeTimers({ toFake: ["Date"], now: NOW });
  scrollIntoView.mockClear();
  Object.defineProperty(Element.prototype, "scrollIntoView", { configurable: true, value: scrollIntoView });
});

afterEach(async () => {
  await flushAsync();
  vi.useRealTimers();
  vi.restoreAllMocks();
});

describe("Waiting recordings", () => {
  it("is absent when nothing waits", async () => {
    await renderLibrary();
    expect(waitingLine()).not.toBeInTheDocument();
    expect(callsOf("pending_list")).toHaveLength(1);
    expect(callsOf("upload_list")).toHaveLength(1);
  });

  it("sits above the recordings in the list as one slim line with a count", async () => {
    await renderLibrary([makePendingItem("p1"), makePendingItem("p2")]);
    const list = screen.getByTestId("library-list");
    const heading = within(list).getByRole("heading", { name: "2 calls waiting" });
    expect(heading.closest("[data-testid='waiting-line']")).toBe(waitingLine());
    const recording = await within(list).findByText("Zoom with Acme");
    expect(heading.compareDocumentPosition(recording) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
  });

  it("leaves out a recording whose after-call chip still counts down (it keeps itself)", async () => {
    await renderLibrary([makePendingItem("p1", { deadlineAt: "2026-10-24T12:00:10Z" })], [], null, { open: false });
    expect(waitingLine()).not.toBeInTheDocument();
    await emitEvent("pending:changed", [makePendingItem("p1", { deadlineAt: "2026-10-24T12:00:10Z" }), makePendingItem("p2")]);
    expect(waitingLine()).toHaveTextContent("1 call waiting·Review");
    fireEvent.click(reviewButton());
    expect(row("p2")).toBeInTheDocument();
    expect(screen.queryByTestId("pending-p1")).not.toBeInTheDocument();
  });

  it("shows source, title, start time, duration, client and the first caption line", async () => {
    await renderLibrary([
      makePendingItem("p1", { startedAt: local(9, 30), durationMs: 750_000, clientName: "Acme Holdings", clientId: "c1" }),
      makePendingItem("p2", { title: "Budget review", sourceApp: "google_meet", startedAt: local(8), durationMs: 65_000, firstLine: null }),
      makePendingItem("p3", { mode: "mic_note", sourceApp: "voice_note", startedAt: local(7), durationMs: 0 }),
    ]);
    expect(within(row("p1")).getByText("Zoom call")).toBeInTheDocument();
    expect(within(row("p1")).getByText("Zoom · Today · 9:30 AM · 12:30 · Acme Holdings")).toBeInTheDocument();
    expect(within(row("p1")).getByText("Thanks for joining, shall we start with the invoice?")).toBeInTheDocument();
    expect(within(row("p2")).getByText("Budget review")).toBeInTheDocument();
    expect(within(row("p2")).getByText("Google Meet · Today · 8:00 AM · 1:05")).toBeInTheDocument();
    expect(row("p2").querySelector(".item-preview")).toBeNull();
    expect(within(row("p3")).getByText("Voice note")).toBeInTheDocument();
    expect(within(row("p3")).getByText("Voice note · Today · 7:00 AM · 0:00")).toBeInTheDocument();
    expect(screen.getByRole("group", { name: "Budget review" })).toBe(row("p2"));
  });

  it("REC-02: Record now's recording in the room waits as a Recording, never a voice note or Other", async () => {
    await renderLibrary([makePendingItem("p4", { mode: "mic_note", sourceApp: "other", startedAt: local(7), durationMs: 65_000, firstLine: null })]);
    expect(within(row("p4")).getByText("Recording")).toBeInTheDocument();
    expect(within(row("p4")).getByText("Recording · Today · 7:00 AM · 1:05")).toBeInTheDocument();
    expect(row("p4").textContent).not.toMatch(/Voice note|Other/);
  });

  it("REC-02: a call from another app keeps one name on its row: Other call, from Other", async () => {
    await renderLibrary([makePendingItem("p5", { mode: "call", sourceApp: "other", startedAt: local(7), durationMs: 65_000, firstLine: null })]);
    expect(within(row("p5")).getByText("Other call")).toBeInTheDocument();
    expect(within(row("p5")).getByText("Other · Today · 7:00 AM · 1:05")).toBeInTheDocument();
    expect(row("p5").textContent).not.toMatch(/Recording/);
  });

  it("keeps a recording: calls pending_keep with its id, removes the row and confirms", async () => {
    const { notify } = await renderLibrary([makePendingItem("p1"), makePendingItem("p2")]);
    fireEvent.click(within(row("p1")).getByRole("button", { name: "Transcribe" }));
    await waitFor(() => expect(callsOf("pending_keep")).toEqual([{ id: "p1" }]));
    await waitFor(() => expect(screen.queryByTestId("pending-p1")).not.toBeInTheDocument());
    expect(row("p2")).toBeInTheDocument();
    expect(notify).toHaveBeenCalledWith("Transcribing…", false, { kind: "library", view: null });
  });

  it("reports a recording that is no longer waiting and re-reads the list", async () => {
    const { notify } = await renderLibrary([makePendingItem("p1")]);
    fail("pending_keep", "This recording is no longer waiting.");
    respond("pending_list", []);
    fireEvent.click(within(row("p1")).getByRole("button", { name: "Transcribe" }));
    await waitFor(() => expect(notify).toHaveBeenCalledWith("This recording is no longer waiting.", true));
    await waitFor(() => expect(screen.queryByTestId("pending-p1")).not.toBeInTheDocument());
    expect(callsOf("pending_list")).toHaveLength(2);
  });

  it("asks before deleting, deletes only when confirmed, and then says Deleted · Undo, which brings it back", async () => {
    const confirm = answerConfirm().mockReturnValueOnce(false).mockReturnValueOnce(true);
    const { notify } = await renderLibrary([makePendingItem("p1")]);
    fireEvent.click(within(row("p1")).getByRole("button", { name: "Delete" }));
    expect(confirm).toHaveBeenCalledWith(DELETE);
    await flushAsync();
    expect(callsOf("pending_delete")).toHaveLength(0);
    expect(row("p1")).toBeInTheDocument();
    fireEvent.click(within(row("p1")).getByRole("button", { name: "Delete" }));
    await waitFor(() => expect(callsOf("pending_delete")).toEqual([{ ids: ["p1"] }]));
    await waitFor(() => expect(waitingLine()).not.toBeInTheDocument());
    expect(callsOf("pending_discard"), "never the immediate delete").toHaveLength(0);
    const [text, error, target] = notify.mock.calls.at(-1)!;
    expect([text, error]).toEqual(["Deleted · Undo", false]);
    respond("pending_list", [makePendingItem("p1")]);
    target.run();
    await waitFor(() => expect(callsOf("pending_delete_undo")).toEqual([{ ids: ["p1"] }]));
    await waitFor(() => expect(waitingLine()).toBeInTheDocument());
    expect(callsOf("pending_keep")).toHaveLength(0);
  });

  it("a recording whose Delete was still waiting when EchoLedger closed says so on its row", async () => {
    await renderLibrary([makePendingItem("p1", { restoredDelete: true }), makePendingItem("p2")]);
    expect(within(row("p1")).getByTestId("restored-delete")).toHaveTextContent("Deleted just before EchoLedger closed. Choose again.");
    expect(within(row("p2")).queryByTestId("restored-delete")).toBeNull();
    for (const name of ["Transcribe", "Save audio only", "Delete"]) expect(within(row("p1")).getByRole("button", { name })).toBeInTheDocument();
  });

  it("a recording of another account says only that, and can be kept or deleted: no name, project or language of it", async () => {
    const theirs = makePendingItem("p2", { title: null, callerName: null, clientId: null, clientName: null, firstLine: null, recovered: true, someoneElses: true });
    // Asked for with its title open, as the card after the call does.
    await renderLibrary([makePendingItem("p1", { title: "Board call" }), theirs, makePendingItem("p3")], [], { id: "p2", rename: true, seq: 1 });
    await waitFor(() => expect(row("p2")).toHaveClass("highlight"));
    expect(within(row("p2")).getByTestId("someone-elses")).toHaveTextContent("This recording may have been made with another account. You can keep it or delete it.");
    expect(row("p2")).not.toHaveTextContent("Recovered after a problem");
    for (const name of ["Rename", "Choose project"]) {
      expect(within(row("p2")).queryByRole("button", { name })).toBeNull();
      expect(within(row("p1")).getByRole("button", { name })).toBeInTheDocument();
    }
    expect(within(row("p2")).queryByRole("combobox")).toBeNull();
    expect(within(row("p2")).queryByRole("textbox")).toBeNull();
    for (const name of ["Transcribe", "Save audio only", "Delete"]) expect(within(row("p2")).getByRole("button", { name })).toBeEnabled();
    fireEvent.click(screen.getByRole("button", { name: "Transcribe all" }));
    await waitFor(() => expect(callsOf("pending_keep")).toEqual([{ id: "p1" }, { id: "p3" }]));
    await waitFor(() => expect(screen.queryByRole("button", { name: "Transcribe all" })).toBeNull());
    expect(row("p2")).toBeInTheDocument();
  });

  it("a title still being typed as another person signs in is not sent for their list", async () => {
    await renderLibrary([makePendingItem("p1", { title: "Board call" })], [], { id: "p1", rename: true, seq: 1 });
    const field = within(row("p1")).getByRole("textbox", { name: "Title" });
    fireEvent.change(field, { target: { value: "Rent of Zainab" } });
    await emitEvent("pending:changed", [makePendingItem("p1", { title: null, callerName: null, clientName: null, firstLine: null, someoneElses: true })]);
    fireEvent.blur(field);
    await flushAsync();
    expect(callsOf("pending_rename")).toEqual([]);
    expect(row("p1")).not.toHaveTextContent("Zainab");
  });

  it("Save audio only keeps one as audio, not transcribed", async () => {
    const { notify } = await renderLibrary([makePendingItem("p1")]);
    fireEvent.click(within(row("p1")).getByRole("button", { name: "Save audio only" }));
    await waitFor(() => expect(callsOf("pending_keep_audio")).toEqual([{ id: "p1" }]));
    expect(notify).toHaveBeenCalledWith("Saved as audio", false, { kind: "library", view: null });
    expect(callsOf("pending_keep")).toHaveLength(0);
  });

  it("disables the row's buttons while a command runs", async () => {
    let release: (v: unknown) => void = () => undefined;
    await renderLibrary([makePendingItem("p1")]);
    respondWith("pending_keep", () => new Promise((resolve) => (release = resolve)));
    fireEvent.click(within(row("p1")).getByRole("button", { name: "Transcribe" }));
    await waitFor(() => expect(within(row("p1")).getByRole("button", { name: "Delete" })).toBeDisabled());
    await act(async () => release(undefined));
    await waitFor(() => expect(screen.queryByTestId("pending-p1")).not.toBeInTheDocument());
  });

  it("follows pending:changed from the core and stops listening on unmount", async () => {
    const { unmount } = await renderLibrary([makePendingItem("p1")]);
    await emitEvent("pending:changed", [makePendingItem("p9", { title: "New call" })]);
    expect(screen.queryByTestId("pending-p1")).not.toBeInTheDocument();
    expect(within(row("p9")).getByText("New call")).toBeInTheDocument();
    await emitEvent("pending:changed", []);
    expect(waitingLine()).not.toBeInTheDocument();
    expect(listenerCount("pending:changed")).toBe(1);
    expect(listenerCount("uploads:changed")).toBe(1);
    unmount();
    await waitFor(() => expect(listenerCount("pending:changed")).toBe(0));
    expect(listenerCount("uploads:changed")).toBe(0);
  });

  it("stays usable when the core cannot list pending items", async () => {
    mockBackend();
    fail("pending_list", "state not ready");
    fail("upload_list", "state not ready");
    render(<LibraryView notify={vi.fn()} />);
    expect(await screen.findByText("Zoom with Acme")).toBeInTheDocument();
    expect(waitingLine()).not.toBeInTheDocument();
  });
});

describe("Waiting recordings: slim line", () => {
  const items = () => [
    makePendingItem("p1", { startedAt: local(9, 30), durationMs: 36_000 }),
    makePendingItem("p2", { startedAt: local(8), durationMs: 102_000 }),
  ];

  it("shows one slim line, collapsed, with no rows", async () => {
    await renderLibrary(items(), [], null, { open: false });
    expect(waitingLine()).toHaveTextContent("2 calls waiting·Review");
    expect(waitingLine()).toHaveAttribute("title", "2 calls waiting · oldest Oct 24 · 2:18 total");
    expect(screen.queryByText("Waiting for your decision")).not.toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Review" })).toHaveAttribute("aria-expanded", "false");
    expect(screen.queryByTestId("pending-p1")).not.toBeInTheDocument();
    expect(screen.queryByTestId("pending-p2")).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Transcribe all" })).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Delete all" })).not.toBeInTheDocument();
  });

  it("opens the list with Review and closes it with Hide", async () => {
    await renderLibrary(items(), [], null, { open: false });
    fireEvent.click(screen.getByRole("button", { name: "Review" }));
    const hide = screen.getByRole("button", { name: "Hide" });
    expect(hide).toHaveAttribute("aria-expanded", "true");
    expect(row("p1")).toBeInTheDocument();
    expect(row("p2")).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Transcribe all" })).toBeInTheDocument();
    expect(screen.getByRole("button", { name: "Delete all" })).toBeInTheDocument();
    fireEvent.click(hide);
    expect(screen.getByRole("button", { name: "Review" })).toHaveAttribute("aria-expanded", "false");
    expect(screen.queryByTestId("pending-p1")).not.toBeInTheDocument();
    expect(waitingLine()).toBeInTheDocument();
  });

  it("follows the list in the line and says recordings once a voice note waits", async () => {
    await renderLibrary(items(), [], null, { open: false });
    await emitEvent("pending:changed", [...items(), makePendingItem("p3", { mode: "mic_note", sourceApp: "voice_note", startedAt: local(7), durationMs: 0 })]);
    expect(screen.getByRole("heading", { name: "3 recordings waiting" })).toBeInTheDocument();
    expect(waitingLine()).toHaveAttribute("title", "3 recordings waiting · oldest Oct 24 · 2:18 total");
    await emitEvent("pending:changed", [makePendingItem("p1")]);
    expect(screen.getByRole("heading", { name: "1 call waiting" })).toBeInTheDocument();
  });

  it("transcribes every recording with Transcribe all", async () => {
    const { notify } = await renderLibrary(items());
    fireEvent.click(screen.getByRole("button", { name: "Transcribe all" }));
    await waitFor(() => expect(callsOf("pending_keep")).toEqual([{ id: "p1" }, { id: "p2" }]));
    await waitFor(() => expect(waitingLine()).not.toBeInTheDocument());
    expect(notify).toHaveBeenCalledWith("Transcribing 2 recordings", false, { kind: "library", view: null });
    expect(callsOf("pending_discard")).toHaveLength(0);
  });

  it("reports a recording Transcribe all could not send and still sends the rest", async () => {
    const { notify } = await renderLibrary(items());
    respondWith("pending_keep", ({ id }) => (id === "p1" ? Promise.reject("This recording is no longer waiting.") : undefined));
    respond("pending_list", [makePendingItem("p2")]);
    fireEvent.click(screen.getByRole("button", { name: "Transcribe all" }));
    await waitFor(() => expect(callsOf("pending_keep")).toEqual([{ id: "p1" }, { id: "p2" }]));
    await waitFor(() => expect(notify).toHaveBeenCalledWith("Transcribing 1 recording", false, anyTarget));
    expect(notify).toHaveBeenCalledWith("This recording is no longer waiting.", true);
  });

  it("asks once before Delete all, which can be undone like every Delete: Deleted 2 recordings · Undo", async () => {
    const confirm = answerConfirm().mockReturnValue(true);
    const { notify } = await renderLibrary(items());
    respond("pending_delete", 2);
    respond("pending_delete_undo", 2);
    fireEvent.click(screen.getByRole("button", { name: "Delete all" }));
    expect(confirm).toHaveBeenCalledTimes(1);
    expect(confirm).toHaveBeenCalledWith("Delete all 2 recordings? You can undo it for a few seconds.");
    await waitFor(() => expect(callsOf("pending_delete")).toEqual([{ ids: ["p1", "p2"] }]));
    await waitFor(() => expect(waitingLine()).not.toBeInTheDocument());
    expect(callsOf("pending_discard"), "never the immediate delete").toHaveLength(0);
    const [text, , target] = notify.mock.calls.at(-1)!;
    expect(text).toBe("Deleted 2 recordings · Undo");
    target.run();
    await waitFor(() => expect(callsOf("pending_delete_undo")).toEqual([{ ids: ["p1", "p2"] }]));
    expect(callsOf("pending_keep")).toHaveLength(0);
  });

  it("Save all as audio only keeps every one as audio, not transcribed", async () => {
    const { notify } = await renderLibrary(items());
    fireEvent.click(screen.getByRole("button", { name: "Save all as audio only" }));
    await waitFor(() => expect(callsOf("pending_keep_audio")).toEqual([{ id: "p1" }, { id: "p2" }]));
    expect(notify).toHaveBeenCalledWith("Saved 2 recordings as audio", false, { kind: "library", view: null });
  });

  it("deletes nothing when Delete all is cancelled", async () => {
    const confirm = answerConfirm().mockReturnValue(false);
    const { notify } = await renderLibrary(items());
    fireEvent.click(screen.getByRole("button", { name: "Delete all" }));
    expect(confirm).toHaveBeenCalledTimes(1);
    await flushAsync();
    expect(callsOf("pending_delete")).toHaveLength(0);
    expect(row("p1")).toBeInTheDocument();
    expect(row("p2")).toBeInTheDocument();
    expect(notify).not.toHaveBeenCalled();
  });

  it("disables Transcribe all, Delete all and the rows while Transcribe all runs", async () => {
    let release: (v: unknown) => void = () => undefined;
    await renderLibrary(items());
    respondWith("pending_keep", () => new Promise((resolve) => (release = resolve)));
    fireEvent.click(screen.getByRole("button", { name: "Transcribe all" }));
    await waitFor(() => expect(screen.getByRole("button", { name: "Delete all" })).toBeDisabled());
    expect(screen.getByRole("button", { name: "Transcribe all" })).toBeDisabled();
    expect(within(row("p2")).getByRole("button", { name: "Transcribe" })).toBeDisabled();
    await act(async () => release(undefined));
    await act(async () => release(undefined));
    await waitFor(() => expect(waitingLine()).not.toBeInTheDocument());
  });

  it("starts collapsed again once the list empties and a new recording arrives", async () => {
    await renderLibrary(items());
    await emitEvent("pending:changed", []);
    await emitEvent("pending:changed", [makePendingItem("p9")]);
    expect(screen.getByRole("button", { name: "Review" })).toHaveAttribute("aria-expanded", "false");
    expect(screen.queryByTestId("pending-p9")).not.toBeInTheDocument();
  });
});

describe("Waiting recordings: rename", () => {
  const titleBox = (id: string) => within(row(id)).getByRole("textbox", { name: "Title" });

  it("opens the title for editing with the current title, focused", async () => {
    await renderLibrary([makePendingItem("p1", { title: "Weekly sync" })]);
    fireEvent.click(within(row("p1")).getByRole("button", { name: "Rename" }));
    expect(titleBox("p1")).toHaveValue("Weekly sync");
    expect(titleBox("p1")).toHaveFocus();
    expect(titleBox("p1")).toHaveAttribute("maxLength", "200");
    // An Urdu title is typed right to left, like the Library's own title field.
    expect(titleBox("p1")).toHaveAttribute("dir", "auto");
  });

  it("saves on Enter with pending_rename and shows the title the core returns", async () => {
    await renderLibrary([makePendingItem("p1")]);
    respondWith("pending_rename", ({ id, title }) => makePendingItem(id as string, { title: title as string }));
    fireEvent.click(within(row("p1")).getByRole("button", { name: "Rename" }));
    expect(titleBox("p1")).toHaveValue("");
    expect(titleBox("p1")).toHaveAttribute("placeholder", "Zoom call");
    const box = titleBox("p1");
    fireEvent.change(box, { target: { value: "  Invoice call with Acme  " } });
    fireEvent.keyDown(box, { key: "Enter" });
    fireEvent.blur(box); // the field leaving the page must not save a second time
    await waitFor(() => expect(within(row("p1")).getByText("Invoice call with Acme")).toBeInTheDocument());
    expect(callsOf("pending_rename")).toEqual([{ id: "p1", title: "Invoice call with Acme" }]);
    expect(within(row("p1")).queryByRole("textbox")).not.toBeInTheDocument();
  });

  it("saves when the field loses focus", async () => {
    await renderLibrary([makePendingItem("p1", { title: "Old" })]);
    respondWith("pending_rename", ({ id, title }) => makePendingItem(id as string, { title: title as string }));
    fireEvent.click(within(row("p1")).getByRole("button", { name: "Rename" }));
    fireEvent.change(titleBox("p1"), { target: { value: "New" } });
    fireEvent.blur(titleBox("p1"));
    await waitFor(() => expect(callsOf("pending_rename")).toEqual([{ id: "p1", title: "New" }]));
  });

  it("clears a title by saving an empty one (the core stores none)", async () => {
    await renderLibrary([makePendingItem("p1", { title: "Old" })]);
    respondWith("pending_rename", ({ id }) => makePendingItem(id as string, { title: null }));
    fireEvent.click(within(row("p1")).getByRole("button", { name: "Rename" }));
    fireEvent.change(titleBox("p1"), { target: { value: "   " } });
    fireEvent.keyDown(titleBox("p1"), { key: "Enter" });
    await waitFor(() => expect(within(row("p1")).getByText("Zoom call")).toBeInTheDocument());
    expect(callsOf("pending_rename")).toEqual([{ id: "p1", title: "" }]);
  });

  it("cancels with Escape and sends nothing for an unchanged title", async () => {
    await renderLibrary([makePendingItem("p1", { title: "Same" })]);
    fireEvent.click(within(row("p1")).getByRole("button", { name: "Rename" }));
    fireEvent.change(titleBox("p1"), { target: { value: "Changed" } });
    fireEvent.keyDown(titleBox("p1"), { key: "Escape" });
    expect(within(row("p1")).getByText("Same")).toBeInTheDocument();
    fireEvent.click(within(row("p1")).getByRole("button", { name: "Rename" }));
    fireEvent.keyDown(titleBox("p1"), { key: "Enter" });
    await flushAsync();
    expect(callsOf("pending_rename")).toHaveLength(0);
  });

  it("reports a title the core refuses and keeps the old one", async () => {
    const { notify } = await renderLibrary([makePendingItem("p1", { title: "Old" })]);
    fail("pending_rename", "Use 200 characters or fewer.");
    fireEvent.click(within(row("p1")).getByRole("button", { name: "Rename" }));
    fireEvent.change(titleBox("p1"), { target: { value: "x".repeat(200) } });
    fireEvent.keyDown(titleBox("p1"), { key: "Enter" });
    await waitFor(() => expect(notify).toHaveBeenCalledWith("Use 200 characters or fewer.", true));
    expect(within(row("p1")).getByText("Old")).toBeInTheDocument();
  });
});

describe("Waiting recordings: assign client", () => {
  const clientSelect = (id: string) => within(row(id)).getByRole("combobox", { name: "Project" });

  it("loads the clients once and offers No project first", async () => {
    await renderLibrary([makePendingItem("p1"), makePendingItem("p2")]);
    expect(callsOf("list_clients")).toHaveLength(0);
    fireEvent.click(within(row("p1")).getByRole("button", { name: "Choose project" }));
    await waitFor(() => expect([...(clientSelect("p1") as HTMLSelectElement).options].map((o) => o.text)).toEqual(["No project", "Acme Holdings", "Northwind"]));
    expect(clientSelect("p1")).toHaveValue("");
    expect(within(row("p1")).getByRole("button", { name: "Choose project" })).toHaveAttribute("aria-expanded", "true");
    fireEvent.click(within(row("p1")).getByRole("button", { name: "Choose project" }));
    expect(within(row("p1")).queryByRole("combobox", { name: "Project" })).not.toBeInTheDocument();
    fireEvent.click(within(row("p2")).getByRole("button", { name: "Choose project" }));
    expect(clientSelect("p2")).toBeInTheDocument();
    expect(callsOf("list_clients")).toHaveLength(1);
  });

  it("assigns the chosen client and shows its name", async () => {
    await renderLibrary([makePendingItem("p1")]);
    respondWith("pending_assign_client", ({ id, clientId }) => makePendingItem(id as string, { clientId: clientId as string, clientName: "Northwind" }));
    fireEvent.click(within(row("p1")).getByRole("button", { name: "Choose project" }));
    await waitFor(() => expect(within(clientSelect("p1")).getByRole("option", { name: "Northwind" })).toBeInTheDocument());
    fireEvent.change(clientSelect("p1"), { target: { value: "c2" } });
    await waitFor(() => expect(callsOf("pending_assign_client")).toEqual([{ id: "p1", clientId: "c2" }]));
    await waitFor(() => expect(within(row("p1")).getByText(/· Northwind$/)).toBeInTheDocument());
    expect(within(row("p1")).queryByRole("combobox", { name: "Project" })).not.toBeInTheDocument();
  });

  it("the language chip sets the language Keep uses and offers to remember it for the client", async () => {
    respond("list_clients", { data: [{ id: "c1", name: "Acme Holdings", language: null }] });
    respond("client_update", { data: { id: "c1", name: "Acme Holdings", language: "ur" } });
    await renderLibrary([makePendingItem("p1", { clientId: "c1", clientName: "Acme Holdings" })]);
    respondWith("pending_set_language", ({ id, language }) => makePendingItem(id as string, { clientId: "c1", clientName: "Acme Holdings", language: language as "ur" }));
    const select = within(row("p1")).getByRole("combobox", { name: "Language" });
    expect([...(select as HTMLSelectElement).options].map((o) => o.text)).toEqual(["Auto (English / Urdu / Arabic)", "English only", "Urdu (with English words)", "Arabic (with English words)", "French", "German", "Spanish", "Italian", "Portuguese", "Dutch", "Turkish", "Russian"]);
    fireEvent.change(select, { target: { value: "ur" } });
    await waitFor(() => expect(callsOf("pending_set_language")).toEqual([{ id: "p1", language: "ur" }]));
    await waitFor(() => expect(within(row("p1")).getByText("Use Urdu for Acme Holdings from now on?")).toBeInTheDocument());
    expect(within(row("p1")).getByRole("combobox", { name: "Language" })).toHaveValue("ur");
    fireEvent.click(within(row("p1")).getByRole("button", { name: "Yes" }));
    await waitFor(() => expect(callsOf("client_update")).toEqual([{ id: "c1", patch: { language: "ur" } }]));
  });

  it("D-038: the closed language chip says the short name, a screen reader hears the full choice, and focus shows on the chip", async () => {
    await renderLibrary([makePendingItem("p1"), makePendingItem("p2", { language: "ur" })]);
    const select = within(row("p1")).getByRole("combobox", { name: "Language" }) as HTMLSelectElement;
    const chip = select.closest(".queue-language") as HTMLElement;
    // The chip around the select shows "Auto", not "Auto (English / Urdu / Arabic)" cut to "Auto (English / Urdu / Ara…".
    expect(chip).not.toBe(select);
    const shown = chip.querySelector(".queue-language-label");
    expect(shown).toHaveTextContent(/^Auto$/);
    expect(shown).toHaveAttribute("aria-hidden", "true");
    // The select keeps its own name and value: a screen reader hears the whole choice, and its list is unchanged.
    expect(select.selectedOptions[0].text).toBe("Auto (English / Urdu / Arabic)");
    expect(select).toHaveAttribute("title", "Language of the transcript");
    const urdu = within(row("p2")).getByRole("combobox", { name: "Language" }) as HTMLSelectElement;
    expect(urdu.selectedOptions[0].text).toBe("Urdu (with English words)");
    expect(urdu.closest(".queue-language")?.querySelector(".queue-language-label")).toHaveTextContent(/^Urdu$/);
    // The select lies transparent over the chip, and keyboard focus draws its ring on the chip.
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "../../styles.css"), "utf8");
    expect(css).toMatch(/\.queue-language > select\s*\{[^}]*position: absolute;[^}]*opacity: 0/);
    expect(css).toMatch(/\.queue-language:has\(> select:focus-visible\)\s*\{[^}]*outline: 2px solid var\(--focus\)/);
    // Its list keeps the list's own colours (not an active chip's accent), and the arrow sits at the end in right to left.
    expect(css).toMatch(/\.queue-language > select option\s*\{[^}]*color: var\(--text\);[^}]*background: var\(--surface\)/);
    expect(css).toMatch(/\[dir="rtl"\] \.chip\.queue-language\s*\{[^}]*background-position: 10px 50%, 15px 50%/);
  });

  it("sends an explicit null for No project", async () => {
    await renderLibrary([makePendingItem("p1", { clientId: "c1", clientName: "Acme Holdings" })]);
    respondWith("pending_assign_client", ({ id }) => makePendingItem(id as string));
    fireEvent.click(within(row("p1")).getByRole("button", { name: "Choose project" }));
    await waitFor(() => expect(clientSelect("p1")).toHaveValue("c1"));
    fireEvent.change(clientSelect("p1"), { target: { value: "" } });
    await waitFor(() => expect(callsOf("pending_assign_client")).toHaveLength(1));
    expect(JSON.stringify(callsOf("pending_assign_client")[0])).toBe('{"id":"p1","clientId":null}');
  });

  it("keeps a client the server no longer lists selectable by its cached name", async () => {
    await renderLibrary([makePendingItem("p1", { clientId: "gone", clientName: "Old client" })]);
    fireEvent.click(within(row("p1")).getByRole("button", { name: "Choose project" }));
    await waitFor(() => expect(within(clientSelect("p1")).getByRole("option", { name: "Acme Holdings" })).toBeInTheDocument());
    expect(clientSelect("p1")).toHaveValue("gone");
    expect(within(clientSelect("p1")).getByRole("option", { name: "Old client" })).toBeInTheDocument();
  });

  it("reports when the client list cannot be loaded and still offers No project", async () => {
    const { notify } = await renderLibrary([makePendingItem("p1")]);
    fail("list_clients", "Network error: offline");
    fireEvent.click(within(row("p1")).getByRole("button", { name: "Choose project" }));
    await waitFor(() => expect(notify).toHaveBeenCalledWith("Network error: offline", true));
    expect([...(clientSelect("p1") as HTMLSelectElement).options].map((o) => o.text)).toEqual(["No project"]);
  });
});

describe("Waiting recordings: opened from the after-call chip or the tray", () => {
  it("highlights the requested row, scrolls to it and opens its title when asked", async () => {
    await renderLibrary([makePendingItem("p1"), makePendingItem("p2")], [], { id: "p2", rename: true, seq: 1 });
    await waitFor(() => expect(row("p2")).toHaveClass("highlight"));
    expect(row("p1")).not.toHaveClass("highlight");
    expect(scrollIntoView).toHaveBeenCalledTimes(1);
    expect(scrollIntoView.mock.contexts[0]).toBe(row("p2"));
    expect(within(row("p2")).getByRole("textbox", { name: "Title" })).toHaveFocus();
  });

  it("tells the app once the request is handled", async () => {
    mockBackend([makePendingItem("p1")]);
    const handled = vi.fn();
    render(<LibraryView notify={vi.fn()} focus={{ id: "p1", rename: false, seq: 1 }} onFocusHandled={handled} />);
    await flushAsync();
    await waitFor(() => expect(handled).toHaveBeenCalledTimes(1));
    await emitEvent("pending:changed", [makePendingItem("p1"), makePendingItem("p2")]);
    expect(handled).toHaveBeenCalledTimes(1);
  });

  it("only highlights when rename is not asked for", async () => {
    await renderLibrary([makePendingItem("p1")], [], { id: "p1", rename: false, seq: 1 });
    await waitFor(() => expect(row("p1")).toHaveClass("highlight"));
    expect(within(row("p1")).queryByRole("textbox")).not.toBeInTheDocument();
  });

  it("waits for the list when the request arrives first, and applies each request once", async () => {
    let release: (v: unknown) => void = () => undefined;
    mockBackend();
    respondWith("pending_list", () => new Promise((resolve) => (release = resolve)));
    const view = render(<LibraryView notify={vi.fn()} focus={{ id: "p1", rename: false, seq: 1 }} />);
    await flushAsync();
    await act(async () => release([makePendingItem("p1")]));
    await waitFor(() => expect(row("p1")).toHaveClass("highlight"));
    await emitEvent("pending:changed", [makePendingItem("p1", { title: "Renamed" })]);
    expect(scrollIntoView).toHaveBeenCalledTimes(1);
    view.rerender(<LibraryView notify={vi.fn()} focus={{ id: "p1", rename: false, seq: 2 }} />);
    await flushAsync();
    expect(scrollIntoView).toHaveBeenCalledTimes(2);
  });

  it("asks the core once more when the requested recording is newer than its list", async () => {
    mockBackend([]);
    let calls = 0;
    respondWith("pending_list", () => (++calls === 1 ? [] : [makePendingItem("p5")]));
    render(<LibraryView notify={vi.fn()} focus={{ id: "p5", rename: false, seq: 1 }} />);
    await flushAsync();
    await waitFor(() => expect(row("p5")).toHaveClass("highlight"));
    expect(callsOf("pending_list")).toHaveLength(2);
  });

  it("drops the highlight after a few seconds", async () => {
    vi.useFakeTimers({ toFake: ["Date", "setTimeout", "clearTimeout"], now: NOW });
    await renderLibrary([makePendingItem("p1")], [], { id: "p1", rename: false, seq: 1 });
    await flushAsync();
    expect(row("p1")).toHaveClass("highlight");
    await act(async () => {
      vi.advanceTimersByTime(4_000);
    });
    expect(row("p1")).not.toHaveClass("highlight");
  });

  it("ignores a request for a recording that is not waiting", async () => {
    await renderLibrary([makePendingItem("p1")], [], { id: "decided", rename: true, seq: 1 });
    expect(row("p1")).not.toHaveClass("highlight");
    expect(scrollIntoView).not.toHaveBeenCalled();
  });
});

describe("Uploads that need you", () => {
  const failed = (id: string, overrides: Partial<UploadItem> = {}) =>
    makeUploadItem(id, { state: "failed", lastError: "The server could not verify this upload.", attempts: 3, startedAt: local(10), ...overrides });

  it("lists failed uploads with their last error, and nothing for queued or uploading ones", async () => {
    await renderLibrary([], [failed("u1"), makeUploadItem("u2", { state: "queued" }), makeUploadItem("u3", { state: "uploading" })]);
    const heading = screen.getByRole("heading", { name: "Uploads that need you" });
    expect(heading.closest(".queue-head")).toHaveTextContent("1");
    expect(within(uploadRow("u1")).getByText("Zoom call")).toBeInTheDocument();
    expect(within(uploadRow("u1")).getByText("Zoom · Today · 10:00 AM · 12:30")).toBeInTheDocument();
    expect(within(uploadRow("u1")).getByText("Upload interrupted. Your recording is safe on this computer.")).toHaveClass("error-text");
    expect(screen.queryByTestId("upload-u2")).not.toBeInTheDocument();
    expect(screen.queryByTestId("upload-u3")).not.toBeInTheDocument();
  });

  it("retries a failed upload and takes it off the list", async () => {
    await renderLibrary([], [failed("u1", { title: "Board call" })]);
    fireEvent.click(within(uploadRow("u1")).getByRole("button", { name: "Try again" }));
    await waitFor(() => expect(callsOf("upload_retry")).toEqual([{ id: "u1" }]));
    await waitFor(() => expect(screen.queryByRole("heading", { name: "Uploads that need you" })).not.toBeInTheDocument());
  });

  it("reports an upload that left the queue and re-reads it", async () => {
    const { notify } = await renderLibrary([], [failed("u1")]);
    fail("upload_retry", "This upload is no longer in the queue.");
    respond("upload_list", []);
    fireEvent.click(within(uploadRow("u1")).getByRole("button", { name: "Try again" }));
    await waitFor(() => expect(notify).toHaveBeenCalledWith("This upload is no longer in the queue.", true));
    await waitFor(() => expect(screen.queryByTestId("upload-u1")).not.toBeInTheDocument());
    expect(callsOf("upload_list")).toHaveLength(2);
  });

  it("asks before discarding a failed upload", async () => {
    const confirm = answerConfirm().mockReturnValueOnce(false).mockReturnValueOnce(true);
    const { notify } = await renderLibrary([], [failed("u1")]);
    fireEvent.click(within(uploadRow("u1")).getByRole("button", { name: "Discard" }));
    expect(confirm).toHaveBeenCalledWith(DISCARD);
    await flushAsync();
    expect(callsOf("upload_discard")).toHaveLength(0);
    fireEvent.click(within(uploadRow("u1")).getByRole("button", { name: "Discard" }));
    await waitFor(() => expect(callsOf("upload_discard")).toEqual([{ id: "u1" }]));
    await waitFor(() => expect(screen.queryByTestId("upload-u1")).not.toBeInTheDocument());
    expect(notify).toHaveBeenCalledWith("Discarded", false, anyTarget);
  });

  it("shows an upload the server is still checking, without actions", async () => {
    await renderLibrary([], [makeUploadItem("u1", { state: "verifying", title: "Long call" })]);
    expect(within(uploadRow("u1")).getByText("Checking upload…")).toBeInTheDocument();
    expect(within(uploadRow("u1")).getByText("Long call")).toBeInTheDocument();
    expect(within(uploadRow("u1")).queryByRole("button")).not.toBeInTheDocument();
    expect(screen.queryByRole("heading", { name: "Uploads that need you" })).not.toBeInTheDocument();
  });

  it("follows uploads:changed from the core", async () => {
    await renderLibrary([], []);
    await emitEvent("uploads:changed", [failed("u7", { lastError: "Server returned 413: too large" })]);
    expect(within(uploadRow("u7")).getByText("This file is too large for the server. It is still on this computer.")).toBeInTheDocument();
    await emitEvent("uploads:changed", [failed("u7", { state: "verifying" })]);
    expect(within(uploadRow("u7")).getByText("Checking upload…")).toBeInTheDocument();
  });

  it("discards a failed import without asking (the file is still on the computer)", async () => {
    const confirm = answerConfirm();
    await renderLibrary([], [failed("u1", { imported: true, sourceApp: "voice_note", title: "PTT-20261030-WA0003" })]);
    fireEvent.click(within(uploadRow("u1")).getByRole("button", { name: "Discard" }));
    await flushAsync();
    expect(confirm).not.toHaveBeenCalled();
    expect(callsOf("upload_discard")).toEqual([{ id: "u1" }]);
  });
});

describe("Waiting for another account (v1.5)", () => {
  const held = (id: string, overrides: Partial<UploadItem> = {}) =>
    makeUploadItem(id, { heldFor: "ayesha@example.test", startedAt: local(10), ...overrides });

  it("lists what was made while another account was signed in, says which, and nowhere else", async () => {
    await renderLibrary([], [held("h1"), held("h2", { state: "failed", lastError: "x" }), held("h3", { state: "verifying" }), held("h4", { imported: true })]);
    const section = screen.getByTestId("held-uploads");
    expect(within(section).getByRole("heading", { name: "Waiting for another account" }).closest(".queue-head")).toHaveTextContent("4");
    expect(section).toHaveTextContent(
      "4 recordings made while signed in as ayesha@example.test wait for that account. Sign out and sign in as ayesha@example.test to upload them, or discard them.",
    );
    expect(screen.queryByRole("heading", { name: "Uploads that need you" })).not.toBeInTheDocument();
    expect(screen.queryByRole("heading", { name: "Importing" })).not.toBeInTheDocument();
    expect(screen.queryByText("Checking upload…")).not.toBeInTheDocument();
    expect(within(uploadRow("h2")).queryByRole("button", { name: "Try again" })).not.toBeInTheDocument();
  });

  it("names one recording in the singular and discards it after asking", async () => {
    const confirm = answerConfirm().mockReturnValue(true);
    await renderLibrary([], [held("h1", { title: "Board call" })]);
    expect(screen.getByTestId("held-uploads")).toHaveTextContent("1 recording made while signed in as ayesha@example.test waits for that account.");
    expect(screen.queryByRole("button", { name: /Discard all/ })).not.toBeInTheDocument();
    fireEvent.click(within(uploadRow("h1")).getByRole("button", { name: "Discard" }));
    expect(confirm).toHaveBeenCalledWith(DISCARD);
    await waitFor(() => expect(callsOf("upload_discard")).toEqual([{ id: "h1" }]));
    await waitFor(() => expect(screen.queryByTestId("held-uploads")).not.toBeInTheDocument());
  });

  it("discards every recording of one account with one question, and keeps the other account's", async () => {
    const confirm = answerConfirm().mockReturnValue(true);
    const { notify } = await renderLibrary([], [held("h1"), held("h2"), held("s1", { heldFor: "sara@example.test" })]);
    expect(screen.getAllByTestId("held-uploads")).toHaveLength(2);
    fireEvent.click(screen.getByRole("button", { name: "Discard all 2" }));
    expect(confirm).toHaveBeenCalledTimes(1);
    expect(confirm).toHaveBeenCalledWith("Discard all 2 recordings? It can't be undone.");
    await waitFor(() => expect(callsOf("upload_discard")).toEqual([{ id: "h1" }, { id: "h2" }]));
    await waitFor(() => expect(notify).toHaveBeenCalledWith("Discarded 2 recordings", false, anyTarget));
    expect(screen.getByRole("region", { name: "Waiting for sara@example.test" })).toBeInTheDocument();
    expect(screen.queryByRole("region", { name: "Waiting for ayesha@example.test" })).not.toBeInTheDocument();
  });
});

describe("Importing", () => {
  const imported = (id: string, overrides: Partial<UploadItem> = {}) =>
    makeUploadItem(id, { imported: true, sourceApp: "voice_note", durationMs: 0, title: `Note ${id}`, ...overrides });
  const progressOf = (id: string) => within(uploadRow(id)).getByRole("progressbar");

  it("lists each imported file with where it is, and no recording made here", async () => {
    await renderLibrary([], [
      imported("i1", { state: "uploading", progress: 40 }),
      imported("i2", { state: "queued" }),
      makeUploadItem("rec", { state: "uploading", progress: 10 }),
    ]);
    const heading = screen.getByRole("heading", { name: "Importing" });
    expect(heading.closest(".queue-head")).toHaveTextContent("2");
    expect(within(uploadRow("i1")).getByText("Note i1")).toBeInTheDocument();
    expect(within(uploadRow("i1")).getByText("Uploading 40%")).toBeInTheDocument();
    expect(progressOf("i1")).toHaveAttribute("aria-valuenow", "40");
    expect(within(uploadRow("i2")).getByText("Waiting to upload")).toBeInTheDocument();
    expect(progressOf("i2")).toHaveAttribute("aria-valuenow", "0");
    expect(screen.queryByTestId("upload-rec")).not.toBeInTheDocument();
  });

  it("moves each file along as the core reports its progress", async () => {
    await renderLibrary([], [imported("i1", { state: "queued" })]);
    await emitEvent("uploads:changed", [imported("i1", { state: "uploading", progress: null })]);
    expect(within(uploadRow("i1")).getByText("Uploading…")).toBeInTheDocument();
    await emitEvent("uploads:changed", [imported("i1", { state: "uploading", progress: 75 })]);
    expect(within(uploadRow("i1")).getByText("Uploading 75%")).toBeInTheDocument();
    await emitEvent("uploads:changed", [imported("i1", { state: "verifying", progress: 100 })]);
    expect(within(uploadRow("i1")).getByText("Checking upload…")).toBeInTheDocument();
    expect(screen.queryByRole("heading", { name: "Importing" })).not.toBeInTheDocument();
    await emitEvent("uploads:changed", [imported("i1", { state: "failed", lastError: "Storage limit reached — raise it in Settings" })]);
    expect(within(uploadRow("i1")).getByRole("button", { name: "Try again" })).toBeInTheDocument();
    await emitEvent("uploads:changed", []);
    expect(screen.queryByTestId("upload-i1")).not.toBeInTheDocument();
  });

  it("cancels one file without asking and leaves the others", async () => {
    const confirm = answerConfirm();
    const { notify } = await renderLibrary([], [imported("i1", { state: "uploading", progress: 20 }), imported("i2")]);
    fireEvent.click(within(uploadRow("i1")).getByRole("button", { name: "Cancel" }));
    await flushAsync();
    expect(confirm).not.toHaveBeenCalled();
    expect(callsOf("upload_discard")).toEqual([{ id: "i1" }]);
    expect(notify).toHaveBeenCalledWith("Import cancelled", false, anyTarget);
    expect(screen.queryByTestId("upload-i1")).not.toBeInTheDocument();
    expect(uploadRow("i2")).toBeInTheDocument();
  });
});
