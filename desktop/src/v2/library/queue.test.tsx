// The top of the v2 Library list (QueueV2): recordings waiting for Transcribe / Delete with Review, Transcribe all, Delete all,
// Rename, Choose project, Language and Remember the language; Importing with Cancel; Uploads that need you with Retry /
// Discard; Waiting for another account with Discard / Discard all N; Checking upload. The same core commands as classic.
// Since PLAN_LIBRARY_FILTERS what needs the person (the calls waiting, the uploads that need them, the recordings waiting
// for another account) is in the sidebar's Needs you, and what is on its way (imports, uploads being checked) in the
// other views.
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import type { PendingItem, UploadItem } from "../../lib/ipc";
import { callsOf, emitEvent, fail, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeItem, makePendingItem, makeTranscript, makeUploadItem } from "../../test/fixtures";
import { dayMonth } from "../../lib/format";
import { answerConfirm } from "../../test/confirm";
import { LibraryV2 } from "./LibraryV2";
import { resetLanguageForTests, setLanguage } from "../../i18n";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const NOW = new Date(2026, 9, 24, 12, 0);
const CLIENTS = { data: [{ id: "c1", name: "Acme Holdings", language: null }, { id: "c2", name: "Northwind", language: null }] };
/** An upload's Discard says that this computer has the only copy; another account's, whose it is. */
const DISCARD = "Discard this recording? It's only on this computer and was never saved to your account. This can't be undone.";
const DELETE = "Delete this recording? You can undo it for a few seconds.";

async function show(pending: PendingItem[] = [], uploads: UploadItem[] = [], view: "needs" | "all" = "needs") {
  respond("library_list", [makeItem("a", { title: "Zoom with Acme" })]);
  respond("library_refresh", [makeItem("a", { title: "Zoom with Acme" })]);
  respond("bin_list", { data: [] });
  respond("pending_list", pending);
  respond("upload_list", uploads);
  respond("list_clients", CLIENTS);
  respond("pending_keep", undefined);
  respond("pending_discard", undefined);
  respond("pending_delete", 1);
  respond("pending_keep_audio", undefined);
  respond("upload_retry", undefined);
  respond("upload_discard", undefined);
  render(<LibraryV2 scopeRequest={{ scope: { kind: "view", view }, seq: 1 }} />);
  await act(flushAsync);
  // Needs you opens the waiting calls' list; these tests start from its summary line.
  const hide = screen.queryByRole("button", { name: "Hide" });
  if (hide) fireEvent.click(hide);
}

const review = () => screen.getByRole("button", { name: /^(Review|Hide)$/ });
const waiting = () => screen.getByRole("list", { name: "Waiting recordings" });
/** One row of a queue list, by the words of its title. */
const rowOf = (title: string) => screen.getByText(title).closest("li") as HTMLElement;
const pick = async (row: HTMLElement, path: string[]) => {
  fireEvent.click(within(row).getByRole("button", { name: /^More for / }));
  for (const [i, name] of path.entries()) {
    const item = screen.getByRole(i === path.length - 1 && path.length > 1 ? "menuitemradio" : "menuitem", { name });
    if (i < path.length - 1) fireEvent.keyDown(item, { key: "ArrowRight" });
    fireEvent.click(item);
  }
  await act(flushAsync);
};

beforeEach(() => {
  resetTauriMock();
  window.localStorage.clear();
  vi.useFakeTimers({ toFake: ["Date"], now: NOW });
});

describe("waiting recordings at the top of the v2 Library", () => {
  it("is absent when nothing waits", async () => {
    await show();
    expect(screen.queryByTestId("library-queue")).toBeNull();
  });

  it("says how many wait; Review opens the list, Hide closes it", async () => {
    await show([makePendingItem("p1"), makePendingItem("p2", { title: "Board call" })]);
    expect(screen.getByTestId("waiting-line")).toHaveTextContent("2 calls waiting");
    expect(review()).toHaveTextContent("Review");
    expect(review()).toHaveAttribute("aria-expanded", "false");
    fireEvent.click(review());
    expect(review()).toHaveTextContent("Hide");
    expect(within(waiting()).getAllByRole("listitem")).toHaveLength(2);
    expect(rowOf("Board call")).toHaveTextContent(/Zoom · .* · 12:30 · Thanks for joining/);
    fireEvent.click(review());
    expect(screen.queryByRole("list", { name: "Waiting recordings" })).toBeNull();
  });

  it("one name per row (REC-02): a call from another app is Other call, from Other; Record now's in the room a Recording", async () => {
    await show([
      makePendingItem("p1", { mode: "call", sourceApp: "other", firstLine: null }),
      makePendingItem("p2", { mode: "mic_note", sourceApp: "other", firstLine: null }),
    ]);
    fireEvent.click(review());
    expect(rowOf("Other call")).toHaveTextContent(/^Other callOther · /);
    expect(rowOf("Other call")).not.toHaveTextContent("Recording");
    expect(rowOf("Recording")).toHaveTextContent(/^RecordingRecording · /);
  });

  it("Transcribe sends one with pending_keep; Delete asks first", async () => {
    const confirm = answerConfirm().mockReturnValue(true);
    await show([makePendingItem("p1", { title: "Keep me" }), makePendingItem("p2", { title: "Drop me" })]);
    fireEvent.click(review());
    fireEvent.click(within(rowOf("Keep me")).getByRole("button", { name: "Transcribe" }));
    await act(flushAsync);
    expect(callsOf("pending_keep")).toEqual([{ id: "p1" }]);
    expect(screen.queryByText("Keep me")).toBeNull();
    expect(screen.getByRole("status", { name: "Notifications" })).toHaveTextContent("Transcribing…");
    fireEvent.click(within(rowOf("Drop me")).getByRole("button", { name: "Delete" }));
    await act(flushAsync);
    expect(confirm).toHaveBeenCalledWith(DELETE);
    expect(callsOf("pending_delete")).toEqual([{ ids: ["p2"] }]);
    expect(callsOf("pending_discard"), "never the immediate delete").toEqual([]);
    // The queue's "Deleted · Undo" is the toast's own Undo button, which brings the recording back.
    const toast = screen.getByRole("status", { name: "Notifications" });
    expect(toast.querySelector(".el-toast__message")).toHaveTextContent(/^Deleted$/);
    expect(screen.queryByTestId("library-queue")).toBeNull();
    respond("pending_delete_undo", undefined);
    fireEvent.click(within(toast).getByRole("button", { name: "Undo" }));
    await act(flushAsync);
    expect(callsOf("pending_delete_undo")).toEqual([{ ids: ["p2"] }]);
  });

  it("Transcribe all sends every one; Delete all asks once and deletes nothing when cancelled", async () => {
    const confirm = answerConfirm().mockReturnValue(false);
    await show([makePendingItem("p1"), makePendingItem("p2")]);
    fireEvent.click(review());
    fireEvent.click(screen.getByRole("button", { name: "Delete all" }));
    await act(flushAsync);
    expect(confirm).toHaveBeenCalledWith("Delete all 2 recordings? You can undo it for a few seconds.");
    expect(callsOf("pending_delete")).toEqual([]);
    fireEvent.click(screen.getByRole("button", { name: "Transcribe all" }));
    await act(flushAsync);
    expect(callsOf("pending_keep")).toEqual([{ id: "p1" }, { id: "p2" }]);
    expect(screen.queryByTestId("library-queue")).toBeNull();
  });

  it("a recording whose Delete was still waiting when EchoLedger closed says so on its row, with all three choices", async () => {
    await show([makePendingItem("p1", { title: "Came back", restoredDelete: true }), makePendingItem("p2", { title: "Plain" })]);
    fireEvent.click(review());
    expect(within(rowOf("Came back")).getByTestId("restored-delete")).toHaveTextContent("Deleted just before EchoLedger closed. Choose again.");
    expect(within(rowOf("Plain")).queryByTestId("restored-delete")).toBeNull();
    for (const name of ["Transcribe", "Save audio only", "Delete"]) expect(within(rowOf("Came back")).getByRole("button", { name })).toBeInTheDocument();
  });

  it("a recording of another account says only that, and can be kept or deleted: no name, project or language of it", async () => {
    // As the core sends it: its words are left out.
    const theirs = (id: string) => makePendingItem(id, { title: null, callerName: null, clientId: null, clientName: null, firstLine: null, recovered: true, sourceApp: "whatsapp", someoneElses: true });
    await show([makePendingItem("p1", { title: "Board call" }), theirs("p2"), makePendingItem("p3", { title: "Budget" })]);
    expect(screen.getByTestId("waiting-line")).toHaveTextContent("3 calls waiting");
    fireEvent.click(review());
    const row = rowOf("WhatsApp call");
    expect(within(row).getByTestId("someone-elses")).toHaveTextContent("This recording may have been made with another account. You can keep it or delete it.");
    expect(row).not.toHaveTextContent("Recovered after a problem");
    expect(within(row).queryByRole("button", { name: /^More for / })).toBeNull();
    expect(screen.getAllByTestId("someone-elses")).toHaveLength(1);
    expect(within(rowOf("Board call")).getByRole("button", { name: "More for Board call" })).toBeInTheDocument();
    for (const name of ["Transcribe", "Save audio only", "Delete"]) expect(within(row).getByRole("button", { name })).toBeEnabled();
    // The buttons for all of them leave it out, and count without it.
    const confirm = answerConfirm().mockReturnValue(true);
    respond("pending_delete", 2);
    fireEvent.click(screen.getByRole("button", { name: "Delete all" }));
    await act(flushAsync);
    expect(confirm).toHaveBeenCalledWith("Delete all 2 recordings? You can undo it for a few seconds.");
    expect(callsOf("pending_delete")).toEqual([{ ids: ["p1", "p3"] }]);
    // It alone is left: there is nothing for them to do, and its own buttons work.
    for (const name of ["Transcribe all", "Save all as audio only", "Delete all"]) expect(screen.queryByRole("button", { name })).toBeNull();
    fireEvent.click(within(rowOf("WhatsApp call")).getByRole("button", { name: "Transcribe" }));
    await act(flushAsync);
    expect(callsOf("pending_keep")).toEqual([{ id: "p2" }]);
  });

  it("Transcribe all and Save all as audio only leave a recording of another account where it is", async () => {
    for (const [button, command] of [["Transcribe all", "pending_keep"], ["Save all as audio only", "pending_keep_audio"]]) {
      resetTauriMock();
      await show([makePendingItem("p1", { title: "Board call" }), makePendingItem("p2", { title: null, firstLine: null, sourceApp: "whatsapp", someoneElses: true })]);
      fireEvent.click(review());
      fireEvent.click(screen.getByRole("button", { name: button }));
      await act(flushAsync);
      expect(callsOf(command)).toEqual([{ id: "p1" }]);
      expect(rowOf("WhatsApp call")).toBeInTheDocument();
      cleanup();
    }
  });

  it("a recording recovered after a problem says so on its row in the page's own words, English or Urdu", async () => {
    await show([makePendingItem("p1", { title: "Came back", recovered: true, firstLine: null }), makePendingItem("p2", { title: "Plain", firstLine: null })]);
    fireEvent.click(review());
    expect(within(rowOf("Came back")).getByText(/Recovered after a problem/)).toBeInTheDocument();
    expect(within(rowOf("Plain")).queryByText(/Recovered after a problem/)).toBeNull();
    try {
      await act(() => setLanguage("ur", { root: false }));
      await act(flushAsync);
      expect(within(rowOf("Came back")).getByText("ایک مسئلے کے بعد بحال کی گئی")).toBeInTheDocument();
      expect(within(rowOf("Came back")).queryByText(/Recovered after a problem/)).toBeNull();
    } finally {
      resetLanguageForTests();
    }
  });

  it("Save audio only, for one and for all, keeps the audio without a transcript", async () => {
    await show([makePendingItem("p1", { title: "One" }), makePendingItem("p2", { title: "Two" }), makePendingItem("p3", { title: "Three" })]);
    fireEvent.click(review());
    fireEvent.click(within(rowOf("One")).getByRole("button", { name: "Save audio only" }));
    await act(flushAsync);
    expect(callsOf("pending_keep_audio")).toEqual([{ id: "p1" }]);
    fireEvent.click(screen.getByRole("button", { name: "Save all as audio only" }));
    await act(flushAsync);
    expect(callsOf("pending_keep_audio")).toEqual([{ id: "p1" }, { id: "p2" }, { id: "p3" }]);
    expect(callsOf("pending_keep")).toEqual([]);
  });

  it("Rename… saves the new title with pending_rename", async () => {
    await show([makePendingItem("p1", { title: "Old title" })]);
    respondWith("pending_rename", ({ id, title }) => makePendingItem(id as string, { title: title as string }));
    fireEvent.click(review());
    await pick(rowOf("Old title"), ["Rename…"]);
    const field = screen.getByRole("textbox", { name: "Title" });
    expect(field).toHaveValue("Old title");
    expect(field).toHaveAttribute("dir", "auto");
    fireEvent.change(field, { target: { value: "Invoice call with Acme" } });
    fireEvent.click(screen.getByRole("button", { name: "Save" }));
    await act(flushAsync);
    expect(callsOf("pending_rename")).toEqual([{ id: "p1", title: "Invoice call with Acme" }]);
    expect(screen.getByText("Invoice call with Acme")).toBeInTheDocument();
  });

  it("Choose project ▸ offers No project and every project, and assigns the one picked", async () => {
    await show([makePendingItem("p1", { title: "A call" })]);
    respondWith("pending_assign_client", ({ id, clientId }) => makePendingItem(id as string, { title: "A call", clientId: clientId as string, clientName: "Northwind" }));
    fireEvent.click(review());
    await act(flushAsync);
    fireEvent.click(within(rowOf("A call")).getByRole("button", { name: "More for A call" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Choose project" }));
    expect(within(screen.getByRole("menu", { name: "Choose project" })).getAllByRole("menuitemradio").map((m) => m.textContent))
      .toEqual(["No project", "Acme Holdings", "Northwind"]);
    fireEvent.click(screen.getByRole("menuitemradio", { name: "Northwind" }));
    await act(flushAsync);
    expect(callsOf("pending_assign_client")).toEqual([{ id: "p1", clientId: "c2" }]);
    expect(rowOf("A call")).toHaveTextContent("Northwind");
  });

  it("No project is a choice also where the call is in none: a contact who called or a rule would file it else", async () => {
    await show([makePendingItem("p1", { title: "A call" })]);
    respondWith("pending_assign_client", ({ id }) => makePendingItem(id as string, { title: "A call" }));
    fireEvent.click(review());
    await act(flushAsync);
    fireEvent.click(within(rowOf("A call")).getByRole("button", { name: "More for A call" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Choose project" }));
    const none = screen.getByRole("menuitemradio", { name: "No project" });
    expect(none).toHaveAttribute("aria-checked", "true");
    fireEvent.click(none);
    await act(flushAsync);
    expect(callsOf("pending_assign_client")).toEqual([{ id: "p1", clientId: null }]);
  });

  it("Language ▸ (main languages, then More languages) sets the language and asks to remember it for the project", async () => {
    respond("client_update", { data: { id: "c1", name: "Acme Holdings", language: "ur" } });
    await show([makePendingItem("p1", { title: "A call", clientId: "c1", clientName: "Acme Holdings" })]);
    respondWith("pending_set_language", ({ id, language }) => makePendingItem(id as string, { title: "A call", clientId: "c1", clientName: "Acme Holdings", language: language as "ur" }));
    fireEvent.click(review());
    await act(flushAsync);
    fireEvent.click(within(rowOf("A call")).getByRole("button", { name: "More for A call" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Language" }));
    const menu = screen.getByRole("menu", { name: "Language" });
    expect(within(menu).getAllByRole("menuitemradio").map((m) => m.textContent)).toEqual([
      "Auto (English / Urdu / Arabic)", "English only", "Urdu (with English words)", "Arabic (with English words)",
      "French", "German", "Spanish", "Italian", "Portuguese", "Dutch", "Turkish", "Russian",
    ]);
    expect(within(menu).getByText("More languages")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("menuitemradio", { name: "Urdu (with English words)" }));
    await act(flushAsync);
    expect(callsOf("pending_set_language")).toEqual([{ id: "p1", language: "ur" }]);
    const ask = screen.getByRole("group", { name: "Remember the language" });
    expect(ask).toHaveTextContent("Use Urdu for Acme Holdings from now on?");
    fireEvent.click(within(ask).getByRole("button", { name: "Yes" }));
    await act(flushAsync);
    expect(callsOf("client_update")).toEqual([{ id: "c1", patch: { language: "ur" } }]);
  });

  it("one primary per area: Transcribe all is the card's only filled button; each row's Transcribe is secondary", async () => {
    await show([makePendingItem("p1"), makePendingItem("p2", { title: "Board call" })]);
    fireEvent.click(review());
    const card = screen.getByRole("region", { name: "Waiting recordings" });
    const primary = [...card.querySelectorAll("button.el-button--primary")].map((b) => b.textContent);
    expect(primary).toEqual(["Transcribe all"]);
    for (const keep of within(waiting()).getAllByRole("button", { name: "Transcribe" })) {
      expect(keep).toHaveClass("el-button--secondary");
      expect(keep).not.toHaveClass("el-button--primary");
    }
  });

  it("follows pending:changed from the core", async () => {
    await show([makePendingItem("p1")]);
    await act(() => emitEvent("pending:changed", [makePendingItem("p1"), makePendingItem("p2"), makePendingItem("p3")]));
    expect(screen.getByTestId("waiting-line")).toHaveTextContent("3 calls waiting");
  });
});

describe("uploads at the top of the v2 Library", () => {
  it("Importing: each file with its progress and Cancel (no question: the file is still on the computer)", async () => {
    await show([], [makeUploadItem("i1", { imported: true, title: "interview.m4a", state: "uploading", progress: 40 }), makeUploadItem("i2", { imported: true, title: "notes.mp3" })], "all");
    expect(screen.getByRole("heading", { name: "Importing · 2" })).toBeInTheDocument();
    expect(rowOf("interview.m4a")).toHaveTextContent("Uploading… 40%");
    expect(rowOf("notes.mp3")).toHaveTextContent("Waiting to upload");
    expect(screen.getByRole("progressbar", { name: "Upload of interview.m4a" })).toHaveAttribute("aria-valuenow", "40");
    fireEvent.click(within(rowOf("interview.m4a")).getByRole("button", { name: "Cancel" }));
    await act(flushAsync);
    expect(callsOf("upload_discard")).toEqual([{ id: "i1" }]);
    expect(screen.queryByText("interview.m4a")).toBeNull();
  });

  it("Uploads that need you: the error, Retry, and Discard after asking", async () => {
    const confirm = answerConfirm().mockReturnValue(true);
    await show([], [makeUploadItem("u1", { state: "failed", title: "Zoom call", lastError: "The server could not verify this upload." }), makeUploadItem("u2", { state: "failed", title: "Board call" })]);
    expect(screen.getByRole("heading", { name: "Uploads that need you · 2" })).toBeInTheDocument();
    expect(rowOf("Zoom call")).toHaveTextContent("Upload interrupted. Your recording is safe on this computer.");
    fireEvent.click(within(rowOf("Zoom call")).getByRole("button", { name: "Try again" }));
    await act(flushAsync);
    expect(callsOf("upload_retry")).toEqual([{ id: "u1" }]);
    fireEvent.click(within(rowOf("Board call")).getByRole("button", { name: "Discard" }));
    await act(flushAsync);
    expect(confirm).toHaveBeenCalledWith(DISCARD);
    expect(callsOf("upload_discard")).toEqual([{ id: "u2" }]);
  });

  it.each(["needs", "all"] as const)("why an upload failed and what to do end its row's line, so that line may take two (%s); the other rows keep one", async (view) => {
    await show([], [
      makeUploadItem("u1", { state: "failed", title: "Board call", lastError: "This recording was deleted. Press Try again to upload it." }),
      makeUploadItem("v1", { state: "verifying", title: "Checked call" }),
      makeUploadItem("h1", { title: "Held call", heldFor: "ayesha@example.test" }),
    ], view);
    expect(rowOf("Board call")).toHaveTextContent("This recording was deleted in your account. Its audio is still on this computer. Press Try again to save it again.");
    expect(rowOf("Board call")).toHaveClass("el-way--reason");
    expect(rowOf(view === "needs" ? "Held call" : "Checked call")).not.toHaveClass("el-way--reason");
  });

  it("Waiting for another account: which account, Discard, and Discard all N with one question", async () => {
    const confirm = answerConfirm().mockReturnValue(true);
    const held = (id: string, title: string) => makeUploadItem(id, { title, heldFor: "ayesha@example.test" });
    await show([], [held("h1", "First"), held("h2", "Second")]);
    expect(screen.getByRole("heading", { name: "Waiting for another account · 2" })).toBeInTheDocument();
    expect(screen.getByLabelText("Waiting for ayesha@example.test")).toHaveTextContent(
      "2 recordings made while signed in as ayesha@example.test wait for that account. Sign out and sign in as ayesha@example.test to upload them, or discard them.",
    );
    fireEvent.click(screen.getByRole("button", { name: "Discard all 2" }));
    await act(flushAsync);
    expect(confirm).toHaveBeenCalledWith("Discard all 2 recordings? They belong to ayesha@example.test and are only on this computer. This can't be undone.");
    expect(callsOf("upload_discard")).toEqual([{ id: "h1" }, { id: "h2" }]);
    expect(screen.queryByTestId("held-uploads")).toBeNull();
  });

  it("Discard of one recording of another account says whose it is, and No keeps it", async () => {
    const confirm = answerConfirm().mockReturnValue(false);
    await show([], [makeUploadItem("h1", { title: "First", heldFor: "ayesha@example.test" })]);
    fireEvent.click(within(rowOf("First")).getByRole("button", { name: "Discard" }));
    await act(flushAsync);
    expect(confirm).toHaveBeenCalledWith("Discard this recording? It belongs to ayesha@example.test and is only on this computer. This can't be undone.");
    expect(callsOf("upload_discard")).toEqual([]);
    expect(rowOf("First")).toBeInTheDocument();
  });

  describe("the claim row: recordings made on this computer before the sign-in", () => {
    // Made here while nobody's account on this server was known: they wait for the server's name, and the account
    // signed in now can take them.
    const made = (id: string, title: string, startedAt: string) => makeUploadItem(id, { title, heldFor: "ledger.example.test", claimable: true, startedAt });
    const three = [made("c1", "First", "2026-10-21T10:00:00Z"), made("c2", "Second", "2026-10-23T10:00:00Z"), made("c3", "Third", "2026-10-24T10:00:00Z")];
    const claimRow = () => screen.getByTestId("claim-row").closest("li") as HTMLElement;
    const ACCOUNT = "sign-in-1 ayesha@example.test";
    // The core counts what the row lists (its ids) in the sign-in it names (account).
    const signedIn = (hidden = false, ids = ["c1", "c2", "c3", "m0", "m1", "m2", "m3", "m4"]) => respond("upload_claim_state", { addTo: "ayesha@example.test", hidden, account: ACCOUNT, ids });

    it("one row in Waiting for another account, with their days, instead of a group for the server; Add gives them to the account", async () => {
      signedIn();
      respond("upload_claim", 3);
      await show([], three);
      expect(screen.getByRole("heading", { name: "Waiting for another account · 3" })).toBeInTheDocument();
      expect(claimRow()).toHaveTextContent("3 recordings made on this computer before you signed in");
      expect(claimRow()).toHaveTextContent(`${dayMonth(new Date(2026, 9, 21))} · Yesterday · Today`);
      expect(screen.queryByTestId("held-uploads")).toBeNull();
      expect(screen.queryByText("First")).toBeNull();
      expect(screen.getByRole("heading", { level: 1 })).toHaveTextContent(/^Needs you3$/);
      const buttons = within(claimRow()).getAllByRole("button").map((b) => b.textContent);
      expect(buttons).toEqual(["Delete", "Keep waiting", "Add to ayesha@example.test"]);
      fireEvent.click(within(claimRow()).getByRole("button", { name: "Add to ayesha@example.test" }));
      await act(flushAsync);
      expect(callsOf("upload_claim")).toEqual([{ account: ACCOUNT, ids: ["c1", "c2", "c3"] }]);
      expect(screen.getByText("Added 3 recordings to ayesha@example.test")).toBeInTheDocument();
      expect(screen.queryByTestId("claim-uploads")).toBeNull();
      expect(callsOf("upload_discard")).toEqual([]);
    });

    it("Add refused by the core (the account changed meanwhile): its sentence, and the row asked about again", async () => {
      signedIn();
      fail("upload_claim", "Sign in to your account on this server to add these recordings to it.");
      await show([], three);
      expect(callsOf("upload_claim_state")).toHaveLength(1);
      fireEvent.click(within(claimRow()).getByRole("button", { name: "Add to ayesha@example.test" }));
      await act(flushAsync);
      expect(screen.getByText("Sign in to your account on this server to add these recordings to it.")).toBeInTheDocument();
      expect(callsOf("upload_list").length).toBeGreaterThan(1);
      expect(callsOf("upload_claim_state")).toHaveLength(2);
    });

    it("lists what the core counted: a recording it didn't count isn't on the row, and Add doesn't send it", async () => {
      signedIn(false, ["c1", "c2"]);
      respond("upload_claim", 2);
      await show([], three);
      expect(screen.getByRole("heading", { name: "Waiting for another account · 2" })).toBeInTheDocument();
      expect(claimRow()).toHaveTextContent("2 recordings made on this computer before you signed in");
      fireEvent.click(within(claimRow()).getByRole("button", { name: "Add to ayesha@example.test" }));
      await act(flushAsync);
      expect(callsOf("upload_claim")).toEqual([{ account: ACCOUNT, ids: ["c1", "c2"] }]);
      expect(screen.getByText("Added 2 recordings to ayesha@example.test")).toBeInTheDocument();
    });

    it("Keep waiting hides it for this sign-in, and they don't come back as a group for the server", async () => {
      signedIn();
      respond("upload_claim_keep_waiting", undefined);
      await show([], three);
      fireEvent.click(within(claimRow()).getByRole("button", { name: "Keep waiting" }));
      await act(flushAsync);
      expect(callsOf("upload_claim_keep_waiting")).toEqual([{}]);
      expect(screen.queryByTestId("claim-uploads")).toBeNull();
      expect(screen.queryByTestId("held-uploads")).toBeNull();
      expect(screen.getByRole("region", { name: "Nothing needs you" })).toBeInTheDocument();
    });

    it("hidden in this sign-in already: no row; a new sign-in asks again", async () => {
      signedIn(true);
      await show([], three);
      expect(screen.queryByTestId("claim-uploads")).toBeNull();
      expect(callsOf("upload_claim_state")).toHaveLength(1);
      signedIn(false);
      await act(() => emitEvent("signin:done", {}));
      await act(flushAsync);
      expect(callsOf("upload_claim_state")).toHaveLength(2);
      expect(claimRow()).toHaveTextContent("3 recordings made on this computer before you signed in");
    });

    it("Delete asks first, says it can't be undone, and deletes their files here", async () => {
      const confirm = answerConfirm().mockReturnValueOnce(false).mockReturnValue(true);
      signedIn();
      await show([], three.slice(0, 2));
      fireEvent.click(within(claimRow()).getByRole("button", { name: "Delete" }));
      await act(flushAsync);
      expect(confirm).toHaveBeenLastCalledWith("Delete all 2 recordings? It can't be undone.");
      expect(callsOf("upload_discard")).toEqual([]);
      fireEvent.click(within(claimRow()).getByRole("button", { name: "Delete" }));
      await act(flushAsync);
      expect(callsOf("upload_discard")).toEqual([{ id: "c1" }, { id: "c2" }]);
      expect(screen.getByText("Deleted 2 recordings")).toBeInTheDocument();
      expect(screen.queryByTestId("claim-uploads")).toBeNull();
    });

    it("one recording: its own words and question", async () => {
      const confirm = answerConfirm().mockReturnValue(false);
      signedIn();
      await show([], three.slice(2));
      expect(screen.getByRole("heading", { name: "Waiting for another account · 1" })).toBeInTheDocument();
      expect(claimRow()).toHaveTextContent("1 recording made on this computer before you signed in");
      expect(claimRow()).toHaveTextContent("Today");
      fireEvent.click(within(claimRow()).getByRole("button", { name: "Delete" }));
      await act(flushAsync);
      expect(confirm).toHaveBeenLastCalledWith("Delete this recording? It's only on this computer and was never saved to your account. This can't be undone.");
    });

    it("many days: the first and the last", async () => {
      signedIn();
      await show([], [1, 3, 5, 8, 12].map((d, i) => made(`m${i}`, `Call ${i}`, `2026-10-${String(d).padStart(2, "0")}T10:00:00Z`)));
      expect(claimRow()).toHaveTextContent(`${dayMonth(new Date(2026, 9, 1))} – ${dayMonth(new Date(2026, 9, 12))}`);
    });

    it("no known account signed in (no claim state): the group for the server, as before", async () => {
      respond("upload_claim_state", null);
      await show([], three);
      expect(screen.queryByTestId("claim-uploads")).toBeNull();
      expect(screen.getByLabelText("Waiting for ledger.example.test")).toHaveTextContent("3 recordings made while signed in as ledger.example.test");
    });

    it("in Urdu: the heading, the row, its days and its buttons", async () => {
      signedIn();
      await show([], three);
      try {
        await act(() => setLanguage("ur", { root: false }));
        await act(flushAsync);
        const plain = (text: string | null | undefined) => text?.replace(/[\u2066-\u2069]/g, "");
        expect(plain(screen.getByTestId("claim-uploads").textContent)).toBe("کسی اور اکاؤنٹ کا انتظار · 3");
        expect(plain(claimRow().textContent)).toContain("آپ کے سائن اِن کرنے سے پہلے اس کمپیوٹر پر بنی 3 ریکارڈنگز");
        expect(within(claimRow()).getByText("کل")).toBeInTheDocument();
        const names = within(claimRow()).getAllByRole("button").map((b) => plain(b.textContent));
        expect(names).toEqual(["حذف کریں", "انتظار جاری رکھیں", "ayesha@example.test میں شامل کریں"]);
        expect(claimRow().textContent).not.toMatch(/recording|Keep waiting|Add to/);
      } finally {
        resetLanguageForTests();
      }
    });
  });

  it("On this computer only (storage full): its own days decide the line, and Delete removes it here after asking", async () => {
    const confirm = answerConfirm().mockReturnValueOnce(false).mockReturnValue(true);
    const since = new Date(Date.now() - 4 * 86_400_000).toISOString();
    await show([], [
      makeUploadItem("h1", { state: "storage_full", title: "Client call", storageFullAt: since, storageFullDays: 3 }),
      makeUploadItem("h2", { state: "storage_full", title: "Board call", storageFullAt: since, storageFullDays: 7 }),
    ], "all");
    expect(rowOf("Client call")).toHaveTextContent("Storage still full. Free up space to upload it.");
    // The heading says where they are, once.
    expect(screen.getByRole("heading", { name: "On this computer only · 2" })).toBeInTheDocument();
    expect(rowOf("Board call")).toHaveTextContent("Zoom · 12m 30s · Waiting for space");
    fireEvent.click(within(rowOf("Board call")).getByRole("button", { name: "Delete" }));
    await act(flushAsync);
    expect(confirm).toHaveBeenLastCalledWith("Delete this recording? It's only on this computer and was never saved to your account. This can't be undone.");
    expect(callsOf("upload_discard")).toEqual([]);
    fireEvent.click(within(rowOf("Board call")).getByRole("button", { name: "Delete" }));
    await act(flushAsync);
    expect(callsOf("upload_discard")).toEqual([{ id: "h2" }]);
    expect(screen.queryByText("Board call")).toBeNull();
  });

  it("Checking upload…: a recording the server is still checking, without actions", async () => {
    await show([], [makeUploadItem("v1", { state: "verifying", title: "Checked call" })], "all");
    expect(rowOf("Checked call")).toHaveTextContent("Checking upload…");
    expect(within(rowOf("Checked call")).queryByRole("button")).toBeNull();
  });

  it("follows uploads:changed from the core", async () => {
    await show();
    await act(() => emitEvent("uploads:changed", [makeUploadItem("u1", { state: "failed", title: "Late failure" })]));
    await waitFor(() => expect(screen.getByRole("heading", { name: "Uploads that need you · 1" })).toBeInTheDocument());
  });
});

describe("Needs you: what it lists and what it counts (PLAN_LIBRARY_FILTERS)", () => {
  const items = [makeItem("a", { title: "Zoom with Acme" }), makeItem("f", { title: "Failed call", status: "failed", transcript: { final_status: "failed", final_transcript_id: null, live_available: false, preview: null } })];
  const open = async (scope: "needs" | "all", pending: PendingItem[], uploads: UploadItem[] = []) => {
    respond("library_list", items);
    respond("library_refresh", items);
    respond("bin_list", { data: [] });
    respond("pending_list", pending);
    respond("upload_list", uploads);
    respond("list_clients", CLIENTS);
    const view = render(<LibraryV2 scopeRequest={{ scope: { kind: "view", view: scope }, seq: 1 }} />);
    await act(flushAsync);
    return view;
  };
  const title = () => screen.getByRole("heading", { level: 1 });
  const held = makeUploadItem("h1", { title: "Other account's call", heldFor: "bina@example.com" });

  it("All shows neither the calls waiting nor Needs you's list of uploads: Needs you has them with its own Review", async () => {
    const view = await open("all", [makePendingItem("p1"), makePendingItem("p2")], [makeUploadItem("u1", { state: "failed", title: "Board call" })]);
    expect(screen.queryByTestId("waiting-line")).toBeNull();
    expect(screen.queryByRole("heading", { name: /^Uploads that need you/ })).toBeNull();
    view.rerender(<LibraryV2 scopeRequest={{ scope: { kind: "view", view: "needs" }, seq: 2 }} />);
    await act(flushAsync);
    expect(screen.getByTestId("waiting-line")).toHaveTextContent("2 calls waiting");
    expect(screen.getByRole("heading", { name: "Uploads that need you · 1" })).toBeInTheDocument();
    // The calls' list is open: Needs you is where they are decided.
    expect(within(waiting()).getAllByRole("listitem")).toHaveLength(2);
    expect(screen.getAllByRole("button", { name: /^(Review|Hide)$/ })).toHaveLength(1);
  });

  it("a recording whose upload failed keeps its place in every view: \"Not uploaded\" and Try again, which tries that one", async () => {
    await open("all", [], [
      makeUploadItem("u1", { state: "failed", title: "Board call", lastError: "The server could not verify this upload." }),
      makeUploadItem("u2", { state: "failed", title: "Other account's failed call", heldFor: "bina@example.com" }),
    ]);
    respond("upload_retry", undefined);
    const list = screen.getByRole("list", { name: "Not uploaded" });
    expect(within(list).getAllByRole("listitem")).toHaveLength(1);
    const row = rowOf("Board call");
    // The heading over it says that it isn't uploaded; its row says why.
    expect(screen.getByRole("heading", { name: "Not uploaded · 1" })).toBeInTheDocument();
    expect(row).toHaveTextContent("Upload interrupted. Your recording is safe on this computer.");
    fireEvent.click(within(row).getByRole("button", { name: "Try again" }));
    await act(flushAsync);
    expect(callsOf("upload_retry")).toEqual([{ id: "u1" }]);
    // Needs you lists it once, in its own list with Discard, not here again.
    expect(screen.queryByRole("button", { name: "Discard" })).toBeNull();
  });

  it("a failed upload the server lists too stands once: its row there comes back when the upload goes on, or while recordings are picked; one whose sound the server has keeps that row alone", async () => {
    const list = [
      makeItem("a", { title: "Zoom with Acme" }),
      makeItem("s1", { title: "Board call", status: "uploading", transcript: null }),
      makeItem("s2", { title: "Budget call", status: "failed", transcript: null }),
      makeItem("s3", { title: "Design call" }),
    ];
    const failed = [["u1", "s1", "Board call"], ["u2", "s2", "Budget call"], ["u3", "s3", "Design call"]]
      .map(([id, sessionId, title]) => makeUploadItem(id, { sessionId, title, state: "failed" }));
    respond("library_list", list);
    respond("library_refresh", list);
    respond("bin_list", { data: [] });
    respond("pending_list", []);
    respond("upload_list", failed);
    respond("list_clients", CLIENTS);
    render(<LibraryV2 scopeRequest={{ scope: { kind: "view", view: "all" }, seq: 1 }} />);
    await act(flushAsync);
    const rows = () => screen.getAllByRole("button", { name: /call$|Acme$/ }).filter((b) => b.dataset.rowId).map((b) => b.dataset.rowId);
    const queued = () => within(screen.getByRole("list", { name: "Not uploaded" })).getAllByRole("group").map((g) => g.getAttribute("aria-label"));
    // The server says of two that they wait or failed; it has the third to read, so "Not uploaded" would not be true of it.
    expect(queued()).toEqual(["Board call", "Budget call"]);
    expect(rows().sort()).toEqual(["a", "s3"]);
    expect(title()).toHaveTextContent(/^All recordings4$/);
    // Picking puts the queue away: every recording is in the list.
    fireEvent.click(screen.getByRole("checkbox", { name: "Select Zoom with Acme" }));
    expect(screen.queryByRole("list", { name: "Not uploaded" })).toBeNull();
    expect(rows().sort()).toEqual(["a", "s1", "s2", "s3"]);
    fireEvent.keyDown(document.body, { key: "Escape" });
    // Tried again, it is on its way: its own row says so.
    await act(() => emitEvent("uploads:changed", [{ ...failed[0], state: "queued" }, failed[1]]));
    await waitFor(() => expect(queued()).toEqual(["Budget call"]));
    expect(rows().sort()).toEqual(["a", "s1", "s3"]);
  });

  it("a failed upload's row opens its page, where the words heard during the call are: the list has no other way there", async () => {
    const call = makeItem("s1", { title: "Board call", status: "uploading", transcript: { final_status: null, final_transcript_id: null, live_available: true, live_transcript_id: "t-live", preview: null } });
    const list = [makeItem("a", { title: "Zoom with Acme" }), call];
    respond("library_list", list);
    respond("library_refresh", list);
    respond("bin_list", { data: [] });
    respond("pending_list", []);
    // The second was never known to the server: it has no page yet.
    respond("upload_list", [makeUploadItem("u1", { sessionId: "s1", title: "Board call", state: "failed" }), makeUploadItem("u2", { title: "Budget call", state: "failed" })]);
    respond("list_clients", CLIENTS);
    respond("session_detail", { playback_url: null, speaker_names: {} });
    respond("transcript_detail", makeTranscript({ id: "t-live", segments: [{ speaker: "You", channel: "mic", start_ms: 0, end_ms: 4000, text: "We ship on Friday." }] }));
    render(<LibraryV2 scopeRequest={{ scope: { kind: "view", view: "all" }, seq: 1 }} />);
    await act(flushAsync);
    expect(document.querySelector("button[data-row-id=s1]")).toBeNull();
    expect(within(rowOf("Budget call")).queryByRole("button", { name: "Open" })).toBeNull();
    fireEvent.click(within(rowOf("Board call")).getByRole("button", { name: "Open" }));
    await act(flushAsync);
    expect(callsOf("session_detail")).toEqual([{ id: "s1" }]);
    expect(callsOf("transcript_detail")).toEqual([{ id: "t-live" }]);
    expect(await screen.findByText("We ship on Friday.")).toBeVisible();
  });

  it("Needs you lists a failed upload once", async () => {
    await open("needs", [], [makeUploadItem("u1", { state: "failed", title: "Board call" })]);
    expect(screen.getAllByText("Board call")).toHaveLength(1);
    expect(screen.queryByRole("list", { name: "Not uploaded" })).toBeNull();
  });

  it("counts what it lists: the calls waiting, the uploads that need you, the recordings waiting for another account, and the recordings that need you", async () => {
    await open("needs", [makePendingItem("p1"), makePendingItem("p2")], [makeUploadItem("u1", { state: "failed", title: "Board call" }), held]);
    expect(title()).toHaveTextContent(/^Needs you5$/);
    expect(document.querySelectorAll("button[data-row-id]")).toHaveLength(1);
    expect(document.querySelector("button[data-row-id=f]")).not.toBeNull();
  });

  it("nothing needs you: it says so", async () => {
    respond("library_list", [items[0]]);
    respond("library_refresh", [items[0]]);
    respond("bin_list", { data: [] });
    respond("pending_list", []);
    respond("upload_list", []);
    render(<LibraryV2 scopeRequest={{ scope: { kind: "view", view: "needs" }, seq: 1 }} />);
    await act(flushAsync);
    expect(screen.getByRole("region", { name: "Nothing needs you" })).toBeInTheDocument();
  });

  it("the waiting list can be hidden there, and opens again", async () => {
    await open("needs", [makePendingItem("p1")]);
    fireEvent.click(review());
    expect(screen.queryByRole("list", { name: "Waiting recordings" })).toBeNull();
    expect(review()).toHaveTextContent("Review");
    fireEvent.click(review());
    expect(waiting()).toBeInTheDocument();
  });

  it("Activity's Review opens Needs you with the list open, once: Trash and back leaves it as the person left it", async () => {
    respond("library_list", [makeItem("a", { title: "Zoom with Acme" })]);
    respond("library_refresh", [makeItem("a", { title: "Zoom with Acme" })]);
    respond("bin_list", { data: [] });
    respond("pending_list", [makePendingItem("p1")]);
    respond("upload_list", []);
    respond("list_clients", CLIENTS);
    const onScope = vi.fn();
    // The app keeps one request object until the next Review (MainApp's state).
    const request = { seq: 7 };
    const view = render(<LibraryV2 reviewRequest={request} onScope={onScope} />);
    await act(flushAsync);
    expect(onScope).toHaveBeenCalledWith({ kind: "view", view: "needs" });
    expect(waiting()).toBeInTheDocument();
    fireEvent.click(review());
    expect(screen.queryByRole("list", { name: "Waiting recordings" })).toBeNull();
    view.rerender(<LibraryV2 reviewRequest={request} onScope={onScope} scopeRequest={{ scope: { kind: "trash" }, seq: 1 }} />);
    await act(flushAsync);
    view.rerender(<LibraryV2 reviewRequest={request} onScope={onScope} scopeRequest={{ scope: { kind: "view", view: "all" }, seq: 2 }} />);
    await act(flushAsync);
    expect(screen.queryByTestId("waiting-line")).toBeNull();
    view.rerender(<LibraryV2 reviewRequest={request} onScope={onScope} scopeRequest={{ scope: { kind: "view", view: "needs" }, seq: 3 }} />);
    await act(flushAsync);
    // Needs you again from the sidebar: the list opens (it is what Needs you is for); Review's request isn't answered twice.
    expect(screen.getByTestId("waiting-line")).toHaveTextContent("1 call waiting");
  });

  it("once nothing waits the list closes; the next call to arrive starts with the summary again", async () => {
    await show([makePendingItem("p1")]);
    fireEvent.click(review());
    expect(waiting()).toBeInTheDocument();
    await act(() => emitEvent("pending:changed", []));
    expect(screen.queryByTestId("waiting-line")).toBeNull();
    await act(() => emitEvent("pending:changed", [makePendingItem("p2")]));
    expect(screen.getByTestId("waiting-line")).toHaveTextContent("1 call waiting");
    expect(screen.queryByRole("list", { name: "Waiting recordings" })).toBeNull();
  });

  it("imports and uploads being checked are on their way, not something to do: they show in the other views, not in Needs you", async () => {
    const view = await open("needs", [], [makeUploadItem("i1", { imported: true, title: "interview.m4a" }), makeUploadItem("v1", { state: "verifying", title: "Checked call" })]);
    expect(screen.queryByText("interview.m4a")).toBeNull();
    view.rerender(<LibraryV2 scopeRequest={{ scope: { kind: "view", view: "all" }, seq: 2 }} />);
    await act(flushAsync);
    expect(screen.getByText("interview.m4a")).toBeInTheDocument();
    expect(screen.getByText("Checked call")).toBeInTheDocument();
  });
});
