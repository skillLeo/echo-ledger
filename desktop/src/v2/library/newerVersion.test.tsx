// A recording got a better version of its text (Improve, "Use this version") while its page was open: Accept and Dismiss of a
// suggested fix, Replace all, its Undo and Restore original are for the version before, and the server changes nothing. The
// page shows the version of now with its own suggestions and says why; what was typed into Find and replace stays.
import { beforeEach, describe, expect, it, onTestFinished, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import type { LibraryItem, TranscriptDetail, TranscriptViewsState } from "../../lib/ipc";
import { callsOf, emitEvent, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeItem, makeTranscript } from "../../test/fixtures";
import { answerConfirm } from "../../test/confirm";
import { LibraryV2 } from "./LibraryV2";
import { recordingCopy } from "./organise";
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

  describe("read in a Show as view", () => {
    type Status = TranscriptViewsState["status"];
    /** The words of each version's views; neither version was ever edited, as usual after an Improve. */
    const WORDS: Record<string, Pick<TranscriptViewsState, "roman" | "english">> = {
      "tr-1": { roman: ["Qeemat 4,000 hai, Ahmd."], english: ["It costs 4,000, Ahmd."] },
      "tr-2": { roman: ["Qeemat 14,000 hai, Aly."], english: ["It costs 14,000, Aly."] },
    };
    const state = (id: string, status: Status = "ready"): TranscriptViewsState => ({
      status, available: ["roman", "english"], default: "roman", progress: {}, model: null, made_at: null, error: null, ...(status === "ready" ? WORDS[id] : { roman: null, english: null }),
    });
    /** The two versions, the views of the better one in `status`, and the view the recording opens in. */
    const readIn = (status: Status = "ready", opensIn: "roman" | "original" = "original", available: TranscriptViewsState["available"] = ["roman", "english"]) => {
      const views = (s: Status, which = available) => ({ status: s, available: which, default: opensIn, progress: {} });
      const old = { ...OLD, edited_at: null, views: views("ready", ["roman", "english"]) };
      const now = { ...BETTER, views: views(status) };
      respondWith("transcript_detail", (a) => ((a as { id: string }).id === "tr-2" ? now : old));
      respondWith("transcript_views", (a) => state((a as { id: string }).id, (a as { id: string }).id === "tr-2" ? status : "ready"));
      respondWith("transcript_views_make", (a) => state((a as { id: string }).id, "making"));
      respondWith("transcript_replace", (a) => ((a as { id: string }).id === "tr-1" ? Promise.reject({ ...refusal(NEWER), transcript: now }) : { replaced: 1, transcript: now }));
    };
    const reading = () => screen.getByRole("radio", { checked: true, name: /^(Original|Roman Urdu|English)$/ }).textContent;
    const choose = (name: string) => press(screen.getByRole("radio", { name }));
    const refused = async () => {
      await openReplace("4,000", "5,000");
      await press(within(dialog()).getByRole("button", { name: "Replace all" }));
      await act(flushAsync);
      expect(within(dialog()).getByRole("alert")).toHaveTextContent(NEWER);
    };
    const close = async () => {
      await press(within(dialog()).getByText("Close"));
      await act(flushAsync);
    };
    const asked = (command: string) => callsOf(command).map((c) => c.id);

    it.each([
      ["Roman Urdu, chosen", "Roman Urdu", "Qeemat 4,000 hai, Ahmd.", "Qeemat 14,000 hai, Aly."],
      ["English, chosen", "English", "It costs 4,000, Ahmd.", "It costs 14,000, Aly."],
      ["Roman Urdu, as the recording opens", null, "Qeemat 4,000 hai, Ahmd.", "Qeemat 14,000 hai, Aly."],
    ])("%s: the words are the new version's at once, and it is read as before", async (_, view, old, now) => {
      readIn("ready", view ? "original" : "roman");
      await open();
      if (view) await choose(view);
      expect(lines()).toEqual([old]);
      await refused();
      expect([reading(), lines()], "behind the window").toEqual([view ?? "Roman Urdu", [now]]);
      await close();
      expect([reading(), lines()], "and once the Library names it").toEqual([view ?? "Roman Urdu", [now]]);
      expect(asked("transcript_views").filter((id) => id === "tr-2"), "read once").toHaveLength(1);
    });

    it("the Library brings it by itself: it is read as before too, also in the words as heard where the recording opens in Roman Urdu", async () => {
      readIn("ready", "roman");
      await open();
      await choose("English");
      await sync();
      expect([reading(), lines()]).toEqual(["English", ["It costs 14,000, Aly."]]);
      cleanup();
      respond("library_list", [ITEM]);
      await open();
      await choose("Original");
      await sync();
      expect([reading(), lines()]).toEqual(["Original", ["The price is 14,000 in all, Aly."]]);
    });

    it("its view is still being made: its own words until then, the page says so, and then the view", async () => {
      vi.useFakeTimers();
      onTestFinished(() => void vi.useRealTimers());
      readIn("making", "roman");
      await open();
      expect(lines()).toEqual(["Qeemat 4,000 hai, Ahmd."]);
      await refused();
      expect(lines()).toEqual(["The price is 14,000 in all, Aly."]);
      expect(screen.getByTestId("converting-line")).toHaveTextContent("Converting to Roman Urdu…");
      await close();
      expect(screen.getByTestId("converting-line")).toHaveTextContent("Converting to Roman Urdu…");
      respond("transcript_views", state("tr-2"));
      await act(async () => { await vi.advanceTimersByTimeAsync(5_000); });
      await act(flushAsync);
      expect([reading(), lines()]).toEqual(["Roman Urdu", ["Qeemat 14,000 hai, Aly."]]);
      expect(screen.queryByTestId("converting-line")).toBeNull();
      expect(asked("transcript_views_make"), "the server makes it by itself").toEqual([]);
    });

    it("nobody has made it there yet: it is asked for once, as by a press", async () => {
      readIn("none");
      await open();
      await choose("Roman Urdu");
      await refused();
      expect(asked("transcript_views_make")).toEqual(["tr-2"]);
      expect(screen.getByTestId("converting-line")).toHaveTextContent("Converting to Roman Urdu…");
      await close();
      expect(asked("transcript_views_make")).toEqual(["tr-2"]);
    });

    it("one that failed there is not made again by itself: the page says so, with Try again", async () => {
      readIn("failed");
      await open();
      await choose("Roman Urdu");
      await refused();
      expect(screen.getByTestId("convert-failed")).toHaveTextContent("Couldn't convert to Roman Urdu");
      expect(asked("transcript_views_make")).toEqual([]);
    });

    it("it has no such view: its own words, and nothing is asked for", async () => {
      readIn("ready", "original", []);
      await open();
      await choose("Roman Urdu");
      await refused();
      expect(lines()).toEqual(["The price is 14,000 in all, Aly."]);
      expect(asked("transcript_views")).not.toContain("tr-2");
      expect(asked("transcript_views_make")).toEqual([]);
    });

    it("the old version's view comes late: it never takes the new one's away", async () => {
      readIn();
      await open();
      let late: () => void = () => undefined;
      respondWith("transcript_views", (a) => ((a as { id: string }).id === "tr-2" ? state("tr-2") : new Promise((yes) => { late = () => yes(state("tr-1")); })));
      await choose("Roman Urdu");
      await sync();
      expect(lines()).toEqual(["Qeemat 14,000 hai, Aly."]);
      late();
      await act(flushAsync);
      expect(lines()).toEqual(["Qeemat 14,000 hai, Aly."]);
    });

    it("a version that is only looked at is shown as heard, and nothing is made for it; the one of now is read as before", async () => {
      readIn();
      const both = [{ ...MOVED, transcript: { ...MOVED.transcript!, alternate_transcript_id: "tr-1", alternate_status: "completed", alternate_language: "en" } }];
      respond("library_list", both);
      respond("library_refresh", both);
      respondWith("transcript_detail", (a) => ((a as { id: string }).id === "tr-2" ? { ...BETTER, views: { status: "ready", available: ["roman", "english"], default: "original", progress: {} } }
        : { ...OLD, kind: "previous", views: { status: "none", available: ["roman", "english"], default: "original", progress: {} } }));
      await open();
      await choose("Roman Urdu");
      await press(screen.getByRole("radio", { name: /^Previous/ }));
      await act(flushAsync);
      expect(lines()).toEqual(["The price is 4,000, Ahmd."]);
      await press(screen.getByRole("radio", { name: "Current" }));
      await act(flushAsync);
      expect([reading(), lines()]).toEqual(["Roman Urdu", ["Qeemat 14,000 hai, Aly."]]);
      expect(asked("transcript_views_make")).toEqual([]);
    });
  });

  describe("what was chosen or offered in the words of the one before goes with them", () => {
    const accept = async () => {
      await press(fix("Ahmd to Ahmad"));
      await press(screen.getByRole("button", { name: "Accept" }));
      await act(flushAsync);
      expect(lines()).toEqual(["The price is 14,000 in all, Aly."]);
    };

    it("selected words, and a menu over them", async () => {
      await open();
      const text = document.querySelector(".el-segment__text")!;
      const range = document.createRange();
      range.selectNodeContents(text);
      window.getSelection()!.removeAllRanges();
      window.getSelection()!.addRange(range);
      fireEvent(document, new Event("selectionchange"));
      await act(async () => { await new Promise((r) => requestAnimationFrame(() => r(undefined))); });
      expect(screen.getByRole("toolbar", { name: "Selected words" })).toBeInTheDocument();
      fireEvent.contextMenu(text, { clientX: 30, clientY: 40 });
      expect(screen.getByRole("menu", { name: "Selected words" })).toBeInTheDocument();
      await sync();
      expect(lines()).toEqual(["The price is 14,000 in all, Aly."]);
      expect(screen.queryByRole("toolbar", { name: "Selected words" })).toBeNull();
      expect(screen.queryByRole("menu", { name: "Selected words" })).toBeNull();
    });

    it("the line of the player's moment, the found places and the unsure words are the new version's", async () => {
      const at = (start: number, text: string, unsure?: string) => ({ channel: 1, speaker: "Me", start_ms: start, end_ms: start + 1_500, text,
        ...(unsure ? { words: text.split(" ").map((w, i) => ({ text: w, start_ms: start + i * 100, end_ms: start + i * 100 + 90, confidence: w === unsure ? 0.2 : 0.99 })) } : {}) });
      respondWith("transcript_detail", (a) => ((a as { id: string }).id === "tr-2"
        ? { ...BETTER, segments: [...BETTER.segments, at(2_000, "A breath."), at(4_000, "Its price is fifteen", "fifteen"), at(11_000, "Last.")] }
        : { ...OLD, segments: [...OLD.segments, at(5_000, "The price is fifty", "fifty"), at(10_000, "Third.")] }));
      await open();
      const audio = document.querySelector("audio")!;
      audio.currentTime = 6;
      fireEvent.timeUpdate(audio);
      fireEvent.keyDown(document.body, { key: "f", metaKey: true });
      fireEvent.change(screen.getByRole("searchbox", { name: "Find in this transcript" }), { target: { value: "price" } });
      const beside = () => ({
        playing: document.querySelector('li.el-segment[aria-current="true"] .el-segment__text')?.textContent?.replace(/Listen again$/, ""),
        found: [...document.querySelectorAll("mark.el-find")].map((m) => m.closest("li")!.querySelector(".el-segment__text")!.textContent?.replace(/Listen again$/, "")),
        unsure: [...document.querySelectorAll(".el-word--unsure")].map((w) => w.textContent),
      });
      expect(beside()).toEqual({ playing: "The price is fifty", found: ["The price is 4,000, Ahmd.", "The price is fifty"], unsure: ["fifty"] });
      await sync();
      expect(beside()).toEqual({ playing: "Its price is fifteen", found: ["The price is 14,000 in all, Aly.", "Its price is fifteen"], unsure: ["fifteen"] });
    });

    it("the offer after a line that was edited", async () => {
      respondWith("transcript_edit", () => ({ ...OLD, learn: [{ from: "Ahmd", to: "Ahmed", client_id: "c1", client_name: "Acme" }] }));
      respond("library_refresh", [ITEM]); // the Library names the new version only later
      await open();
      await press(within(tools()).getByRole("button", { name: "Edit text" }));
      fireEvent.click(screen.getByRole("button", { name: /^Edit line 1:/ }));
      const box = screen.getByRole("textbox", { name: "Edit line" });
      fireEvent.change(box, { target: { value: "The price is 4,000, Ahmed." } });
      act(() => box.blur());
      await act(flushAsync);
      await press(within(tools()).getByRole("button", { name: "Done editing" }));
      expect(document.body).toHaveTextContent(/Always write Ahmd as Ahmed for Acme\?/);
      await accept();
      expect(document.body).not.toHaveTextContent(/Always write/);
    });

    it("the text for WhatsApp is the one on the page when it is sent", async () => {
      const writeText = vi.fn((_: string) => Promise.resolve());
      Object.defineProperty(navigator, "clipboard", { configurable: true, value: { writeText } });
      respond("whatsapp_open", false);
      await open();
      await press(screen.getByRole("button", { name: "Send to WhatsApp…" }));
      await sync();
      await press(within(dialog("Send to WhatsApp")).getByRole("button", { name: "Text only" }));
      await act(flushAsync);
      expect(String(callsOf("whatsapp_open")[0].text)).toContain("The price is 14,000 in all, Aly.");
    });

    it("For AI, with screens, is made of the version on the page, also before the Library names it", async () => {
      respond("library_refresh", [ITEM]);
      respond("export_for_ai", null);
      await open();
      await accept();
      await press(within(screen.getByRole("toolbar", { name: "Share, copy and export" })).getByRole("button", { name: "Export" }));
      await press(screen.getByRole("menuitem", { name: "ZIP (.zip)" }));
      expect(callsOf("export_for_ai")).toEqual([{ id: "tr-2", format: "ai_zip" }]);
    });
  });

  // An engine counts the voices of a recording with one track, and another one can count them the other way round: the server
  // has no name for them in the next version until somebody says who is who. No name of one version may stand in another one.
  describe("the names of its voices", () => {
    const voices = (first: string, second: string): TranscriptDetail["segments"] => [
      { channel: 1, speaker: first, start_ms: 0, end_ms: 4000, text: "The price is 4,000, Ahmd." }, { channel: 1, speaker: second, start_ms: 4000, end_ms: 8000, text: "That is too much." },
      { channel: 2, speaker: "Client", start_ms: 8000, end_ms: 9000, text: "Good." }];
    const who = () => [...document.querySelectorAll(".el-segment__speaker")].map((p) => p.textContent);
    const named = { "Speaker 1": "Ahmed", "Speaker 2": "Sara", Client: "Jane" };
    const unnamed = { Client: "Jane" };
    const better = { ...BETTER, segments: voices("Speaker 2", "Speaker 1"), suggestions: [] };
    /** The server: the version it shows, and the names there. Each answer with the names says which version that is. */
    let server: { final: string; names: Record<string, string> } = { final: "tr-1", names: named };
    /** Another device has improved the recording, and perhaps named its voices. */
    const improved = (names: Record<string, string> = unnamed) => { server = { final: "tr-2", names }; };
    const refused = (message: string) => { improved(); return Promise.reject({ ...refusal(message), transcript: better }); };
    beforeEach(() => {
      server = { final: "tr-1", names: named };
      respondWith("session_detail", () => ({ playback_url: "https://ledger.example.com/a.m4a", speaker_names: server.names, transcript: { final_transcript_id: server.final } }));
      respondWith("transcript_detail", (a) => ((a as { id: string }).id === "tr-2" ? better : { ...OLD, kind: server.final === "tr-1" ? "final" : "previous", segments: voices("Speaker 1", "Speaker 2") }));
      respondWith("transcript_suggestion", () => refused(CLOSED));
      respondWith("transcript_edit", () => refused(NEWER));
      respondWith("speakers_rename", (a) => {
        const { transcriptId, names } = a as { transcriptId: string; names: Record<string, string> };
        if (transcriptId !== "tr-2") return refused(NEWER);
        server.names = Object.fromEntries(Object.entries({ ...server.names, ...names }).filter(([, name]) => name));
        return { speaker_names: server.names };
      });
    });

    it("go with their version when the Library brings another one", async () => {
      await open();
      expect(who()).toEqual(["Ahmed", "Sara", "Jane"]);
      improved();
      await sync();
      expect(who()).toEqual(["Speaker 2", "Speaker 1", "Jane"]);
    });

    it("of the version of now are not put on the earlier one, which is only looked at; the two tracks keep theirs", async () => {
      const kept = { ...ITEM, transcript: { ...ITEM.transcript!, final_transcript_id: "tr-2", alternate_status: "completed", alternate_transcript_id: "tr-1", alternate_language: null } } as LibraryItem;
      respond("library_list", [kept]);
      respond("library_refresh", [kept]);
      improved({ "Speaker 1": "Sara", "Speaker 2": "Ahmed", Client: "Jane" });
      await open();
      expect(who()).toEqual(["Ahmed", "Sara", "Jane"]);
      await press(screen.getByRole("radio", { name: "Previous" }));
      await act(flushAsync);
      expect(who()).toEqual(["Speaker 1", "Speaker 2", "Jane"]);
      // Nor is a voice of it renamed: that would name one of the version of now.
      fireEvent.contextMenu(document.querySelector(".el-segment__speaker")!);
      await act(flushAsync);
      expect(screen.getByRole("menuitem", { name: "Play from here" })).toBeInTheDocument();
      expect(screen.queryByRole("menuitem", { name: /^Rename/ })).toBeNull();
      fireEvent.keyDown(screen.getByRole("menuitem", { name: "Play from here" }), { key: "Escape" });

      await press(screen.getByRole("radio", { name: "Current" }));
      await act(flushAsync);
      expect(who()).toEqual(["Ahmed", "Sara", "Jane"]);
      fireEvent.contextMenu(document.querySelector(".el-segment__speaker")!);
      await act(flushAsync);
      expect(screen.getByRole("menuitem", { name: /^Rename/ })).toBeInTheDocument();
    });

    it("of the version of now are not put on the one that this Library still names, when somebody has named them elsewhere", async () => {
      improved({ "Speaker 1": "Sara", "Speaker 2": "Ahmed", Client: "Jane" });
      await open();
      expect(lines()[0]).toBe("The price is 4,000, Ahmd.");
      expect(who()).toEqual(["Speaker 1", "Speaker 2", "Jane"]);
      fireEvent.contextMenu(document.querySelector(".el-segment__speaker")!);
      await act(flushAsync);
      expect(screen.queryByRole("menuitem", { name: /^Rename/ })).toBeNull();
      fireEvent.keyDown(screen.getByRole("menuitem", { name: "Play from here" }), { key: "Escape" });
      // Once the Library has heard of it, each name stands at its voice.
      await sync();
      expect(who()).toEqual(["Ahmed", "Sara", "Jane"]);
    });

    it("of the version of now are not put into a copy of the one that the Library still names, which is sent to somebody", async () => {
      improved({ "Speaker 1": "Sara", "Speaker 2": "Ahmed", Client: "Jane" });
      const copied = async (item: LibraryItem) => (await recordingCopy(item))!.lines.map((l) => `${l.speaker}: ${l.text}`);
      expect(await copied(ITEM)).toEqual(["Speaker 1: The price is 4,000, Ahmd.", "Speaker 2: That is too much.", "Jane: Good."]);
      expect(await copied(MOVED)).toEqual(["Ahmed: The price is 4,000, Ahmd.", "Sara: That is too much.", "Jane: Good."]);
    });

    it.each(["a suggested fix", "a typed line"])("are not put on the lines that a refusal brings, while the Library doesn't name that version yet: %s", async (what) => {
      respond("library_refresh", [ITEM]);
      await open();
      expect(who()).toEqual(["Ahmed", "Sara", "Jane"]);
      if (what === "a typed line") {
        await press(within(tools()).getByRole("button", { name: "Edit text" }));
        await press(screen.getByRole("button", { name: /^Edit line 2:/ }));
        fireEvent.change(screen.getByRole("textbox", { name: "Edit line" }), { target: { value: "That is too much for us." } });
        act(() => screen.getByRole("textbox", { name: "Edit line" }).blur());
        await act(flushAsync);
      } else {
        await press(fix("Ahmd to Ahmad"));
        await press(screen.getByRole("button", { name: "Accept" }));
        await act(flushAsync);
      }
      expect(who()).toEqual(["Speaker 2", "Speaker 1", "Jane"]);
    });

    it("come with the version that a refusal brings, when somebody has named them there already", async () => {
      respond("library_refresh", [ITEM]);
      respondWith("transcript_suggestion", () => { improved({ "Speaker 2": "Ahmed", Client: "Jane" }); return Promise.reject({ ...refusal(CLOSED), transcript: better }); });
      await open();
      await press(fix("Ahmd to Ahmad"));
      await press(screen.getByRole("button", { name: "Accept" }));
      await act(flushAsync);
      expect(who()).toEqual(["Ahmed", "Speaker 1", "Jane"]);
    });

    // A name is for the voice the person heard: the server is told in which version, and says no when the recording has another one.
    describe("given while the page still shows the version before", () => {
      const speakers = () => dialog("Speakers");
      const name = (voice: string) => within(speakers()).getByRole("textbox", { name: voice });
      const type = (voice: string, text: string) => fireEvent.change(name(voice), { target: { value: text } });
      const save = async () => {
        await press(within(speakers()).getByRole("button", { name: "Save" }));
        await act(flushAsync);
      };
      const sent = () => callsOf("speakers_rename").map((c) => [c.transcriptId, c.names]);

      it("nothing is saved: the page shows the version of now and why, and what was typed stays beside what its voice says there", async () => {
        respond("library_refresh", [ITEM]);
        await open();
        await press(within(tools()).getByRole("button", { name: "Speakers" }));
        expect(speakers()).not.toHaveTextContent("That is too much.");
        type("Speaker 1", "Ahmed Khan");
        await save();

        expect(sent()).toEqual([["tr-1", { "Speaker 1": "Ahmed Khan" }]]);
        // Said aloud too: the keyboard goes on to a field, whose own words a screen reader reads then.
        expect(within(speakers()).getByRole("alert")).toHaveTextContent(NEWER);
        expect(told()).not.toHaveTextContent("Speakers renamed");
        expect(who()).toEqual(["Speaker 2", "Speaker 1", "Jane"]);
        // The field of that name belongs to the other person by now: what the voice says stands under it.
        expect(name("Speaker 1")).toHaveValue("Ahmed Khan");
        expect(name("Speaker 1")).toHaveAccessibleDescription("“That is too much.”");
        expect(name("Speaker 2")).toHaveAccessibleDescription("“The price is 4,000, Ahmd.”");
        // A second Enter must not save what nobody has read yet: the keyboard is in the first field, no longer on Save.
        expect(name("Speaker 2")).toHaveFocus();
        fireEvent.keyDown(name("Speaker 2"), { key: "Enter" });
        await act(flushAsync);
        expect(sent()).toHaveLength(1);

        type("Speaker 1", "");
        type("Speaker 2", "Ahmed Khan");
        await save();
        expect(sent().at(-1)).toEqual(["tr-2", { "Speaker 2": "Ahmed Khan" }]);
        expect(screen.queryByRole("dialog", { name: "Speakers" })).toBeNull();
        expect(told()).toHaveTextContent("Speakers renamed");
        expect(who()).toEqual(["Ahmed Khan", "Speaker 1", "Jane"]);
      });

      it("a voice that the version of now does not have has no field any more: its name is not sent, and stands at no other one", async () => {
        const three = [...voices("Speaker 1", "Speaker 2"), { channel: 1, speaker: "Speaker 3", start_ms: 9000, end_ms: 9500, text: "I agree." }];
        respondWith("transcript_detail", () => ({ ...OLD, segments: three }));
        respond("library_refresh", [ITEM]);
        await open();
        await press(within(tools()).getByRole("button", { name: "Speakers" }));
        type("Speaker 3", "Omar");
        type("Speaker 2", "Sara Khan");
        await save();
        expect(within(speakers()).getAllByRole("textbox").map((f) => (f as HTMLInputElement).value)).toEqual(["Sara Khan", "", "Jane"]);
        expect(speakers()).not.toHaveTextContent("Omar");
        await save();
        expect(sent()).toEqual([["tr-1", { "Speaker 2": "Sara Khan", "Speaker 3": "Omar" }], ["tr-2", { "Speaker 2": "Sara Khan" }]]);
      });

      it("another version that comes while a name is typed waits for the press, and nothing typed is lost", async () => {
        await open();
        await press(within(tools()).getByRole("button", { name: "Speakers" }));
        type("Speaker 1", "Ahmed Khan");
        improved();
        await sync();
        expect(name("Speaker 1")).toHaveValue("Ahmed Khan");
        expect(who(), "the lines it was typed for").toEqual(["Ahmed", "Sara", "Jane"]);
        await save();
        expect(sent()).toEqual([["tr-1", { "Speaker 1": "Ahmed Khan" }]]);
        expect(speakers()).toHaveTextContent(NEWER);
        expect(name("Speaker 1")).toHaveValue("Ahmed Khan");
        expect(who()).toEqual(["Speaker 2", "Speaker 1", "Jane"]);
        await press(within(speakers()).getByRole("button", { name: "Cancel" }));
        await act(flushAsync);
        expect(who()).toEqual(["Speaker 2", "Speaker 1", "Jane"]);
      });

      it("two voices are not made one there either", async () => {
        respond("library_refresh", [ITEM]);
        await open();
        fireEvent.contextMenu(document.querySelector(".el-segment__speaker")!);
        await act(flushAsync);
        fireEvent.click(screen.getByRole("menuitem", { name: /^Merge with/ }));
        await press(screen.getByRole("menuitem", { name: "Sara" }));
        await act(flushAsync);
        expect(sent()).toEqual([["tr-1", { "Speaker 1": "Sara" }]]);
        expect(told()).toHaveTextContent(NEWER);
        expect(who()).toEqual(["Speaker 2", "Speaker 1", "Jane"]);
      });
    });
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
