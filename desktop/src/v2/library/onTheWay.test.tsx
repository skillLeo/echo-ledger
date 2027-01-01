// DS-11: from the file to the finished recording in one language. A file on its way is a row of the list (WayRow.tsx): its
// kind as its mark, one line of words, the ring where the app knows how far it is, Cancel with the pointer or the
// keyboard. Many files fold behind their heading. Once the server has a file its recording's row takes over, without a
// gap and never twice; a percent draws its own row and nothing else; and the row is the same while it is transcribed and
// improved, until it is ready.
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import type { LibraryItem, UploadItem } from "../../lib/ipc";
import { callsOf, emitEvent, fail, flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { makeItem, makeTranscript, makeUploadItem } from "../../test/fixtures";
import { answerConfirmForTests } from "../../lib/confirm";
import { kindOfUpload, rememberFiles, resetFilms } from "../../lib/films";
import { Icons } from "../components";
import { resetImporting } from "../../lib/importing";
import { forgetTook, type Took } from "../../lib/took";
import { MISSING_MS, resetUploadsNow } from "../../lib/uploadsNow";
import { ImportSheetV2 } from "./ImportSheetV2";
import { LibraryV2 } from "./LibraryV2";
import { resetReadyIn } from "./readyIn";
import { resetSyncClock, syncLibrary } from "./syncClock";
import { filesOf, foldedFiles, inTheirOrder, READY_MS } from "./QueueV2";
import * as model from "./model";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);
vi.mock("./model", async (importActual) => {
  const actual = await importActual<typeof import("./model")>();
  return { ...actual, rowModel: vi.fn(actual.rowModel) };
});

const NOW = new Date(2026, 9, 24, 12, 0);
const file = (id: string, title: string, over: Partial<UploadItem> = {}): UploadItem =>
  makeUploadItem(id, { imported: true, sourceApp: "voice_note", durationMs: 0, startedAt: NOW.toISOString(), title, ...over });
const OLD = makeItem("old", { title: "Zoom with Acme" });
/** The server's row of a file. */
const recording = (id: string, title: string, over: Partial<LibraryItem> = {}) => makeItem(id, { title, source_app: "voice_note", started_at: NOW.toISOString(), status: "uploading", transcript: null, ...over });
const words = (over: Partial<NonNullable<LibraryItem["transcript"]>> = {}): LibraryItem["transcript"] =>
  ({ final_status: "processing", final_transcript_id: null, live_available: false, preview: null, ...over });

const list = (items: LibraryItem[]) => {
  respond("library_list", items);
  respond("library_refresh", items);
};
async function show(uploads: UploadItem[], items: LibraryItem[] = [OLD], view: "all" | "needs" = "all") {
  list(items);
  respond("bin_list", { data: [] });
  respond("pending_list", []);
  respond("upload_list", uploads);
  respond("list_clients", { data: [] });
  respond("upload_discard", undefined);
  respond("upload_retry", undefined);
  respond("session_detail", { playback_url: null, speaker_names: {} });
  const shown = render(<LibraryV2 scopeRequest={{ scope: { kind: "view", view }, seq: 1 }} />);
  await act(flushAsync);
  return shown;
}
/** The questions the app asks, answered with yes. */
const answerConfirm = () => answerConfirmForTests(() => true);
/** The core's queue changed. */
const queue = async (uploads: UploadItem[]) => {
  respond("upload_list", uploads);
  await act(() => emitEvent("uploads:changed", uploads));
};
const library = async (items: LibraryItem[]) => {
  list(items);
  await act(() => emitEvent("library:updated", null));
  await act(flushAsync);
};
/** What the newest recordings took. */
const took = (given: readonly Took[]) => {
  window.localStorage.setItem("echoledger-took", JSON.stringify({ at: NOW.getTime(), took: given }));
  forgetTook({ restart: true });
};
const files = () => screen.queryByRole("list", { name: "Importing" });
const rowOf = (title: string) => screen.getByText(title).closest("li") as HTMLElement;
const ring = (title: string) => within(rowOf(title)).queryByRole("progressbar");

beforeEach(() => {
  resetTauriMock();
  window.localStorage.clear();
  resetUploadsNow();
  resetFilms();
  resetImporting();
  resetSyncClock();
  resetReadyIn();
  forgetTook();
  answerConfirmForTests(null);
  vi.useFakeTimers({ toFake: ["Date"], now: NOW });
  vi.mocked(model.rowModel).mockClear();
});

describe("a file on its way is a row of the list", () => {
  it("says one thing for each state, with a ring only where the app knows how far it is", async () => {
    await show([
      file("u1", "Interview", { state: "uploading", progress: 33 }), file("u2", "Site visit"), file("u3", "Price list", { state: "verifying", progress: 100 }),
    ]);
    expect(rowOf("Interview")).toHaveTextContent(/^InterviewCancelUploading… 33%$/);
    expect(ring("Interview")).toHaveAttribute("aria-valuenow", "33");
    expect(rowOf("Site visit")).toHaveTextContent(/^Site visitCancelWaiting to upload$/);
    expect(rowOf("Site visit").querySelector(".el-ring"), "nothing has begun: no ring, and no bar that stands at nothing").toBeNull();
    expect(rowOf("Price list")).toHaveTextContent(/^Price listChecking upload…$/);
    expect(ring("Price list")).toHaveAttribute("aria-valuenow", "100");
  });

  it("knows no percent before the first part is there: an empty ring, no number, nothing for a screen reader", async () => {
    await show([file("u1", "Interview", { state: "uploading", progress: null })]);
    expect(rowOf("Interview")).toHaveTextContent(/^InterviewCancelUploading…$/);
    expect(rowOf("Interview").querySelector(".el-ring")).toHaveAttribute("aria-hidden", "true");
    expect(ring("Interview")).toBeNull();
  });

  it("all of it there: the server puts it together, so it is being checked, not uploaded at 100%", async () => {
    await show([file("u1", "Interview", { state: "uploading", progress: 100 })]);
    expect(rowOf("Interview")).toHaveTextContent("Checking upload…");
  });

  it("one that got no answer says why, that it goes on by itself, and how far it is", async () => {
    const waiting = (lastError: string) => [file("u1", "Interview", { state: "queued", progress: 42, attempts: 1, lastError })];
    await show(waiting("You're offline. Check your internet connection and try again."));
    expect(within(rowOf("Interview")).getByText("No internet. It tries again by itself.")).toHaveAttribute("title", "You're offline. Check your internet connection and try again.");
    expect(ring("Interview")).toHaveAttribute("aria-valuenow", "42");
    expect(ring("Interview")).toHaveClass("el-ring--still");
    await queue(waiting("The server took too long to answer. Try again in a moment."));
    expect(rowOf("Interview")).toHaveTextContent("The server doesn't answer. It tries again by itself.");
    await queue(waiting("The server is busy. Try again in 20 s."));
    expect(within(rowOf("Interview")).getByText("Paused. It tries again by itself.")).toHaveAttribute("title", "The server is busy. Try again in 20 s.");
  });

  it("its mark is its kind: a film, a sound, and sound alone where this window doesn't know", async () => {
    rememberFiles(["/a/Site visit.mp4", "/a/Interview.opus"]);
    await show([file("u1", "Site visit"), file("u2", "Interview"), file("u3", "Opened from Finder")]);
    const sign = (title: string) => rowOf(title).querySelector(".el-rec-avatar svg")!.innerHTML;
    expect(new Set([sign("Site visit"), sign("Interview"), sign("Opened from Finder")]).size).toBe(3);
  });

  it("the import sheet tells it, before the core has the files", async () => {
    respond("list_clients", { data: [] });
    respond("import_voice_notes", { queued: 2, duplicates: 0, unsupported: 0, failed: 0 });
    render(<div className="el-root"><ImportSheetV2 paths={["/a/Site_visit.mp4", "/a/Interview.opus"]} notify={vi.fn()} onClose={vi.fn()} /></div>);
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "Import 2 files" }));
    await act(flushAsync);
    expect(kindOfUpload(file("u1", "Site visit"))).toBe("film");
    expect(kindOfUpload(file("u2", "Interview"))).toBe("sound");
  });

  it("a film keeps its sign when its recording's row takes over", async () => {
    rememberFiles(["/a/Site visit.mp4"]);
    await show([file("u1", "Site visit", { state: "uploading", progress: 10, sessionId: "s1" })]);
    const film = rowOf("Site visit").querySelector(".el-rec-avatar svg")!.innerHTML;
    await queue([]);
    await library([recording("s1", "Site visit", { status: "processing", transcript: words() }), OLD]);
    expect(rowOf("Site visit").querySelector(".el-rec-avatar svg")!.innerHTML).toBe(film);
  });

  it("says no time and no length of a file: nobody has read it yet", async () => {
    await show([file("u1", "Interview", { state: "failed", lastError: "This file is too large for the server." })]);
    expect(rowOf("Interview").textContent).not.toMatch(/0:00|AM|PM|Today/);
  });

  it("when it will be ready stands where the other rows have their time, once each number is known; Cancel has the same place", async () => {
    took([{ sound: 10, words: 90, views: 60 }]);
    const going = file("u1", "Site visit", { state: "uploading", progress: 10, durationMs: 600_000 });
    await show([going, file("u2", "Price list", { durationMs: 600_000 })]);
    const place = () => rowOf("Site visit").querySelector(".el-rec__line:first-child > .el-rec__end") as HTMLElement;
    expect(within(place()).getByRole("button", { name: "Cancel" })).toBeInTheDocument();
    expect(place(), "nothing is known yet, and nothing is said").toHaveTextContent(/^Cancel$/);
    for (const [progress, seconds] of [[20, 20], [30, 40]]) {
      vi.setSystemTime(NOW.getTime() + seconds * 1000);
      await queue([{ ...going, progress }, file("u2", "Price list", { durationMs: 600_000 })]);
    }
    // 140 seconds to go up, 90 for its words, 60 for its Roman Urdu.
    expect(place()).toHaveTextContent(/^Ready in about 5 minCancel$/);
    expect(rowOf("Site visit")).toHaveTextContent("Uploading… 30%");
    expect(rowOf("Price list"), "one that only waits").not.toHaveTextContent("Ready");
  });

  it("Cancel is a button of each row, off while it runs, and the file goes without a question", async () => {
    await show([file("u1", "Interview", { state: "uploading", progress: 33 }), file("u2", "Site visit")]);
    const cancel = within(rowOf("Site visit")).getByRole("button", { name: "Cancel" });
    expect(cancel).toHaveClass("el-way__act--quiet");
    cancel.focus();
    expect(cancel).toHaveFocus();
    fireEvent.click(cancel);
    await act(flushAsync);
    expect(callsOf("upload_discard")).toEqual([{ id: "u2" }]);
    expect(screen.queryByText("Site visit")).toBeNull();
  });
});

describe("Cancel with the keyboard", () => {
  const press = async (title: string) => {
    const button = within(rowOf(title)).getByRole("button", { name: "Cancel" });
    button.focus();
    fireEvent.click(button);
    await act(flushAsync);
  };
  const on = () => (document.activeElement as HTMLElement).closest("li")?.querySelector(".el-rec__title")?.textContent;

  it("goes on to the next row, then to the one before, then to the list: the keyboard never falls out of the page", async () => {
    await show([file("u1", "Interview"), file("u2", "Site visit"), file("u3", "Price list")]);
    await press("Site visit");
    expect(on()).toBe("Price list");
    await press("Price list");
    expect(on()).toBe("Interview");
    await press("Interview");
    expect(files()).toBeNull();
    expect(document.activeElement).toBe(document.querySelector("button[data-row-id=old]"));
  });
});

describe("a file that stopped", () => {
  const WHY = "The server could not verify this upload.";
  const SAID = "Upload interrupted. Your file is safe on this computer.";
  it("stays in its place among the others, with its reason, Try again and Cancel", async () => {
    await show([file("u1", "Interview", { state: "failed", lastError: WHY }), file("u2", "Site visit", { state: "uploading", progress: 10 })]);
    expect(within(files()!).getAllByRole("listitem")).toHaveLength(2);
    const why = within(rowOf("Interview")).getByText(SAID);
    expect(why, "the red of every failure").toHaveClass("el-way__line--stopped");
    expect(why.querySelector(".el-icon")).not.toBeNull();
    expect(document.body).not.toHaveTextContent("verify");
    expect(within(rowOf("Interview")).getAllByRole("button").map((b) => b.textContent)).toEqual(["Cancel", "Try again"]);
    fireEvent.click(within(rowOf("Interview")).getByRole("button", { name: "Try again" }));
    await act(flushAsync);
    expect(callsOf("upload_retry")).toEqual([{ id: "u1" }]);
    expect(rowOf("Interview")).toHaveTextContent("Waiting to upload");
  });

  it("beside a call that stopped: two lists, each with an id of its own, and Show all opens its own", async () => {
    const files = Array.from({ length: 5 }, (_, i) => file(`u${i}`, `File ${i}`, i === 0 ? { state: "uploading", progress: 33 } : {}));
    await show([...files, makeUploadItem("c1", { title: "Board call", state: "failed", lastError: "This file is too large for the server." })]);
    const ids = [...document.querySelectorAll("ul[id]")].map((list) => list.id);
    expect(new Set(ids).size).toBe(ids.length);
    const list = document.getElementById(screen.getByRole("button", { name: "Show all" }).getAttribute("aria-controls")!);
    expect(list).toBe(screen.getByRole("list", { name: "Importing" }));
  });

  it("is not being imported when nothing else is: the heading says so, once", async () => {
    await show([file("u1", "Interview", { state: "failed", lastError: WHY }), makeUploadItem("c1", { title: "Board call", state: "failed", lastError: WHY })]);
    expect(files()).toBeNull();
    expect(screen.getByRole("heading", { name: "Not uploaded · 2" })).toBeInTheDocument();
    expect(within(rowOf("Interview")).getByText(SAID)).toBeInTheDocument();
    expect(within(rowOf("Board call")).getByText("Upload interrupted. Your recording is safe on this computer.")).toHaveClass("el-way__line--stopped");
    expect(rowOf("Interview")).not.toHaveTextContent("Not uploaded");
    for (const title of ["Interview", "Board call"]) expect(within(rowOf(title)).getAllByRole("button", { name: "Try again" })).toHaveLength(1);
  });

  it("whose file is gone from this computer offers no Try again, which couldn't help", async () => {
    await show([file("u1", "Interview", { state: "failed", lastError: "I/O error: The system cannot find the file specified. (os error 2)" })]);
    expect(within(rowOf("Interview")).getByText("This recording isn't on this computer any more")).toBeInTheDocument();
    expect(within(rowOf("Interview")).getAllByRole("button").map((b) => b.textContent)).toEqual(["Cancel"]);
  });
});

describe("a call that stopped", () => {
  it("for want of one of its files is never said to be gone, since its sound may well be here; Try again is there, in the list and on its page", async () => {
    const call = makeUploadItem("c1", { title: "Board call", state: "failed", sessionId: "s1", lastError: "I/O error: No such file or directory (os error 2)" });
    await show([call], [recording("s1", "Board call", { source_app: "zoom" }), OLD]);
    expect(rowOf("Board call")).not.toHaveTextContent(/on this computer/);
    fireEvent.click(within(rowOf("Board call")).getByRole("button", { name: "Try again" }));
    await act(flushAsync);
    expect(callsOf("upload_retry")).toEqual([{ id: "c1" }]);
    await queue([call]);
    fireEvent.click(within(rowOf("Board call")).getByRole("button", { name: "Open" }));
    await act(flushAsync);
    expect(document.body).not.toHaveTextContent(/on this computer/);
    expect(screen.getByRole("button", { name: "Try again" })).toBeInTheDocument();
  });
});

describe("every row that failed", () => {
  const failed = (id: string, title: string, over: Partial<LibraryItem> = {}, code: string | null = "provider_timeout") =>
    makeItem(id, { title, status: "failed", language: "ur", duration_ms: 158_000, transcript: words({ final_status: "failed", final_error_code: code }), ...over });
  const again = (title: string) => within(rowOf(title)).getByRole("button", { name: "Try again" });
  const sign = (title: string) => rowOf(title).querySelector(".el-rec__line--2 .el-icon svg")!.innerHTML;
  const warning = () => {
    const { container, unmount } = render(<Icons.WarningIcon />);
    const drawn = container.querySelector("svg")!.innerHTML;
    unmount();
    return drawn;
  };
  /** What stands at the end of its second line. */
  const end = (title: string) => rowOf(title).querySelector(".el-rec__line--2")!.lastElementChild!;

  it("has one sign and one Try again, in one place and one colour: a file, a call, and a recording that failed long ago", async () => {
    await show([file("u1", "Interview", { state: "failed", lastError: null }), makeUploadItem("c1", { title: "Board call", state: "failed", lastError: null })], [failed("s1", "Site visit"), OLD]);
    for (const title of ["Interview", "Board call", "Site visit"]) {
      expect(sign(title), `${title}: a plain warning, not the arrow of doing it again`).toBe(warning());
      expect(within(rowOf(title)).getAllByText("Try again"), title).toHaveLength(1);
      expect(again(title), title).toHaveClass("el-way__act", "el-way__act--main");
      expect(end(title), title).toHaveClass("el-way__acts");
      expect(end(title).lastElementChild, title).toBe(again(title));
    }
    expect(rowOf("Site visit")).toHaveTextContent(/Transcription failed · 2m 38sTry again$/);
  });

  it("transcribes it again in its own language from where it stands, and the keyboard stays on its row", async () => {
    await show([], [failed("s1", "Site visit"), OLD]);
    respond("session_retranscribe", {});
    again("Site visit").focus();
    fireEvent.click(again("Site visit"));
    await act(flushAsync);
    expect(callsOf("session_retranscribe")).toEqual([{ id: "s1", language: "ur" }]);
    expect(callsOf("session_detail"), "its page doesn't open for it").toEqual([]);
    await library([failed("s1", "Site visit", { status: "processing", transcript: words() }), OLD]);
    expect(rowOf("Site visit")).toHaveTextContent("Transcribing…");
    expect(within(rowOf("Site visit")).queryByText("Try again")).toBeNull();
    expect(document.activeElement).toBe(document.querySelector("button[data-row-id=s1]"));
  });

  it("one press is one try, and a server that refuses is heard", async () => {
    await show([], [failed("s1", "Site visit"), OLD]);
    let refuse: (why: string) => void = () => undefined;
    respond("session_retranscribe", new Promise((_, no) => (refuse = no)));
    fireEvent.click(again("Site visit"));
    fireEvent.click(again("Site visit"));
    await act(flushAsync);
    expect(callsOf("session_retranscribe")).toHaveLength(1);
    expect(again("Site visit")).toHaveAttribute("aria-disabled", "true");
    await act(async () => refuse("Audio is in the Trash. The transcript stays."));
    expect(screen.getByText("Audio is in the Trash. The transcript stays.")).toBeInTheDocument();
    expect(again("Site visit")).not.toHaveAttribute("aria-disabled");
  });

  it.each([["no transcription key", "needs_transcription_key"], ["its sound never reached the server", "recording_missing"]])("offers none where trying again can't help: %s", async (_, code) => {
    await show([], [failed("s1", "Site visit", {}, code), OLD]);
    expect(rowOf("Site visit")).toHaveTextContent(/Transcription failed2m 38s$/);
    expect(within(rowOf("Site visit")).queryByText("Try again")).toBeNull();
  });

  it("keeps its menu's arrow beside it, and has no Try again while recordings are picked", async () => {
    list([failed("s1", "Site visit"), OLD]);
    for (const [command, answer] of Object.entries({ bin_list: { data: [] }, pending_list: [], upload_list: [], list_clients: { data: [] } })) respond(command, answer);
    render(<LibraryV2 rowMenu scopeRequest={{ scope: { kind: "view", view: "all" }, seq: 1 }} />);
    await act(flushAsync);
    expect(within(rowOf("Site visit")).getByRole("button", { name: "More for Site visit" })).toBeInTheDocument();
    expect(rowOf("Site visit")).toHaveClass("el-rec--stopped");
    expect(again("Site visit")).toBeInTheDocument();
    fireEvent.click(within(rowOf("Zoom with Acme")).getByRole("checkbox", { name: "Select Zoom with Acme" }));
    await act(flushAsync);
    expect(within(rowOf("Site visit")).queryByText("Try again")).toBeNull();
    expect(rowOf("Site visit")).toHaveTextContent(/Transcription failed2m 38s$/);
  });

  it("the table says the same in its Status", async () => {
    window.localStorage.setItem("echoledger-v2-library-layout", "table");
    await show([], [failed("s1", "Site visit"), OLD]);
    const row = screen.getByRole("button", { name: "Site visit" }).closest("tr") as HTMLElement;
    expect(within(row).getByText("Transcription failed").closest(".el-rec-state")).toHaveClass("el-rec-state--danger");
    respond("session_retranscribe", {});
    fireEvent.click(within(row).getByRole("button", { name: "Try again" }));
    await act(flushAsync);
    expect(callsOf("session_retranscribe")).toEqual([{ id: "s1", language: "ur" }]);
  });
});

describe("the first file of a new library", () => {
  it("stands alone: no page says beside it that there is nothing; without it the page does", async () => {
    await show([file("u1", "Interview", { state: "uploading", progress: 33 })], []);
    expect(rowOf("Interview")).toBeInTheDocument();
    expect(screen.queryByRole("heading", { name: "No recordings yet" })).toBeNull();
    await queue([]);
    expect(screen.getByRole("heading", { name: "No recordings yet" })).toBeInTheDocument();
  });

  it("isn't on Needs you, which says as always that nothing needs the person", async () => {
    await show([file("u1", "Interview", { state: "uploading", progress: 33 })], [], "needs");
    expect(screen.queryByText("Interview")).toBeNull();
    expect(screen.getByRole("heading", { name: "Nothing needs you" })).toBeInTheDocument();
  });
});

describe("many files", () => {
  const many = (n: number, from = 0) => Array.from({ length: n - from }, (_, i) => file(`u${i + from}`, `File ${i + from}`, i === 0 ? { state: "uploading", progress: 33 } : {}));

  it("three stand there; more fold behind their heading, with the one that goes up now in sight", async () => {
    await show(many(3));
    expect(within(files()!).getAllByRole("listitem")).toHaveLength(3);
    expect(screen.queryByRole("button", { name: "Show all" })).toBeNull();
    await queue(many(120));
    expect(screen.getByRole("heading", { name: "Importing · 120" })).toBeInTheDocument();
    expect(within(files()!).getAllByRole("listitem")).toHaveLength(1);
    expect(rowOf("File 0")).toHaveTextContent("Uploading… 33%");
  });

  it("Show all lists them, each with its Cancel, and Show less folds them again", async () => {
    await show(many(12));
    const all = screen.getByRole("button", { name: "Show all" });
    expect(all).toHaveAttribute("aria-expanded", "false");
    expect(document.getElementById(all.getAttribute("aria-controls")!)).toBe(files());
    fireEvent.click(all);
    expect(within(files()!).getAllByRole("listitem")).toHaveLength(12);
    expect(within(files()!).getAllByRole("button", { name: "Cancel" })).toHaveLength(12);
    // A hundred times the same line is noise: it is said, not shown.
    expect(rowOf("File 7")).toHaveClass("el-way--next");
    expect(rowOf("File 7")).toHaveTextContent("Waiting to upload");
    fireEvent.click(screen.getByRole("button", { name: "Show less" }));
    expect(within(files()!).getAllByRole("listitem")).toHaveLength(1);
  });

  it("stay one line until the last is through: the block keeps its height as they end", async () => {
    await show(many(5));
    for (const from of [1, 2, 3, 4]) {
      await queue(many(5, from));
      expect(within(files()!).getAllByRole("listitem")).toHaveLength(1);
    }
    expect(screen.queryByRole("button", { name: "Show all" }), "nothing more to show").toBeNull();
    await queue([]);
    expect(files()).toBeNull();
    // The next few are a new matter.
    await queue(many(2));
    expect(within(files()!).getAllByRole("listitem")).toHaveLength(2);
  });

  it("one that needs the person is never folded away", async () => {
    await show([...many(6), file("bad", "Too large", { state: "failed", lastError: "This file is too large for the server." })]);
    expect(within(files()!).getAllByRole("listitem").map((li) => li.querySelector(".el-rec__title")!.textContent)).toEqual(["File 0", "Too large"]);
  });

  it("folded: the one that goes up, else the first on its way, and at most three that stopped, in the group's order", () => {
    const of = (...states: (UploadItem["state"] | "coming")[]) => states.map((state, i) => ({ id: `u${i}`, state }));
    const ids = (files: ReturnType<typeof of>) => foldedFiles(files).map((f) => f.id);
    expect(ids(of("queued", "uploading", "queued", "queued"))).toEqual(["u1"]);
    expect(ids(of("queued", "queued", "queued", "queued"))).toEqual(["u0"]);
    expect(ids(of("coming", "coming", "uploading", "queued"))).toEqual(["u2"]);
    expect(ids(of("coming", "coming", "queued", "queued"))).toEqual(["u0"]);
    expect(ids(of("failed", "failed", "failed", "failed", "uploading"))).toEqual(["u0", "u1", "u2", "u4"]);
  });

  it("stand in the order they went up, whoever has them by now; those the server doesn't know yet after them", () => {
    const at = (...sessions: (string | null)[]) => inTheirOrder(sessions.map((session) => ({ session })), ["s1", "s2", "s3"]).map((f) => f.session);
    expect(at("s2", "s3", "s1", null)).toEqual(["s1", "s2", "s3", null]);
    expect(at("s9", null, "s1")).toEqual(["s1", "s9", null]);
  });
});

describe("from the queue to its place in the list", () => {
  const going = file("u1", "Interview", { state: "uploading", progress: 60, sessionId: "s1" });
  const others = [file("u2", "Site visit")];

  it("stands once: the server's row of a file waits while its own row says how far it is, and opens its page", async () => {
    await show([going, ...others], [recording("s1", "Interview"), OLD]);
    expect(screen.getAllByText("Interview")).toHaveLength(1);
    expect(document.querySelector("button[data-row-id=s1]")).toBeNull();
    fireEvent.click(within(rowOf("Interview")).getByRole("button", { name: "Interview" }));
    await act(flushAsync);
    expect(callsOf("session_detail")).toEqual([{ id: "s1" }]);
  });

  it("through: its row stays and says so until the list has the recording, which is asked for at once; never a gap, never twice", async () => {
    await show([going, ...others]);
    await queue([{ ...going, progress: 100 }, ...others]);
    const before = callsOf("library_refresh").length;
    // The list's answer is still on its way.
    respond("library_refresh", new Promise(() => undefined));
    await queue([{ ...others[0], state: "uploading" }]);
    expect(rowOf("Interview")).toHaveTextContent(/^InterviewUploaded$/);
    expect(callsOf("library_refresh").length).toBe(before + 1);
    await library([recording("s1", "Interview", { status: "processing", transcript: words() }), OLD]);
    expect(screen.getAllByText("Interview")).toHaveLength(1);
    expect(document.querySelector("button[data-row-id=s1]")).not.toBeNull();
    expect(within(files()!).getAllByRole("listitem").map((li) => li.querySelector(".el-rec__title")!.textContent), "it keeps its place").toEqual(["Interview", "Site visit"]);
  });

  it("through, and the list still has the old word of it: it stands once, among the files, as uploaded, until the new one comes", async () => {
    await show([{ ...going, progress: 100 }], [recording("s1", "Interview"), OLD]);
    await queue([]);
    expect(screen.getAllByText("Interview")).toHaveLength(1);
    expect(within(files()!).getByText("Interview").closest("li")).toHaveTextContent(/^InterviewUploaded$/);
    expect(ring("Interview")).toHaveAttribute("aria-valuenow", "100");
    await library([recording("s1", "Interview", { status: "failed", transcript: words({ final_status: "failed" }) }), OLD]);
    expect(rowOf("Interview")).toHaveTextContent(/Transcription failed.*Try again/);
    expect(files()).toBeNull();
  });

  it("one the person cancelled, or that stopped on the way, is not said to be uploaded", async () => {
    await show([{ ...going, progress: 100 }, ...others]);
    fireEvent.click(within(rowOf("Interview")).getByRole("button", { name: "Cancel" }));
    await queue(others);
    await act(flushAsync);
    expect(screen.queryByText("Interview")).toBeNull();
    await queue([{ ...going, id: "u9", sessionId: "s9", title: "Price list" }, ...others]);
    await queue(others);
    expect(screen.queryByText("Price list")).toBeNull();
  });

  const LATE = "This upload is no longer in the queue.";
  const failedThen = async () => {
    await library([recording("s1", "Interview", { status: "processing", transcript: words() }), OLD]);
    expect(rowOf("Interview")).toHaveTextContent("Transcribing…");
    await library([recording("s1", "Interview", { status: "failed", transcript: words({ final_status: "failed", final_error_code: "provider_timeout" }) }), OLD]);
    expect(rowOf("Interview")).toHaveTextContent(/Transcription failed.*Try again/);
  };

  it("a Cancel that came too late changes nothing: the file is through, and its recording is never missing, whatever becomes of it", async () => {
    await show([{ ...going, progress: 100 }, ...others], [recording("s1", "Interview"), OLD]);
    fail("upload_discard", LATE);
    fireEvent.click(within(rowOf("Interview")).getByRole("button", { name: "Cancel" }));
    await act(flushAsync);
    expect(screen.getByText(LATE)).toBeInTheDocument();
    await queue(others);
    expect(rowOf("Interview")).toHaveTextContent(/^InterviewUploaded$/);
    await failedThen();
  });

  it("the same when the queue is without it before the core has refused", async () => {
    await show([{ ...going, progress: 100 }, ...others], [recording("s1", "Interview"), OLD]);
    let refuse: (why: string) => void = () => undefined;
    respond("upload_discard", new Promise((_, no) => (refuse = no)));
    fireEvent.click(within(rowOf("Interview")).getByRole("button", { name: "Cancel" }));
    await queue(others);
    await act(async () => refuse(LATE));
    await act(flushAsync);
    expect(rowOf("Interview")).toHaveTextContent(/^InterviewUploaded$/);
    await failedThen();
  });

  it.each([
    ["stopped with all of it sent", { state: "failed", lastError: "The server could not verify this upload." }, "Discard"],
    ["another account's", { state: "verifying", heldFor: "sara@example.test" }, "Discard"],
    ["kept here for space", { state: "storage_full" }, "Delete"],
  ] as const)("one taken out on Needs you is nowhere said to be uploaded: %s", async (_, over, action) => {
    answerConfirm();
    const taken = file("u1", "Interview", { progress: 100, sessionId: "s1", ...over });
    const { rerender } = await show([taken], [OLD], "needs");
    fireEvent.click(within(rowOf("Interview")).getByRole("button", { name: action }));
    await act(flushAsync);
    expect(callsOf("upload_discard")).toEqual([{ id: "u1" }]);
    await queue([]);
    rerender(<LibraryV2 scopeRequest={{ scope: { kind: "view", view: "all" }, seq: 2 }} />);
    await act(flushAsync);
    expect(screen.queryByText("Interview")).toBeNull();
    expect(files()).toBeNull();
  });

  it("the queue's files: those that are through first, then its own order; none the list says more of", () => {
    const uploads = [file("a", "a", { sessionId: "s-a" }), makeUploadItem("call"), file("b", "b", { state: "failed" }), file("c", "c", { state: "verifying", sessionId: "s-c" })];
    const q = { uploads, importing: [uploads[0]], failed: [uploads[2]], verifying: [uploads[3]], landing: [file("z", "z", { sessionId: "s-z" }), uploads[0]] };
    expect(filesOf(q).map((f) => `${f.item.id}${f.land ? " lands" : ""}`)).toEqual(["z lands", "a", "b", "c"]);
    expect(filesOf(q, new Set(["s-c", "s-z"])).map((f) => f.item.id)).toEqual(["a", "b"]);
  });
});

describe("the whole way in one group", () => {
  const made = (over: Partial<NonNullable<LibraryItem["transcript"]>> = {}) => words({ final_status: "completed", final_transcript_id: "t1", preview: "Haan ji, Thursday.", ...over });
  const making = (done: number) => made({ views: { status: "making", default: "roman", progress: { roman: { done, total: 10 } } } });
  const ready = made({ views: { status: "ready", default: "roman", progress: {} } });
  const day = () => screen.getByRole("list", { name: "Recordings" });
  const titles = (list: HTMLElement | null) => (list ? within(list).queryAllByRole("listitem").map((li) => li.querySelector(".el-rec__title")?.textContent).filter(Boolean) : []);
  /** The file is through, and the server has it. */
  const sent = async (items: LibraryItem[], left: UploadItem[] = []) => {
    await show([file("u1", "Interview", { state: "uploading", progress: 100, sessionId: "s1" }), ...left]);
    await queue(left);
    await library(items);
  };
  const s1 = (over: Partial<LibraryItem>) => recording("s1", "Interview", { opened: false, file_name: "Interview", title_auto: true, ...over });
  /** A file that is ready shows it where it stood for a moment. */
  const moment = () => act(async () => {
    vi.advanceTimersByTime(READY_MS);
  });
  beforeEach(() => void vi.useFakeTimers({ toFake: ["Date", "setTimeout", "clearTimeout"], now: NOW }));

  it("a file stays in Importing while it is transcribed and improved, and goes to its day when it is ready", async () => {
    took([{ sound: 10, words: 90, views: 60 }]);
    await sent([s1({ status: "processing", transcript: words({ final_progress: { done: 1, total: 4, eta_seconds: 170 } }) }), OLD], [file("u2", "Site visit", { state: "uploading", progress: 5 })]);
    expect(screen.getByRole("heading", { name: "Importing · 2" })).toBeInTheDocument();
    expect(titles(files())).toEqual(["Interview", "Site visit"]);
    expect(titles(day())).toEqual(["Zoom with Acme"]);
    // When it will be ready stands at the row's end, where the others have their time, and not in its words too.
    expect(rowOf("Interview").querySelector(".el-rec__meta")).toHaveTextContent(/^Transcribing… part 2 of 4$/);
    const end = () => rowOf("Interview").querySelector(".el-rec__line:first-child > .el-rec__end");
    expect(end(), "the server's 170 seconds for its words, and 12 for its Roman Urdu").toHaveTextContent(/^Ready in about 4 min$/);
    await library([s1({ status: "completed", transcript: making(6) }), OLD]);
    expect(end(), "the same line through every step").toHaveTextContent(/^Ready in about \d min$/);
    expect(titles(files())).toEqual(["Interview", "Site visit"]);
    expect(rowOf("Interview")).toHaveTextContent("Converting to Roman Urdu… 60%");
    await library([s1({ status: "completed", transcript: ready }), OLD]);
    expect(titles(files()), "it is ready where the eye has it").toEqual(["Interview", "Site visit"]);
    expect(rowOf("Interview"), "its circle fills, and its first words come").toHaveClass("el-rec--ready");
    expect(rowOf("Interview")).toHaveTextContent("Haan ji, Thursday.");
    await library([s1({ status: "completed", transcript: ready }), OLD]);
    await moment();
    expect(titles(files()), "a moment later it goes to its day").toEqual(["Site visit"]);
    expect(titles(day())).toEqual(["Interview", "Zoom with Acme"]);
    expect(rowOf("Interview"), "nothing of it plays twice").not.toHaveClass("el-rec--ready");
  });

  it("two that are ready one after the other each have their own moment", async () => {
    const two = (id: string, title: string, over: Partial<LibraryItem>) => recording(id, title, { opened: false, ...over });
    await show([file("u1", "Interview", { state: "uploading", progress: 100, sessionId: "s1" }), file("u2", "Site visit")]);
    await queue([file("u2", "Site visit", { state: "uploading", progress: 100, sessionId: "s2" })]);
    await queue([]);
    await library([two("s1", "Interview", { status: "processing", transcript: words() }), two("s2", "Site visit", { status: "processing", transcript: words() }), OLD]);
    await library([two("s1", "Interview", { status: "completed", transcript: ready }), two("s2", "Site visit", { status: "processing", transcript: words() }), OLD]);
    await act(async () => void vi.advanceTimersByTime(READY_MS - 200));
    await library([two("s1", "Interview", { status: "completed", transcript: ready }), two("s2", "Site visit", { status: "completed", transcript: { ...ready!, final_transcript_id: "t2" } }), OLD]);
    await act(async () => void vi.advanceTimersByTime(200));
    expect(titles(files())).toEqual(["Site visit"]);
    await moment();
    expect(files()).toBeNull();
  });

  it("the same after a restart; only ids are kept", async () => {
    await sent([s1({ status: "processing", transcript: words() }), OLD]);
    expect(window.localStorage.getItem("echoledger-importing")).toBe('["s1"]');
    resetUploadsNow();
    resetImporting();
    cleanup();
    await show([], [s1({ status: "processing", transcript: words() }), OLD]);
    expect(titles(files())).toEqual(["Interview"]);
    await library([s1({ status: "completed", transcript: ready }), OLD]);
    await moment();
    expect(files()).toBeNull();
    expect(window.localStorage.getItem("echoledger-importing")).toBe("[]");
  });

  it("one that became ready while nobody looked is simply in its day", async () => {
    window.localStorage.setItem("echoledger-importing", '["s1"]');
    await show([], [s1({ status: "completed", transcript: ready }), OLD]);
    expect(files()).toBeNull();
    expect(titles(day())).toEqual(["Interview", "Zoom with Acme"]);
    expect(rowOf("Interview")).not.toHaveClass("el-rec--ready");
  });

  it("what was brought in elsewhere, and a call, are transcribed in their day as ever", async () => {
    await show([], [s1({ status: "processing", transcript: words() }), recording("c1", "Board call", { source_app: "zoom", status: "processing", transcript: words() }), OLD]);
    expect(files()).toBeNull();
    expect(titles(day())).toEqual(["Interview", "Board call", "Zoom with Acme"]);
  });

  it("one whose transcription failed goes to its day, and stays there when it is tried again", async () => {
    await sent([s1({ status: "processing", transcript: words() }), OLD]);
    await library([s1({ status: "failed", transcript: words({ final_status: "failed", final_error_code: "provider_timeout" }) }), OLD]);
    expect(files()).toBeNull();
    expect(rowOf("Interview")).toHaveTextContent(/Transcription failed.*Try again/);
    expect(rowOf("Interview"), "nothing is ready").not.toHaveClass("el-rec--ready");
    await library([s1({ status: "processing", transcript: words() }), OLD]);
    expect(files()).toBeNull();
    expect(titles(day())).toEqual(["Interview", "Zoom with Acme"]);
  });

  it("keeps its file's name until it is ready; then the old name stands under its own title until it is opened", async () => {
    const named = { title: "Delivery dates with Kestrel Foods" };
    await sent([s1({ status: "processing", transcript: words() }), OLD]);
    await library([s1({ ...named, status: "completed", transcript: making(3) }), OLD]);
    expect(titles(files()), "the server has named it already").toEqual(["Interview"]);
    await library([s1({ ...named, status: "completed", transcript: ready }), OLD]);
    const row = () => rowOf(named.title);
    expect(titles(files()), "its own name comes in its place").toEqual([named.title]);
    expect(row().querySelector(".el-rec__meta")).toHaveTextContent(/^from Interview$/);
    expect(row()).toHaveClass("el-rec--named");
    await moment();
    expect(titles(day())).toEqual([named.title, "Zoom with Acme"]);
    expect(row().querySelector(".el-rec__meta")).toHaveTextContent(/^from Interview$/);
    respond("transcript_detail", makeTranscript({ id: "t1" }));
    respond("session_mark_opened", undefined);
    fireEvent.click(document.querySelector("button[data-row-id=s1]")!);
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "Library" }));
    await act(flushAsync);
    expect(row().querySelector(".el-rec__meta")).toHaveTextContent(/^Haan ji, Thursday\.$/);
  });

  it.each([
    ["the server says that a person chose it", { title_source: "own" as const }],
    ["an older server says only that it didn't write it itself", {}],
  ])("a name the person gives it on the way stands there at once: %s", async (_, over) => {
    const own = { title: "Board meeting", title_auto: false, ...over };
    await sent([s1({ status: "processing", title_auto: false, title_source: "app", transcript: words() }), OLD]);
    expect(titles(files())).toEqual(["Interview"]);
    await library([s1({ ...own, status: "processing", transcript: words() }), OLD]);
    expect(titles(files()), "while it is transcribed").toEqual(["Board meeting"]);
    await library([s1({ ...own, status: "completed", transcript: making(3) }), OLD]);
    expect(titles(files()), "while it is improved").toEqual(["Board meeting"]);
    await library([s1({ ...own, status: "completed", transcript: ready }), OLD]);
    await moment();
    expect(titles(day())).toEqual(["Board meeting", "Zoom with Acme"]);
  });

  it("the old name stands there too for somebody who had looked at it before it was ready, until it is opened then", async () => {
    const named = { title: "Delivery dates with Kestrel Foods" };
    respond("session_opened", undefined);
    respond("transcript_detail", makeTranscript({ id: "t1" }));
    await sent([s1({ status: "processing", transcript: words() }), OLD]);
    const look = async () => {
      fireEvent.click(document.querySelector("button[data-row-id=s1]")!);
      await act(flushAsync);
      fireEvent.click(screen.getByRole("button", { name: "Library" }));
      await act(flushAsync);
    };
    await look();
    // The server knows that it was opened; its own name comes only now.
    await library([s1({ ...named, opened: true, status: "completed", transcript: ready }), OLD]);
    const meta = () => rowOf(named.title).querySelector(".el-rec__meta");
    expect(meta()).toHaveTextContent(/^from Interview$/);
    await moment();
    expect(titles(day())).toEqual([named.title, "Zoom with Acme"]);
    expect(meta()).toHaveTextContent(/^from Interview$/);
    await look();
    expect(meta()).toHaveTextContent(/^Haan ji, Thursday\.$/);
  });

  it("many: one line of them all, the one that goes up now in sight, else the one that will be ready first; Show all has them in their order", async () => {
    const all = [1, 2, 3, 4, 5].map((n) => file(`u${n}`, `File ${n}`));
    /** The core's queue from file `n` on: it goes up, with its id at the server, and the rest wait. */
    const from = (n: number, progress: number) => all.slice(n - 1).map((u, i) => (i === 0 ? { ...u, state: "uploading" as const, progress, sessionId: `s${n}` } : u));
    const has = (n: number) => recording(`s${n}`, `File ${n}`, { status: "processing", transcript: words() });
    await show(from(1, 100));
    await queue(from(2, 100));
    await library([has(1), OLD]);
    await queue(from(3, 20));
    await library([has(1), has(2), OLD]);
    expect(screen.getByRole("heading", { name: "Importing · 5" })).toBeInTheDocument();
    expect(titles(files())).toEqual(["File 3"]);
    fireEvent.click(screen.getByRole("button", { name: "Show all" }));
    expect(titles(files())).toEqual(["File 1", "File 2", "File 3", "File 4", "File 5"]);
    fireEvent.click(screen.getByRole("button", { name: "Show less" }));
    await queue([]);
    await act(flushAsync);
    expect(titles(files())).toEqual(["File 1"]);
  });

  it("one cancelled while the list has its recording already is gone from both", async () => {
    const going = file("u1", "Interview", { state: "uploading", progress: 40, sessionId: "s1" });
    await show([going], [s1({}), OLD]);
    expect(screen.getAllByText("Interview")).toHaveLength(1);
    fireEvent.click(within(rowOf("Interview")).getByRole("button", { name: "Cancel" }));
    await act(flushAsync);
    await queue([]);
    expect(screen.queryByText("Interview"), "the server forgets it with its next answer").toBeNull();
  });
});

describe("no internet right after the upload", () => {
  const OFFLINE = "You're offline. Check your internet connection and try again.";
  const gone = file("u1", "Interview", { state: "uploading", progress: 100, sessionId: "s1" });
  const day = () => screen.getByRole("list", { name: "Recordings" });
  const later = (ms: number) => act(async () => void vi.advanceTimersByTime(ms));
  const uploaded = () => {
    expect(screen.getAllByText("Interview")).toHaveLength(1);
    expect(within(files()!).getByText("Interview").closest("li")).toHaveTextContent(/^InterviewUploaded$/);
    expect(document.body).not.toHaveTextContent("Waiting to upload");
  };
  /** The server says it now: it is being transcribed. */
  const back = async () => {
    await library([recording("s1", "Interview", { status: "processing", transcript: words() }), OLD]);
    expect(within(files()!).getByText("Interview").closest("li")).toHaveTextContent(/^InterviewTranscribing…$/);
  };
  beforeEach(() => void vi.useFakeTimers({ toFake: ["Date", "setTimeout", "clearTimeout"], now: NOW }));

  it("the saved list has the old word of it: it waits among the files as uploaded, however long, never in its day as waiting to upload", async () => {
    await show([gone], [recording("s1", "Interview"), OLD]);
    fail("library_refresh", OFFLINE);
    await queue([]);
    uploaded();
    await later(3_600_000);
    uploaded();
    expect(within(day()).queryByText("Interview")).toBeNull();
    await back();
  });

  it("the same after a restart without internet; only ids are kept", async () => {
    await show([gone], [recording("s1", "Interview"), OLD]);
    fail("library_refresh", OFFLINE);
    await queue([]);
    cleanup();
    resetUploadsNow();
    resetImporting();
    expect(JSON.stringify({ ...window.localStorage })).not.toContain("Interview");
    await show([], [recording("s1", "Interview"), OLD]);
    uploaded();
    await back();
  });

  it("the saved list has never had it: it waits as well, also for somebody who looked at another page meanwhile", async () => {
    await show([gone]);
    fail("library_refresh", OFFLINE);
    await queue([]);
    await later(3_600_000);
    uploaded();
    cleanup();
    respond("upload_list", []);
    render(<LibraryV2 scopeRequest={{ scope: { kind: "view", view: "all" }, seq: 1 }} />);
    await act(flushAsync);
    uploaded();
    await back();
  });

  it("the list that comes is without it: it stays for a while, as the server may be in maintenance; an hour later it was deleted there, and goes", async () => {
    await show([gone]);
    await queue([]);
    uploaded();
    const sync = () => act(async () => void (await syncLibrary()));
    await later(60_000);
    await sync();
    uploaded();
    await later(MISSING_MS);
    await sync();
    expect(files()).toBeNull();
    expect(screen.queryByText("Interview")).toBeNull();
  });

  it("its own page says the same: all of it is uploaded, and the transcript comes by itself", async () => {
    await show([gone], [recording("s1", "Interview"), OLD]);
    fail("library_refresh", OFFLINE);
    await queue([]);
    fireEvent.click(document.querySelector("button[data-row-id=s1]")!);
    await act(flushAsync);
    const step = within(screen.getByRole("list", { name: "Progress" })).getAllByRole("listitem")[0];
    expect(step).toHaveTextContent(/^Uploaded$/);
    expect(within(step).getByRole("progressbar")).toHaveAttribute("aria-valuenow", "100");
    expect(screen.getByText("The transcript appears here when it is ready. You can keep working meanwhile.")).toBeInTheDocument();
    expect(document.body).not.toHaveTextContent("Waiting to upload");
  });

  it("one the person took out, or that went to another account, is not uploaded by that", async () => {
    answerConfirm();
    await show([{ ...gone, progress: 60 }], [recording("s1", "Interview"), OLD]);
    fail("library_refresh", OFFLINE);
    fireEvent.click(within(rowOf("Interview")).getByRole("button", { name: "Cancel" }));
    await act(flushAsync);
    await queue([]);
    await later(3_600_000);
    expect(screen.queryByText("Interview")).toBeNull();
    expect(files()).toBeNull();
  });
});

describe("a percent draws its own row and nothing else", () => {
  it("the list isn't drawn again while one file goes up and others wait", async () => {
    const at = (progress: number) => [file("u0", "File 0", { state: "uploading", progress }), ...Array.from({ length: 119 }, (_, i) => file(`u${i + 1}`, `File ${i + 1}`))];
    await show(at(1));
    vi.mocked(model.rowModel).mockClear();
    for (let p = 2; p <= 60; p++) await queue(at(p));
    expect(rowOf("File 0")).toHaveTextContent("Uploading… 60%");
    expect(ring("File 0")).toHaveAttribute("aria-valuenow", "60");
    expect(vi.mocked(model.rowModel), "no row of the library was worked out again").not.toHaveBeenCalled();
  });
});

describe("the recording's own row, until it is ready", () => {
  const at = (over: Partial<LibraryItem>) => recording("s1", "Interview", { opened: false, ...over });
  const mark = () => rowOf("Interview").querySelector(".el-rec-avatar")!;

  it("transcribed: an outline without a colour, its parts round it, and where its time was when it will be ready", async () => {
    await show([], [at({ status: "processing", transcript: words({ final_progress: { done: 1, total: 4, eta_seconds: 170 } }) }), OLD]);
    expect(rowOf("Interview").querySelector(".el-rec__meta")).toHaveTextContent(/^Transcribing… part 2 of 4$/);
    expect(within(rowOf("Interview")).getByRole("progressbar", { name: "Transcribing…" })).toHaveAttribute("aria-valuenow", "25");
    expect(mark()).toHaveClass("el-rec-avatar--way");
    expect(mark().className).not.toMatch(/--tint-/);
    const end = () => rowOf("Interview").querySelector(".el-rec__line:first-child > .el-rec__end");
    expect(end(), "nobody knows how long its Roman Urdu takes here: its time stays").toHaveTextContent("12:00 PM");
    cleanup();
    took([{ sound: 10, words: 90, views: 60 }]);
    await show([], [at({ status: "processing", transcript: words({ final_progress: { done: 1, total: 4, eta_seconds: 170 } }) }), OLD]);
    expect(end()).toHaveTextContent(/^Ready in about 4 min$/);
    await library([at({ status: "completed", transcript: words({ final_status: "completed", final_transcript_id: "t1", preview: "Haan ji, Thursday." }) }), OLD]);
    expect(end(), "ready, its time is back").toHaveTextContent("12:00 PM");
  });

  it("one that takes much longer than usual says so where it said when it would be ready", async () => {
    vi.useFakeTimers({ toFake: ["Date", "setTimeout", "clearTimeout", "setInterval", "clearInterval"], now: NOW });
    const slow = at({ status: "processing", updated_at: NOW.toISOString(), processing_since: NOW.toISOString(), transcript: words({ final_progress: { done: 0, total: 1, eta_seconds: 20 } }) });
    await show([], [slow, OLD]);
    for (let s = 0; s < 200; s += 20) {
      await act(async () => void (await vi.advanceTimersByTimeAsync(20_000)));
      await library([slow, OLD]);
    }
    expect(rowOf("Interview").querySelector(".el-rec__line:first-child > .el-rec__end")).toHaveTextContent(/^Taking longer than usual$/);
    expect(rowOf("Interview").querySelector(".el-rec__meta")).toHaveTextContent(/^Transcribing…$/);
  });

  it("the table says it after its words, in its Status", async () => {
    window.localStorage.setItem("echoledger-v2-library-layout", "table");
    took([{ sound: 10, words: 90, views: 60 }]);
    await show([], [at({ status: "processing", transcript: words({ final_progress: { done: 1, total: 4, eta_seconds: 170 } }) }), OLD]);
    const row = screen.getByRole("button", { name: "Interview" }).closest("tr") as HTMLElement;
    expect(within(row).getByText("Transcribing… part 2 of 4").closest(".el-converting")).toHaveTextContent(/^Transcribing… part 2 of 4Ready in about 4 min$/);
  });

  it("what the newest recordings took is asked for while something is on its way, and only then", async () => {
    const ready = makeItem("old", { title: "Zoom with Acme", duration_ms: 600_000, processing_since: "2026-10-23T09:00:00Z", transcript: words({ final_status: "completed", final_transcript_id: "t-old", preview: "Hello." }) });
    respond("transcript_detail", makeTranscript({ id: "t-old", completed_at: "2026-10-23T09:01:30Z" }));
    await show([], [ready]);
    expect(callsOf("transcript_detail")).toEqual([]);
    await library([at({ status: "processing", language: "en", transcript: words() }), ready]);
    expect(callsOf("transcript_detail")).toEqual([{ id: "t-old" }]);
    // Two minutes of sound at nine seconds each.
    expect(rowOf("Interview").querySelector(".el-rec__line:first-child > .el-rec__end")).toHaveTextContent(/^Ready in about 1 min$/);
  });

  it("the app's badge lies on the ring, as it lies on the circle; a voice note's comes with the colour", async () => {
    await show([], [at({ source_app: "whatsapp", source_app_label: "WhatsApp", status: "processing", transcript: words({ final_progress: { done: 3, total: 4, eta_seconds: null } }) }), OLD]);
    const badge = mark().querySelector(".el-rec-avatar__badge")!;
    expect(ring("Interview")!.compareDocumentPosition(badge) & Node.DOCUMENT_POSITION_FOLLOWING, "what comes later is drawn over what came before").toBeTruthy();
    await library([at({ status: "processing", transcript: words() }), OLD]);
    expect(mark().querySelector(".el-rec-avatar__badge")).toBeNull();
    await library([at({ status: "completed", transcript: words({ final_status: "completed", final_transcript_id: "t1", preview: "Haan ji, Thursday." }) }), OLD]);
    expect(mark().querySelector(".el-rec-avatar__badge")).toHaveClass("el-rec-avatar__badge--late");
    expect(rowOf("Zoom with Acme").querySelector(".el-rec-avatar__badge"), "one that was ready all along simply is").not.toHaveClass("el-rec-avatar__badge--late");
  });

  it("in one piece nobody knows how far it is: an empty ring, no number", async () => {
    await show([], [at({ status: "processing", transcript: words() }), OLD]);
    expect(rowOf("Interview")).toHaveTextContent("Transcribing…");
    expect(ring("Interview")).toBeNull();
    expect(rowOf("Interview").querySelector(".el-ring")).not.toBeNull();
  });

  it("improved, then ready: the circle fills with its colour and its first words stand there; only for a row that was on its way", async () => {
    const views = (status: "making" | "ready", done = 0) => ({ status, default: "roman" as const, progress: done ? { roman: { done, total: 10 } } : {} });
    const made = { final_status: "completed", final_transcript_id: "t1", preview: "Haan ji, Thursday." };
    await show([], [at({ status: "completed", transcript: words({ ...made, views: views("making", 6) }) }), OLD]);
    expect(within(rowOf("Interview")).getByRole("progressbar", { name: "Converting to Roman Urdu…" })).toHaveAttribute("aria-valuenow", "60");
    expect(rowOf("Interview")).not.toHaveClass("el-rec--ready");
    await library([at({ status: "completed", transcript: words({ ...made, views: views("ready") }) }), OLD]);
    expect(rowOf("Interview")).toHaveTextContent("Haan ji, Thursday.");
    expect(rowOf("Interview")).toHaveClass("el-rec--ready");
    expect(mark().className).toMatch(/--tint-/);
    expect(ring("Interview"), "its ring closes for the eye alone").toBeNull();
    expect(rowOf("Zoom with Acme"), "one that was ready all along simply is").not.toHaveClass("el-rec--ready");
  });

  it("a call that goes up from this computer says so, without a number that is true of one of its files only; from a phone, that it waits", async () => {
    const call = (state: UploadItem["state"], progress: number) => [makeUploadItem("c1", { title: "Board call", state, progress, sessionId: "s1" })];
    await show(call("uploading", 99), [at({}), recording("s2", "From the phone"), OLD]);
    for (const uploads of [call("uploading", 99), call("uploading", 100), call("uploading", 1)]) {
      await queue(uploads);
      expect(rowOf("Interview")).toHaveTextContent("Uploading…");
      expect(rowOf("Interview")).not.toHaveTextContent(/%|Checking/);
      expect(ring("Interview")).toBeNull();
    }
    expect(rowOf("From the phone")).toHaveTextContent("Waiting to upload");
    expect(ring("From the phone")).toBeNull();
    await queue(call("verifying", 100));
    expect(rowOf("Interview")).toHaveTextContent("Checking upload…");
  });

  it("the plan's limit: what it waits for, without the red of a failure and without a Try again that can't help", async () => {
    await show([], [at({ status: "failed", transcript: words({ final_status: "failed", final_error_code: "budget_exceeded" }) }), OLD]);
    expect(rowOf("Interview")).toHaveTextContent("This month's transcription limit was reached.");
    expect(rowOf("Interview")).not.toHaveTextContent("Try again");
    expect(rowOf("Interview").querySelector(".el-rec-state--danger")).toBeNull();
  });
});
