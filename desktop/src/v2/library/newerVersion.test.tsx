// A recording got a better version of its text (Improve, "Use this version") while its page was open: Accept and Dismiss of a
// suggested fix, Replace all, its Undo and Restore original are for the version before, and the server changes nothing. The
// page shows the version of now with its own suggestions and says why; what was typed into Find and replace stays.
import { beforeEach, describe, expect, it, onTestFinished, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import type { LibraryItem, TranscriptDetail } from "../../lib/ipc";
import { callsOf, emitEvent, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeItem, makeTranscript } from "../../test/fixtures";
import { answerConfirm } from "../../test/confirm";
import { LibraryV2 } from "./LibraryV2";
import { forgetUnsavedLines } from "./unsavedLines";
import { applyLanguage } from "../../i18n";
import ur from "../../i18n/ur.json";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const CLOSED = "That suggestion is no longer open.";
const NEWER = "This recording has a newer version of its text now. Nothing was changed.";
const ITEM: LibraryItem = makeItem("s1", {
  title: "Kick-off", duration_ms: 60_000,
  transcript: { final_status: "completed", final_transcript_id: "tr-1", live_available: false, preview: "Hello" },
});
const MOVED: LibraryItem = { ...ITEM, transcript: { ...ITEM.transcript!, final_transcript_id: "tr-2" } };
const said = (text: string): TranscriptDetail["segments"] => [{ channel: 1, speaker: "Me", start_ms: 0, end_ms: 4000, text }];
/** Each version counts its own suggested fixes from 0. */
const OLD = makeTranscript({ id: "tr-1", edited_at: "2027-01-01T08:00:00Z", segments: said("The price is 4,000, Ahmd."), suggestions: [{ id: 0, index: 0, from: "Ahmd", to: "Ahmad", reason: "name", status: "open" }] });
const BETTER = makeTranscript({ id: "tr-2", segments: said("The price is 14,000 in all, Aly."), suggestions: [{ id: 0, index: 0, from: "Aly", to: "Ali", reason: "name", status: "open" }] });

/** What the server says of a version that the recording does not show any more, as the core hands it on (net/api.rs edit_refusal). */
const refusal = (message: string) => ({ code: "transcript_replaced", message, text: message, transcript: BETTER });
const lines = () => [...document.querySelectorAll(".el-segment__text")].map((p) => p.textContent?.replace(/Listen again$/, ""));
const tools = () => screen.getByRole("toolbar", { name: "Transcript tools" });
const told = () => screen.getByRole("status", { name: "Notifications" });
const press = async (button: HTMLElement) => {
  fireEvent.click(button);
  await act(flushAsync);
};
const fix = (name: string) => screen.getByRole("button", { name: `Suggested fix: ${name}` });
const dialog = (name = "Find and replace") => screen.getByRole("dialog", { name });
const field = (name: string) => within(dialog()).getByRole("textbox", { name });
const openReplace = async (find: string, replace: string) => {
  await press(within(tools()).getByRole("button", { name: "Find and replace" }));
  fireEvent.change(field("Find"), { target: { value: find } });
  fireEvent.change(field("Replace with"), { target: { value: replace } });
};
/** The Library hears of the better version by itself. */
const sync = async () => {
  respond("library_list", [MOVED]);
  respond("library_refresh", [MOVED]);
  await emitEvent("library:updated", 1);
  await act(flushAsync);
};

async function open() {
  render(<LibraryV2 openRequest={{ id: "s1", seq: 1 }} />);
  await act(flushAsync);
  await act(flushAsync);
}

describe("the recording has a newer version of its text", () => {
  beforeEach(() => {
    resetTauriMock();
    forgetUnsavedLines();
    respond("library_list", [ITEM]);
    // As the core does: the list is kept, and every page hears of it and reads it.
    respondWith("library_refresh", () => {
      if (!callsOf("transcript_suggestion").length && !callsOf("transcript_replace").length && !callsOf("transcript_restore").length) return [ITEM];
      respond("library_list", [MOVED]);
      void emitEvent("library:updated", 1);
      return [MOVED];
    });
    respond("session_detail", { playback_url: "https://ledger.example.com/a.m4a", speaker_names: {} });
    respondWith("transcript_detail", (a) => ((a as { id: string }).id === "tr-2" ? BETTER : OLD));
    respond("transcript_revisions", { data: [{ id: "r1", source: "edit", author: "Ayesha", created_at: "2027-01-01T08:00:00Z" }] });
    respondWith("transcript_suggestion", (a) => ((a as { id: string }).id === "tr-1" ? Promise.reject(refusal(CLOSED)) : { ...BETTER, segments: said("The price is 14,000 in all, Ali."), suggestions: [] }));
    respondWith("transcript_replace", (a) => ((a as { id: string }).id === "tr-1" ? Promise.reject(refusal(NEWER)) : { replaced: 1, transcript: { ...BETTER, segments: said("The price is 5,000 in all, Aly.") } }));
    respondWith("transcript_restore", (a) => ((a as { id: string }).id === "tr-1" ? Promise.reject(refusal(NEWER)) : BETTER));
    Object.assign(HTMLMediaElement.prototype, { play: vi.fn(() => Promise.resolve()), pause: vi.fn() });
    Element.prototype.scrollIntoView = vi.fn();
  });

  it.each(["Accept", "Dismiss"])("%s of a suggested fix: the page shows it with its own fixes, none of them opens by itself, and it says why", async (button) => {
    await open();
    await press(fix("Ahmd to Ahmad"));
    const [read, synced] = [callsOf("transcript_detail").length, callsOf("library_refresh").length];
    await press(screen.getByRole("button", { name: button }));
    await act(flushAsync);

    expect(callsOf("transcript_suggestion")).toEqual([{ id: "tr-1", suggestion: 0, accept: button === "Accept" }]);
    expect(lines()).toEqual(["The price is 14,000 in all, Aly."]);
    expect(told()).toHaveTextContent(CLOSED);
    expect(told()).not.toHaveTextContent("Changed to");
    // The fix with the same number there is another one: nobody has asked for it, and no key lands on its Accept.
    expect(fix("Aly to Ali")).toHaveAttribute("aria-expanded", "false");
    expect(screen.queryByRole("button", { name: "Accept" })).toBeNull();
    expect(screen.getByRole("button", { name: "Review" })).toHaveFocus();
    expect(callsOf("transcript_detail").length, "it came with the answer").toBe(read);
    expect(callsOf("library_refresh").length, "its row and its other pages hear of it").toBeGreaterThan(synced);

    await press(fix("Aly to Ali"));
    await press(screen.getByRole("button", { name: "Accept" }));
    expect(callsOf("transcript_suggestion").at(-1)).toEqual({ id: "tr-2", suggestion: 0, accept: true });
    expect(lines()).toEqual(["The price is 14,000 in all, Ali."]);
  });

  it("a fix opened there before the Library names that version stays open when it does", async () => {
    respond("library_refresh", [ITEM]);
    await open();
    await press(fix("Ahmd to Ahmad"));
    await press(screen.getByRole("button", { name: "Accept" }));
    await press(fix("Aly to Ali"));
    await sync();
    expect(fix("Aly to Ali")).toHaveAttribute("aria-expanded", "true");
    expect(screen.getByRole("button", { name: "Accept" })).toBeInTheDocument();
  });

  it("the Library brings it while a fix is open: the one with that number there does not open in its place", async () => {
    await open();
    await press(fix("Ahmd to Ahmad"));
    await sync();
    expect(lines()).toEqual(["The price is 14,000 in all, Aly."]);
    expect(fix("Aly to Ali")).toHaveAttribute("aria-expanded", "false");
    expect(screen.queryByRole("button", { name: "Accept" })).toBeNull();
  });

  it("Replace all: what was typed stays in its fields with the reason, and the next press is for the version of now", async () => {
    await open();
    await openReplace("4,000", "5,000");
    expect(within(dialog()).getByRole("status")).toHaveTextContent("1 place");
    await press(within(dialog()).getByRole("button", { name: "Replace all" }));
    await act(flushAsync);

    expect(callsOf("transcript_replace").map((c) => c.id)).toEqual(["tr-1"]);
    expect([field("Find"), field("Replace with")].map((f) => (f as HTMLInputElement).value)).toEqual(["4,000", "5,000"]);
    expect(within(dialog()).getByRole("alert")).toHaveTextContent(NEWER);
    expect(lines()).toEqual(["The price is 14,000 in all, Aly."]);

    fireEvent.change(field("Find"), { target: { value: "14,000" } });
    expect(within(dialog()).getByRole("status"), "counted in the version of now").toHaveTextContent("1 place");
    await press(within(dialog()).getByRole("button", { name: "Replace all" }));
    expect(callsOf("transcript_replace").at(-1)).toMatchObject({ id: "tr-2", find: "14,000", replace: "5,000" });
    expect(lines()).toEqual(["The price is 5,000 in all, Aly."]);
    expect(screen.queryByRole("dialog", { name: "Find and replace" })).toBeNull();
  });

  it("Replace all over an open fix: the box goes with its version, and the keyboard stays in the window", async () => {
    await open();
    await press(fix("Ahmd to Ahmad"));
    await openReplace("4,000", "5,000");
    const button = within(dialog()).getByRole("button", { name: "Replace all" });
    button.focus();
    await press(button);
    await act(flushAsync);
    expect(dialog()).toContainElement(document.activeElement as HTMLElement);
    await press(within(dialog()).getByText("Close"));
    await act(flushAsync);
    expect(fix("Aly to Ali")).toHaveAttribute("aria-expanded", "false");
  });

  it("the Library hears of it while Find and replace is open: nothing typed is lost, and closed without a press the version of now comes", async () => {
    await open();
    await openReplace("4,000", "5,000");
    await sync();
    expect([field("Find"), field("Replace with")].map((f) => (f as HTMLInputElement).value)).toEqual(["4,000", "5,000"]);
    expect(lines(), "never another text under the hands").toEqual(["The price is 4,000, Ahmd."]);

    await press(within(dialog()).getByText("Close"));
    await act(flushAsync);
    expect(lines()).toEqual(["The price is 14,000 in all, Aly."]);
    expect(callsOf("transcript_replace")).toEqual([]);
  });

  it("Restore original: the history closes, and the page says that nothing was changed", async () => {
    answerConfirm().mockReturnValue(true);
    await open();
    await press(within(tools()).getByRole("button", { name: "History" }));
    await press(within(dialog("History")).getByRole("button", { name: "Restore original" }));
    await act(flushAsync);

    expect(callsOf("transcript_restore")).toEqual([{ id: "tr-1" }]);
    expect(lines()).toEqual(["The price is 14,000 in all, Aly."]);
    expect(told()).toHaveTextContent(NEWER);
    expect(told()).not.toHaveTextContent("The original text is back");
    expect(screen.queryByRole("dialog", { name: "History" })).toBeNull();
  });

  it("Undo of a Replace all, when it came after that: the words of now stay, and it says so", async () => {
    const replaced = { ...OLD, segments: said("The price is 5,000, Ahmd.") };
    respond("transcript_replace", { replaced: 1, transcript: replaced });
    await open();
    await openReplace("4,000", "5,000");
    await press(within(dialog()).getByRole("button", { name: "Replace all" }));
    expect(lines()).toEqual(["The price is 5,000, Ahmd."]);
    respondWith("transcript_replace", () => Promise.reject(refusal(NEWER)));
    await press(screen.getByRole("button", { name: "Undo" }));
    await act(flushAsync);

    expect(callsOf("transcript_replace").at(-1)).toMatchObject({ id: "tr-1", find: "5,000", replace: "4,000" });
    expect(lines()).toEqual(["The price is 14,000 in all, Aly."]);
    expect(told()).toHaveTextContent(NEWER);
    expect(told()).not.toHaveTextContent("The words are back as they were");
  });

  describe("the answer comes late", () => {
    let refuse: (now?: TranscriptDetail) => Promise<void>;
    beforeEach(async () => {
      const other = makeItem("s2", { title: "Standup", transcript: { final_status: "completed", final_transcript_id: "tr-9", live_available: false, preview: "Hi" } });
      respond("library_list", [ITEM, other]);
      respond("library_refresh", [ITEM, other]);
      respondWith("transcript_detail", (a) => ({ "tr-9": makeTranscript({ id: "tr-9", segments: said("Standup.") }), "tr-2": BETTER })[(a as { id: string }).id] ?? OLD);
      respondWith("transcript_suggestion", () => new Promise((_, no) => { refuse = async (transcript = BETTER) => { no({ ...refusal(CLOSED), transcript }); await act(flushAsync); }; }));
    });

    it("another recording is open by then: its page stays as it is", async () => {
      const { rerender } = render(<LibraryV2 openRequest={{ id: "s1", seq: 1 }} />);
      await act(flushAsync);
      await act(flushAsync);
      await press(fix("Ahmd to Ahmad"));
      await press(screen.getByRole("button", { name: "Accept" }));
      rerender(<LibraryV2 openRequest={{ id: "s2", seq: 2 }} />);
      await act(flushAsync);
      await act(flushAsync);
      await refuse();
      expect(screen.getByRole("heading", { level: 1, name: "Standup" })).toBeInTheDocument();
      expect(lines()).toEqual(["Standup."]);
    });

    it("the Library has brought the version of now by then, and a line was changed there: those words stay", async () => {
      await open();
      await press(fix("Ahmd to Ahmad"));
      await press(screen.getByRole("button", { name: "Accept" }));
      respondWith("transcript_detail", () => ({ ...BETTER, segments: said("The price is 15,000 in all, Aly.") }));
      await sync();
      await refuse();
      expect(lines()).toEqual(["The price is 15,000 in all, Aly."]);
      expect(told()).toHaveTextContent(CLOSED);
    });

    it("a line has the keyboard by then: no other text comes under the hands, and it says why all the same", async () => {
      await open();
      await press(fix("Ahmd to Ahmad"));
      await press(screen.getByRole("button", { name: "Accept" }));
      await press(within(tools()).getByRole("button", { name: "Edit text" }));
      fireEvent.click(screen.getByRole("button", { name: /^Edit line 1:/ }));
      const box = screen.getByRole("textbox", { name: "Edit line" });
      expect(box).toHaveFocus();
      fireEvent.change(box, { target: { value: "The price is 4,500, Ahmd." } });
      await refuse({ ...BETTER, segments: [...said("Good morning."), ...BETTER.segments] });
      expect(screen.getByRole("textbox", { name: "Edit line" })).toBe(box);
      expect(box).toHaveValue("The price is 4,500, Ahmd.");
      expect(document.querySelectorAll("li.el-segment"), "the lines of the version before").toHaveLength(1);
      expect(told()).toHaveTextContent(CLOSED);
      // Left: the version of now comes, from the Library as always.
      await sync();
      fireEvent.keyDown(box, { key: "Escape" });
      await act(flushAsync);
      expect(lines()).toEqual(["The price is 14,000 in all, Aly."]);
    });
  });

  it("a version that is only looked at offers no fix: nothing can be changed there", async () => {
    respond("library_list", [{ ...MOVED, transcript: { ...MOVED.transcript!, alternate_transcript_id: "tr-1", alternate_status: "completed", alternate_language: "en" } }]);
    respond("library_refresh", [{ ...MOVED, transcript: { ...MOVED.transcript!, alternate_transcript_id: "tr-1", alternate_status: "completed", alternate_language: "en" } }]);
    respondWith("transcript_detail", (a) => ((a as { id: string }).id === "tr-2" ? BETTER : { ...OLD, kind: "previous" }));
    await open();
    expect(fix("Aly to Ali")).toBeInTheDocument();
    await press(screen.getByRole("radio", { name: /^Previous/ }));
    await act(flushAsync);
    expect(lines()).toEqual(["The price is 4,000, Ahmd."]);
    expect(screen.queryByRole("button", { name: /^Suggested fix/ })).toBeNull();
    expect(screen.queryByRole("button", { name: "Review" })).toBeNull();
  });

  it("says it in Urdu too", async () => {
    applyLanguage("ur", ur);
    onTestFinished(() => applyLanguage("en", {}));
    await open();
    await press(document.querySelector<HTMLElement>(".el-recording__viewbar[role=toolbar] button:nth-of-type(3)")!);
    const typed = [...document.querySelectorAll<HTMLInputElement>("dialog input[type=text], [role=dialog] input[type=text], [role=dialog] input:not([type])")];
    fireEvent.change(typed[0], { target: { value: "4,000" } });
    fireEvent.change(typed[1], { target: { value: "5,000" } });
    await press([...document.querySelectorAll<HTMLElement>("[role=dialog] button")].at(-1)!);
    expect(document.querySelector("[role=dialog] [role=alert]")).toHaveTextContent((ur as Record<string, string>)[NEWER]);
    expect((ur as Record<string, string>)[CLOSED]).toBeTruthy();
  });
});
