// DS-11: from the file to the finished recording in one language. A file on its way is a row of the list (WayRow.tsx): its
// kind as its mark, one line of words, the ring where the app knows how far it is, Cancel with the pointer or the
// keyboard. Many files fold behind their heading. Once the server has a file its recording's row takes over, without a
// gap and never twice; a percent draws its own row and nothing else; and the row is the same while it is transcribed and
// improved, until it is ready.
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import type { LibraryItem, UploadItem } from "../../lib/ipc";
import { callsOf, emitEvent, flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { makeItem, makeUploadItem } from "../../test/fixtures";
import { answerConfirmForTests } from "../../lib/confirm";
import { kindOfUpload, rememberFiles, resetFilms } from "../../lib/films";
import { resetUploadsNow } from "../../lib/uploadsNow";
import { ImportSheetV2 } from "./ImportSheetV2";
import { LibraryV2 } from "./LibraryV2";
import { filesOf, foldedFiles } from "./QueueV2";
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
const files = () => screen.queryByRole("list", { name: "Importing" });
const rowOf = (title: string) => screen.getByText(title).closest("li") as HTMLElement;
const ring = (title: string) => within(rowOf(title)).queryByRole("progressbar");

beforeEach(() => {
  resetTauriMock();
  window.localStorage.clear();
  resetUploadsNow();
  resetFilms();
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

  it("the time left stands where the other rows have their time, once it is measured; Cancel has the same place", async () => {
    const going = file("u1", "Site visit", { state: "uploading", progress: 10 });
    await show([going, file("u2", "Price list")]);
    const place = () => rowOf("Site visit").querySelector(".el-rec__line:first-child > .el-rec__end") as HTMLElement;
    expect(within(place()).getByRole("button", { name: "Cancel" })).toBeInTheDocument();
    expect(place(), "nothing is known yet, and nothing is said").toHaveTextContent(/^Cancel$/);
    for (const [progress, seconds] of [[20, 20], [30, 40]]) {
      vi.setSystemTime(NOW.getTime() + seconds * 1000);
      await queue([{ ...going, progress }, file("u2", "Price list")]);
    }
    expect(place()).toHaveTextContent(/^about 2 min leftCancel$/);
    expect(rowOf("Price list"), "one that only waits").not.toHaveTextContent("left");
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
  const SAID = "It didn't arrive complete. It is still on this computer.";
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
    expect(within(rowOf("Board call")).getByText(SAID)).toHaveClass("el-way__line--stopped");
    expect(rowOf("Interview")).not.toHaveTextContent("Not uploaded");
    for (const title of ["Interview", "Board call"]) expect(within(rowOf(title)).getAllByRole("button", { name: "Try again" })).toHaveLength(1);
  });

  it("whose file is gone from this computer offers no Try again, which couldn't help", async () => {
    await show([file("u1", "Interview", { state: "failed", lastError: "I/O error: The system cannot find the file specified. (os error 2)" })]);
    expect(within(rowOf("Interview")).getByText("This recording isn't on this computer any more")).toBeInTheDocument();
    expect(within(rowOf("Interview")).getAllByRole("button").map((b) => b.textContent)).toEqual(["Cancel"]);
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

  it("folded: the one that goes up, else the next, and at most three that stopped, in the queue's order", () => {
    const of = (...states: UploadItem["state"][]) => states.map((state, i) => ({ item: file(`u${i}`, `${i}`, { state }), land: false }));
    const ids = (files: ReturnType<typeof of>) => foldedFiles(files).map((f) => f.item.id);
    expect(ids(of("queued", "uploading", "queued", "queued"))).toEqual(["u1"]);
    expect(ids(of("queued", "queued", "queued", "queued"))).toEqual(["u0"]);
    expect(ids(of("failed", "failed", "failed", "failed", "uploading"))).toEqual(["u0", "u1", "u2", "u4"]);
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
    expect(within(files()!).getAllByRole("listitem")).toHaveLength(1);
  });

  it("through, and the list still has the old word of it: its row waits for the new one", async () => {
    await show([{ ...going, progress: 100 }], [recording("s1", "Interview"), OLD]);
    await queue([]);
    expect(rowOf("Interview")).toHaveTextContent("Uploaded");
    expect(document.querySelector("button[data-row-id=s1]")).toBeNull();
    await library([recording("s1", "Interview", { status: "failed", transcript: words({ final_status: "failed" }) }), OLD]);
    expect(rowOf("Interview")).toHaveTextContent("Failed · Try again");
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

  it("transcribed: an outline without a colour, its parts round it, and the time left the server measured", async () => {
    await show([], [at({ status: "processing", transcript: words({ final_progress: { done: 1, total: 4, eta_seconds: 170 } }) }), OLD]);
    expect(rowOf("Interview")).toHaveTextContent("Transcribing… part 2 of 4 · about 3 min left");
    expect(within(rowOf("Interview")).getByRole("progressbar", { name: "Transcribing…" })).toHaveAttribute("aria-valuenow", "25");
    expect(mark()).toHaveClass("el-rec-avatar--way");
    expect(mark().className).not.toMatch(/--tint-/);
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
