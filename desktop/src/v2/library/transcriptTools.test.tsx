// The recording page's transcript tools against classic (parity.csv DT-REC-012, 061, 064, 084-092, 114-119, 134, 136):
// Find (Ctrl/Cmd+F, every match, N of M, Enter, Shift+Enter, Esc), editing a line, Find and replace, Speakers,
// History with Restore original, and a project recording's call notes.
import { StrictMode } from "react";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import type { LibraryItem, TranscriptDetail } from "../../lib/ipc";
import { callsOf, emitEvent, fail, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeItem, makeTranscript } from "../../test/fixtures";
import { answerConfirm } from "../../test/confirm";
import { LibraryV2 } from "./LibraryV2";
import { replaceIn } from "./replacePlan";
import { forgetUnsavedLines, sameWords } from "./unsavedLines";
import { canRun, runAction } from "../actions/registry";
import { listenToWindowsMenuKeys } from "../actions/windowsKeys";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const ITEM: LibraryItem = makeItem("s1", {
  title: "Kick-off", duration_ms: 3_730_000, client: { id: "c1", name: "Acme" },
  transcript: { final_status: "completed", final_transcript_id: "tr-1", live_available: false, preview: "Hello" },
});
const LINE_1 = "Hello, this is Sam.";
const tools = () => screen.getByRole("toolbar", { name: "Transcript tools" });
const lines = () => [...document.querySelectorAll(".el-segment__text")].map((p) => p.textContent);

async function open() {
  render(<LibraryV2 openRequest={{ id: "s1", seq: 1 }} />);
  await act(flushAsync);
  await act(flushAsync);
}

describe("transcript tools", () => {
  beforeEach(() => {
    resetTauriMock();
    forgetUnsavedLines();
    respond("library_list", [ITEM]);
    respond("library_refresh", [ITEM]);
    respond("session_detail", { playback_url: "https://ledger.example.com/a.m4a", speaker_names: {} });
    respond("transcript_detail", makeTranscript({ id: "tr-1" }));
    Object.assign(HTMLMediaElement.prototype, { play: vi.fn(() => Promise.resolve()), pause: vi.fn() });
    Element.prototype.scrollIntoView = vi.fn();
  });

  it("Find: Ctrl/Cmd+F opens it, every match marked, N of M, Enter and Shift+Enter step, Esc closes", async () => {
    await open();
    // RTX-01: no "Final transcript" label over a finished transcript; the tools start with Find.
    expect(tools()).toHaveTextContent(/^Find/);
    fireEvent.keyDown(document.body, { key: "f", metaKey: true });
    const find = screen.getByRole("searchbox", { name: "Find in this transcript" });
    expect(find).toHaveFocus();
    fireEvent.change(find, { target: { value: "sam" } });
    expect(document.querySelectorAll("mark.el-find")).toHaveLength(2);
    expect(screen.getByRole("search", { name: "Find in this transcript" })).toHaveTextContent("1 of 2");
    fireEvent.keyDown(find, { key: "Enter" });
    expect(screen.getByRole("search", { name: "Find in this transcript" })).toHaveTextContent("2 of 2");
    expect(document.querySelectorAll("mark.el-find--current")[0].closest("li")).toHaveTextContent("Hi Sam, thanks for calling back.");
    fireEvent.keyDown(find, { key: "Enter", shiftKey: true });
    expect(screen.getByRole("search", { name: "Find in this transcript" })).toHaveTextContent("1 of 2");
    fireEvent.change(find, { target: { value: "zebra" } });
    expect(screen.getByRole("search", { name: "Find in this transcript" })).toHaveTextContent("No matches");
    fireEvent.keyDown(find, { key: "Escape" });
    fireEvent.keyDown(find, { key: "Escape" });
    expect(screen.queryByRole("search", { name: "Find in this transcript" })).toBeNull();
    // The page stays: Esc in Find never closes the recording.
    expect(screen.getByRole("heading", { level: 1, name: "Kick-off" })).toBeInTheDocument();
  });

  it("Find next and previous: the menu bar's (⌘G, ⇧⌘G; F3, Shift+F3 on Windows) step while Find has matches", async () => {
    await open();
    expect(canRun("edit.findNext")).toBe(false);
    fireEvent.keyDown(document.body, { key: "f", metaKey: true });
    const find = screen.getByRole("searchbox", { name: "Find in this transcript" });
    const bar = () => screen.getByRole("search", { name: "Find in this transcript" });
    // Nothing to step through yet.
    expect(canRun("edit.findNext")).toBe(false);
    fireEvent.change(find, { target: { value: "sam" } });
    expect(bar()).toHaveTextContent("1 of 2");
    // A Mac's menu bar pick.
    act(() => void runAction("edit.findNext", { platform: "macos" }));
    expect(bar()).toHaveTextContent("2 of 2");
    act(() => void runAction("edit.findPrevious", { platform: "macos" }));
    expect(bar()).toHaveTextContent("1 of 2");
    // Windows' keys, from the field or anywhere on the page.
    const stop = listenToWindowsMenuKeys(() => "windows", {});
    try {
      fireEvent.keyDown(find, { key: "F3", code: "F3" });
      expect(bar()).toHaveTextContent("2 of 2");
      fireEvent.keyDown(document.body, { key: "F3", code: "F3", shiftKey: true });
      expect(bar()).toHaveTextContent("1 of 2");
      fireEvent.change(find, { target: { value: "zebra" } });
      expect(canRun("edit.findNext")).toBe(false);
      expect(fireEvent.keyDown(find, { key: "F3", code: "F3" })).toBe(true);
      fireEvent.change(find, { target: { value: "sam" } });
      fireEvent.keyDown(find, { key: "Escape" });
      fireEvent.keyDown(find, { key: "Escape" });
      // Closed: the commands go with it.
      expect(canRun("edit.findNext") || canRun("edit.findPrevious")).toBe(false);
    } finally {
      stop();
    }
  });

  it("Edit text: a line is edited in place and saved on Ctrl/Cmd+Enter; Esc puts it back; Done editing", async () => {
    respondWith("transcript_edit", (a) => {
      const { index, text } = a as { index: number; text: string };
      const t = makeTranscript({ id: "tr-1", edited_at: "2026-11-18T10:00:00Z" });
      t.segments = t.segments.map((s, i) => (i === index ? { ...s, text } : s));
      return t;
    });
    await open();
    fireEvent.click(within(tools()).getByRole("button", { name: "Edit text" }));
    fireEvent.click(screen.getByRole("button", { name: "Edit line 1: Hello, this is Sam." }));
    let box = screen.getByRole("textbox", { name: "Edit line" });
    fireEvent.change(box, { target: { value: "Hello, this is Sam from Acme." } });
    fireEvent.keyDown(box, { key: "Enter", metaKey: true });
    await act(flushAsync);
    expect(callsOf("transcript_edit")).toEqual([{ id: "tr-1", index: 0, text: "Hello, this is Sam from Acme.", was: LINE_1 }]);
    expect(lines()[0]).toBe("Hello, this is Sam from Acme.");
    expect(tools().textContent).not.toMatch(/Final transcript/);
    fireEvent.click(screen.getByRole("button", { name: /^Edit line 2:/ }));
    box = screen.getByRole("textbox", { name: "Edit line" });
    fireEvent.change(box, { target: { value: "changed" } });
    fireEvent.keyDown(box, { key: "Escape" });
    expect(callsOf("transcript_edit")).toHaveLength(1);
    fireEvent.click(within(tools()).getByRole("button", { name: "Done editing" }));
    expect(screen.queryByRole("button", { name: /^Edit line/ })).toBeNull();
  });

  it("while a line is edited the page says how it is saved, and Done editing is the button that stands out; Find's arrows point up and down", async () => {
    await open();
    fireEvent.click(within(tools()).getByRole("button", { name: "Edit text" }));
    expect(within(tools()).getByRole("button", { name: "Done editing" }).className).toContain("el-button--primary");
    fireEvent.click(screen.getByRole("button", { name: /^Edit line 1:/ }));
    expect(screen.getByRole("textbox", { name: "Edit line" })).toHaveAccessibleDescription("Click outside the line to save it. Esc puts it back.");
    fireEvent.click(within(tools()).getByRole("button", { name: "Find" }));
    const points = (name: string) => screen.getByRole("button", { name }).querySelector("path")?.getAttribute("d");
    expect(points("Previous match")).toBe("m7 14 5-5 5 5");
    expect(points("Next match")).toBe("m7 10 5 5 5-5");
  });

  it("an emptied line says that it can't be empty and what leaving it does; the old text is back then", async () => {
    await open();
    fireEvent.click(within(tools()).getByRole("button", { name: "Edit text" }));
    fireEvent.click(screen.getByRole("button", { name: /^Edit line 1:/ }));
    const box = screen.getByRole("textbox", { name: "Edit line" });
    fireEvent.change(box, { target: { value: " " } });
    expect(box).toHaveAccessibleDescription("A line can't be empty. Click outside it, or press Esc, and the old text is back.");
    fireEvent.change(box, { target: { value: "Hello" } });
    expect(box).toHaveAccessibleDescription("Click outside the line to save it. Esc puts it back.");
    fireEvent.change(box, { target: { value: "" } });
    fireEvent.blur(box);
    await act(flushAsync);
    expect(callsOf("transcript_edit")).toEqual([]);
    expect(screen.getByRole("button", { name: "Edit line 1: Hello, this is Sam." })).toBeInTheDocument();
  });

  it("an edit's answer after another recording opened is dropped; a line being edited is saved when the page closes", async () => {
    const other = makeItem("s2", { title: "Standup", transcript: { final_status: "completed", final_transcript_id: "tr-2", live_available: false, preview: "Hi" } });
    respond("library_list", [ITEM, other]);
    respond("library_refresh", [ITEM, other]);
    let answer: (v: unknown) => void = () => undefined;
    respondWith("transcript_edit", () => new Promise((done) => { answer = done; }));
    const { rerender } = render(<LibraryV2 openRequest={{ id: "s1", seq: 1 }} />);
    await act(flushAsync);
    await act(flushAsync);
    fireEvent.click(within(tools()).getByRole("button", { name: "Edit text" }));
    fireEvent.click(screen.getByRole("button", { name: "Edit line 1: Hello, this is Sam." }));
    fireEvent.change(screen.getByRole("textbox", { name: "Edit line" }), { target: { value: "Hello, this is Sam from Acme." } });
    // Another recording opens while the line is still open: the edit is saved, not lost.
    respond("transcript_detail", makeTranscript({ id: "tr-2", segments: [{ channel: 1, speaker: "Me", start_ms: 0, end_ms: 1000, text: "Standup words." }] }));
    rerender(<LibraryV2 openRequest={{ id: "s2", seq: 2 }} />);
    await act(flushAsync);
    expect(callsOf("transcript_edit")).toEqual([{ id: "tr-1", index: 0, text: "Hello, this is Sam from Acme.", was: LINE_1 }]);
    // Its answer arrives late: Standup's lines stay on screen.
    const late = makeTranscript({ id: "tr-1" });
    late.segments = late.segments.map((x, i) => (i === 0 ? { ...x, text: "Hello, this is Sam from Acme." } : x));
    await act(async () => answer(late));
    expect(screen.getByRole("heading", { level: 1, name: "Standup" })).toBeInTheDocument();
    expect(lines()).toEqual(["Standup words."]);
  });

  it("a line opened while the last one saves stays open when that save comes back", async () => {
    let answer: (v: unknown) => void = () => undefined;
    respondWith("transcript_edit", () => new Promise((done) => { answer = done; }));
    await open();
    fireEvent.click(within(tools()).getByRole("button", { name: "Edit text" }));
    fireEvent.click(screen.getByRole("button", { name: "Edit line 1: Hello, this is Sam." }));
    const first = screen.getByRole("textbox", { name: "Edit line" });
    fireEvent.change(first, { target: { value: "Hello, Sam here." } });
    fireEvent.keyDown(first, { key: "Enter", ctrlKey: true });
    fireEvent.click(screen.getByRole("button", { name: /^Edit line 2:/ }));
    expect(screen.getByRole("textbox", { name: "Edit line" })).toHaveValue("Hi Sam, thanks for calling back.");
    const t = makeTranscript({ id: "tr-1" });
    t.segments = t.segments.map((x, i) => (i === 0 ? { ...x, text: "Hello, Sam here." } : x));
    await act(async () => answer(t));
    expect(screen.getByRole("textbox", { name: "Edit line" })).toHaveValue("Hi Sam, thanks for calling back.");
  });

  describe("a line that couldn't be saved: nothing typed is lost", () => {
    const NO_NET = "You're offline. Check your internet connection and try again.";
    const typed = "Hello, this is Sam from Acme.";
    const box = () => screen.getByRole("textbox", { name: "Edit line" });
    const saves = (a: unknown) => {
      const { index, text } = a as { index: number; text: string };
      const tr = makeTranscript({ id: "tr-1" });
      return { ...tr, segments: tr.segments.map((s, i) => (i === index ? { ...s, text } : s)) };
    };
    /** Types `text` in line 1 and saves it with the keys, or by leaving the line. */
    const type = (text = typed, leave = false) => {
      if (!screen.queryByRole("button", { name: "Done editing" })) fireEvent.click(within(tools()).getByRole("button", { name: "Edit text" }));
      fireEvent.click(screen.getByRole("button", { name: /^Edit line 1:/ }));
      fireEvent.change(box(), { target: { value: text } });
      if (leave) fireEvent.blur(box());
      else fireEvent.keyDown(box(), { key: "Enter", metaKey: true });
    };
    const lineOne = () => document.querySelectorAll<HTMLElement>("li.el-segment")[0];

    it("the line stays open with the typed words, the reason and the keyboard, and Try again saves it", async () => {
      fail("transcript_edit", NO_NET);
      await open();
      type();
      await act(flushAsync);
      expect(box()).toHaveValue(typed);
      expect(box()).toHaveFocus();
      // Nothing is typed since: a click outside sends nothing, so it isn't promised.
      expect(box()).toHaveAccessibleDescription(`The line wasn't saved: ${NO_NET} Esc puts the old text back.`);
      // The reason stands in the line itself, not only in a message that goes.
      expect(lineOne()).toHaveTextContent(`The line wasn't saved: ${NO_NET}`);
      respondWith("transcript_edit", saves);
      fireEvent.click(within(lineOne()).getByRole("button", { name: "Try again" }));
      await act(flushAsync);
      expect(callsOf("transcript_edit")).toEqual([{ id: "tr-1", index: 0, text: typed, was: LINE_1 }, { id: "tr-1", index: 0, text: typed, was: LINE_1 }]);
      expect(screen.queryByRole("textbox", { name: "Edit line" })).toBeNull();
      expect(lines()[0]).toBe(typed);
      expect(lineOne()).not.toHaveTextContent("wasn't saved");
    });

    it("more can be typed in it, and leaving the line saves that; a second refusal keeps it too", async () => {
      fail("transcript_edit", NO_NET);
      await open();
      type(typed, true);
      await act(flushAsync);
      fireEvent.change(box(), { target: { value: `${typed} Hi.` } });
      expect(box()).toHaveAccessibleDescription(`The line wasn't saved: ${NO_NET} Click outside the line to save it. Esc puts it back.`);
      fireEvent.blur(box());
      await act(flushAsync);
      expect(box()).toHaveValue(`${typed} Hi.`);
      expect(lineOne()).toHaveTextContent(`The line wasn't saved: ${NO_NET}`);
      respondWith("transcript_edit", saves);
      // Left once more without a word typed since: nothing is sent. Try again sends it.
      fireEvent.blur(box());
      await act(flushAsync);
      expect(callsOf("transcript_edit").map((c) => c.text)).toEqual([typed, `${typed} Hi.`]);
      fireEvent.click(within(lineOne()).getByRole("button", { name: "Try again" }));
      await act(flushAsync);
      expect(callsOf("transcript_edit").map((c) => c.text)).toEqual([typed, `${typed} Hi.`, `${typed} Hi.`]);
      expect(lines()[0]).toBe(`${typed} Hi.`);
    });

    it("while it is being saved it says so and is sent only once", async () => {
      let answer: (v: unknown) => void = () => undefined;
      respondWith("transcript_edit", () => new Promise((done) => { answer = done; }));
      await open();
      type();
      await act(flushAsync);
      expect(box()).toHaveValue(typed);
      expect(box()).toHaveAttribute("readonly");
      expect(box()).toHaveAccessibleDescription("Saving…");
      fireEvent.keyDown(box(), { key: "Enter", metaKey: true });
      fireEvent.blur(box());
      expect(callsOf("transcript_edit")).toHaveLength(1);
      await act(async () => answer(saves({ index: 0, text: typed })));
      expect(screen.queryByRole("textbox", { name: "Edit line" })).toBeNull();
      expect(lines()[0]).toBe(typed);
    });

    it("another line being typed meanwhile keeps its words and the keyboard; the refused one is open beside it", async () => {
      let refuse: (why: string) => void = () => undefined;
      respondWith("transcript_edit", () => new Promise((_, no) => { refuse = no; }));
      await open();
      type();
      fireEvent.click(screen.getByRole("button", { name: /^Edit line 2:/ }));
      // On its way: the typed words stand there, never the old ones again.
      expect(lines()[0]).toBe(typed);
      const second = box();
      fireEvent.change(second, { target: { value: "Hi Sam, half a sen" } });
      await act(async () => refuse(NO_NET));
      const open2 = screen.getAllByRole("textbox", { name: "Edit line" });
      expect(open2.map((b) => (b as HTMLTextAreaElement).value)).toEqual([typed, "Hi Sam, half a sen"]);
      expect(open2[1]).toHaveFocus();
      expect(lineOne()).toHaveTextContent(`The line wasn't saved: ${NO_NET}`);
    });

    it("Done editing pressed while it is being saved: the line is open again with its words, and saving it closes it", async () => {
      let refuse: (why: string) => void = () => undefined;
      respondWith("transcript_edit", () => new Promise((_, no) => { refuse = no; }));
      await open();
      type(typed, true);
      fireEvent.click(within(tools()).getByRole("button", { name: "Done editing" }));
      expect(lines()[0]).toBe(typed);
      await act(async () => refuse(NO_NET));
      expect(box()).toHaveValue(typed);
      expect(within(tools()).getByRole("button", { name: "Edit text" })).toBeInTheDocument();
      respondWith("transcript_edit", saves);
      fireEvent.click(within(lineOne()).getByRole("button", { name: "Try again" }));
      await act(flushAsync);
      expect(screen.queryByRole("textbox", { name: "Edit line" })).toBeNull();
      expect(lines()[0]).toBe(typed);
    });

    it("the recording left while its save fails: the message names it, and the words wait in the line", async () => {
      const other = makeItem("s2", { title: "Standup", transcript: { final_status: "completed", final_transcript_id: "tr-2", live_available: false, preview: "Hi" } });
      respond("library_list", [ITEM, other]);
      respond("library_refresh", [ITEM, other]);
      respondWith("transcript_detail", (a) => ((a as { id: string }).id === "tr-2"
        ? makeTranscript({ id: "tr-2", segments: [{ channel: 1, speaker: "Me", start_ms: 0, end_ms: 1000, text: "Standup words." }] }) : makeTranscript({ id: "tr-1" })));
      let refuse: (why: string) => void = () => undefined;
      respondWith("transcript_edit", () => new Promise((_, no) => { refuse = no; }));
      const { rerender } = render(<LibraryV2 openRequest={{ id: "s1", seq: 1 }} />);
      await act(flushAsync);
      type(typed, true);
      rerender(<LibraryV2 openRequest={{ id: "s2", seq: 2 }} />);
      await act(flushAsync);
      await act(async () => refuse(NO_NET));
      expect(document.body).toHaveTextContent(`Your changes to Kick-off weren't saved: ${NO_NET}`);
      expect(lines()).toEqual(["Standup words."]);
      rerender(<LibraryV2 openRequest={{ id: "s1", seq: 3 }} />);
      await act(flushAsync);
      await act(flushAsync);
      expect(box()).toHaveValue(typed);
      expect(lineOne()).toHaveTextContent(`The line wasn't saved: ${NO_NET}`);
      // Opened with its recording, it never takes the keyboard: a key for the player or the list is not typed into it.
      expect(box()).not.toHaveFocus();
      // Left once more without a word typed: it waits on, and nothing is sent that nobody asked for.
      rerender(<LibraryV2 openRequest={{ id: "s2", seq: 4 }} />);
      await act(flushAsync);
      expect(callsOf("transcript_edit")).toHaveLength(1);
      rerender(<LibraryV2 openRequest={{ id: "s1", seq: 5 }} />);
      await act(flushAsync);
      await act(flushAsync);
      expect(box()).toHaveValue(typed);
    });

    it("with the recording still in sight the message is about the line, also where React runs effects twice (a development build)", async () => {
      fail("transcript_edit", NO_NET);
      render(<StrictMode><LibraryV2 openRequest={{ id: "s1", seq: 1 }} /></StrictMode>);
      await act(flushAsync);
      await act(flushAsync);
      type();
      await act(flushAsync);
      expect(lineOne()).toHaveTextContent(`The line wasn't saved: ${NO_NET}`);
      expect(document.body).not.toHaveTextContent("Your changes to Kick-off");
      respondWith("transcript_edit", saves);
      fireEvent.click(within(lineOne()).getByRole("button", { name: "Try again" }));
      await act(flushAsync);
      expect(lines()[0]).toBe(typed);
    });

    it("the reason in sight is enough: no message lies over the next line; scrolled away or covered, the message says it", async () => {
      const under = vi.fn(() => document.querySelector(".el-line-editor__why span[id]"));
      Object.defineProperty(document, "elementFromPoint", { configurable: true, value: under });
      try {
        fail("transcript_edit", NO_NET);
        await open();
        type();
        await act(flushAsync);
        // Said to a screen reader by the line itself, and at every try anew.
        const said = screen.getByRole("alert");
        expect(lineOne()).toContainElement(said);
        expect(said).toHaveTextContent(`The line wasn't saved: ${NO_NET}`);
        expect(document.querySelector(".el-toast")).toBeNull();
        fireEvent.click(within(lineOne()).getByRole("button", { name: "Try again" }));
        expect(screen.queryByRole("alert")).toBeNull();
        await act(flushAsync);
        expect(screen.getByRole("alert")).toHaveTextContent(`The line wasn't saved: ${NO_NET}`);
        expect(screen.getByRole("alert")).not.toBe(said);
        expect(document.querySelector(".el-toast")).toBeNull();
        under.mockReturnValue(document.querySelector(".el-page"));
        fireEvent.click(within(lineOne()).getByRole("button", { name: "Try again" }));
        await act(flushAsync);
        expect(callsOf("transcript_edit")).toHaveLength(3);
        expect(document.querySelector(".el-toast")).toHaveTextContent(`The line wasn't saved: ${NO_NET}`);
      } finally {
        Reflect.deleteProperty(document, "elementFromPoint");
      }
    });

    it("refused with the keyboard in it, the line's reason is scrolled into sight; a line left for another one never scrolls the page", async () => {
      fail("transcript_edit", NO_NET);
      await open();
      const scrolled = vi.fn(function (this: Element) { return this.className; });
      Element.prototype.scrollIntoView = scrolled as unknown as typeof Element.prototype.scrollIntoView;
      type();
      await act(flushAsync);
      expect(scrolled).toHaveBeenCalledTimes(1);
      expect(scrolled.mock.results[0].value).toBe("el-line-editing");
      scrolled.mockClear();
      act(() => box().focus());
      fireEvent.change(box(), { target: { value: `${typed} Hi.` } });
      fireEvent.click(screen.getByRole("button", { name: /^Edit line 2:/ }));
      fireEvent.blur(screen.getAllByRole("textbox", { name: "Edit line" })[0]);
      await act(flushAsync);
      expect(callsOf("transcript_edit").length).toBeGreaterThan(1);
      expect(scrolled).not.toHaveBeenCalled();
    });

    it("the recording left and opened again while the line is being saved: its new words stand there when that ends", async () => {
      let answer: (v: unknown) => void = () => undefined;
      respondWith("transcript_edit", () => new Promise((done) => { answer = done; }));
      await open();
      type(typed, true);
      cleanup();
      // The transcript is read again before the server has the new words.
      await open();
      expect(lines()[0]).toBe(typed);
      await act(async () => answer(saves({ index: 0, text: typed })));
      expect(lines()[0]).toBe(typed);
      expect(screen.queryByRole("textbox", { name: "Edit line" })).toBeNull();
    });

    it("Esc on Try again puts the old text back too, and never leaves the recording", async () => {
      fail("transcript_edit", NO_NET);
      await open();
      type(typed, true);
      await act(flushAsync);
      const again = within(lineOne()).getByRole("button", { name: "Try again" });
      // Tab goes there and leaves the box: nothing is typed since the refusal, so only a press sends it again.
      act(() => { box().focus(); again.focus(); });
      expect(callsOf("transcript_edit")).toHaveLength(1);
      fireEvent.click(again);
      expect(callsOf("transcript_edit")).toHaveLength(2);
      // While it runs Esc does nothing at all.
      fireEvent.keyDown(again, { key: "Escape" });
      expect(box()).toHaveValue(typed);
      await act(flushAsync);
      expect(again).toHaveFocus();
      fireEvent.keyDown(again, { key: "Escape" });
      expect(lines()[0]).toBe("Hello, this is Sam.");
      expect(screen.getByRole("heading", { level: 1, name: "Kick-off" })).toBeInTheDocument();
      expect(callsOf("transcript_edit")).toHaveLength(2);
    });

    it("Esc in it puts the old text back for good and sends nothing", async () => {
      fail("transcript_edit", NO_NET);
      await open();
      type();
      await act(flushAsync);
      fireEvent.keyDown(box(), { key: "Escape" });
      expect(screen.queryByRole("textbox", { name: "Edit line" })).toBeNull();
      expect(lines()[0]).toBe("Hello, this is Sam.");
      expect(callsOf("transcript_edit")).toHaveLength(1);
      cleanup();
      await open();
      expect(screen.queryByRole("textbox", { name: "Edit line" })).toBeNull();
      expect(lines()[0]).toBe("Hello, this is Sam.");
    });

    it("the server had it after all (only its answer was lost): the line isn't open the next time", async () => {
      fail("transcript_edit", "The server took too long to answer.");
      await open();
      type();
      await act(flushAsync);
      cleanup();
      respond("transcript_detail", saves({ index: 0, text: typed }));
      await open();
      expect(screen.queryByRole("textbox", { name: "Edit line" })).toBeNull();
      expect(lines()[0]).toBe(typed);
    });

    it("without a word typed nothing is sent: a click into it and out, Ctrl/Cmd+Enter, another line, Done editing; Try again sends it", async () => {
      fail("transcript_edit", NO_NET);
      await open();
      type(typed, true);
      await act(flushAsync);
      const sent = () => callsOf("transcript_edit").length;
      expect(sent()).toBe(1);
      act(() => box().focus());
      act(() => box().blur());
      expect(sent(), "a click into the line and out of it").toBe(1);
      act(() => box().focus());
      fireEvent.keyDown(box(), { key: "Enter", ctrlKey: true });
      expect(sent(), "the keys that save a line").toBe(1);
      fireEvent.click(screen.getByRole("button", { name: /^Edit line 2:/ }));
      act(() => screen.getAllByRole("textbox", { name: "Edit line" })[0].focus());
      act(() => screen.getAllByRole("textbox", { name: "Edit line" })[0].blur());
      fireEvent.click(within(tools()).getByRole("button", { name: "Done editing" }));
      await act(flushAsync);
      expect(sent(), "another line, and the end of editing").toBe(1);
      expect(box()).toHaveValue(typed);
      expect(lineOne()).toHaveTextContent(`The line wasn't saved: ${NO_NET}`);
      respondWith("transcript_edit", saves);
      fireEvent.click(within(lineOne()).getByRole("button", { name: "Try again" }));
      await act(flushAsync);
      expect(sent()).toBe(2);
      expect(lines()[0]).toBe(typed);
    });

    it.each([["the old text is typed back", "Hello, this is Sam."], ["the line is emptied", "  "]])("%s in it, and the recording left: the words not saved are given up", async (_, value) => {
      fail("transcript_edit", NO_NET);
      await open();
      type(typed, true);
      await act(flushAsync);
      fireEvent.change(box(), { target: { value } });
      cleanup();
      await open();
      expect(screen.queryByRole("textbox", { name: "Edit line" })).toBeNull();
      expect(lines()[0]).toBe("Hello, this is Sam.");
      expect(callsOf("transcript_edit")).toHaveLength(1);
      // The same with a click outside the line, the recording still open.
      type(typed, true);
      await act(flushAsync);
      fireEvent.change(box(), { target: { value } });
      fireEvent.blur(box());
      expect(screen.queryByRole("textbox", { name: "Edit line" })).toBeNull();
      expect(lines()[0]).toBe("Hello, this is Sam.");
      expect(callsOf("transcript_edit")).toHaveLength(2);
    });

    it.each(["The server took too long to answer. Try again in a moment.", "The connection to the server was lost. Try again."])("no answer came (%s): the server may have it, so nothing says that it wasn't saved", async (lost) => {
      fail("transcript_edit", lost);
      await open();
      type(typed, true);
      await act(flushAsync);
      expect(box()).toHaveAccessibleDescription(`The line may not be saved: ${lost} Esc puts the old text back.`);
      expect(document.body).not.toHaveTextContent("wasn't saved");
    });
  });

  describe("the answer to a save got lost, and the person wants the old words back", () => {
    const LOST = "The server took too long to answer. Try again in a moment.";
    const old = "Hello, this is Sam.";
    it.each([
      ["typed back", (box: HTMLElement) => { fireEvent.change(box, { target: { value: old } }); fireEvent.blur(box); }],
      ["Esc", (box: HTMLElement) => void fireEvent.keyDown(box, { key: "Escape" })],
    ])("%s: they are sent too, for the server may have saved the first ones", async (_, back) => {
      // It had: only its answer was lost.
      const t = makeTranscript({ id: "tr-1" });
      let there = t;
      let lost = true;
      respondWith("transcript_edit", (a) => {
        const { index, text, was } = a as { index: number; text: string; was: string };
        const now = there.segments[index].text;
        if (!sameWords(now, was) && !sameWords(now, text)) return Promise.reject({ code: "line_changed", message: "changed", transcript: there });
        there = { ...there, segments: there.segments.map((s, i) => (i === index ? { ...s, text } : s)) };
        return lost ? Promise.reject(LOST) : there;
      });
      await open();
      fireEvent.click(within(tools()).getByRole("button", { name: "Edit text" }));
      fireEvent.click(screen.getByRole("button", { name: /^Edit line 1:/ }));
      const box = () => screen.getByRole("textbox", { name: "Edit line" });
      fireEvent.change(box(), { target: { value: "Hello, this is Farah." } });
      fireEvent.blur(box());
      await act(flushAsync);
      lost = false;
      back(box());
      await act(flushAsync);
      expect(callsOf("transcript_edit").map((c) => [c.text, c.was])).toEqual([["Hello, this is Farah.", old], [old, old]]);
      // So the page shows what the server has, and the person decides.
      expect(lines()[0]).toBe("Hello, this is Farah.");
      const waits = document.querySelector<HTMLElement>(".el-line-waiting")!;
      expect(waits).toHaveTextContent(old);
      fireEvent.click(within(waits).getByRole("button", { name: "Try again" }));
      await act(flushAsync);
      expect(there.segments[0].text).toBe(old);
      expect(lines()[0]).toBe(old);
      expect(document.querySelector(".el-line-waiting")).toBeNull();
    });
  });

  describe("a line that has a newer text than the one that was typed over: never hidden, never overwritten by itself", () => {
    const NO_NET = "You're offline. Check your internet connection and try again.";
    const CHANGED = "This line has a newer text now. What you typed wasn't saved.";
    const mine = "one Sam mine";
    /** The server: its own words, a change made on another device (`first`), and whether it can be reached. */
    let there = makeTranscript({ id: "tr-1" });
    let net = false;
    const first = (text: string) => { there = { ...there, segments: there.segments.map((s, i) => (i === 0 ? { ...s, text } : s)) }; };
    const sent = () => callsOf("transcript_edit").map((c) => c.text);
    const row = () => document.querySelectorAll<HTMLElement>("li.el-segment")[0];
    const waiting = () => within(row()).queryByRole("group", { name: "This line has a newer text now. What you typed wasn't saved:" });
    const press = async (name: string, where: HTMLElement = row()) => {
      fireEvent.click(within(where).getByRole("button", { name }));
      await act(flushAsync);
    };
    /** Opens line 1 for editing (Edit text first, when it isn't on). */
    const edit = () => {
      if (!screen.queryByRole("button", { name: "Done editing" })) fireEvent.click(within(tools()).getByRole("button", { name: "Edit text" }));
      fireEvent.click(screen.getByRole("button", { name: /^Edit line 1:/ }));
      return screen.getByRole("textbox", { name: "Edit line" });
    };
    const type = async (text: string) => {
      const box = edit();
      fireEvent.change(box, { target: { value: text } });
      act(() => box.blur());
      await act(flushAsync);
    };
    const again = async () => {
      cleanup();
      await open();
    };
    const replaceAll = async (find: string, replace: string) => {
      await press("Find and replace", tools());
      const window_ = screen.getByRole("dialog", { name: "Find and replace" });
      fireEvent.change(within(window_).getByRole("textbox", { name: "Find" }), { target: { value: find } });
      fireEvent.change(within(window_).getByRole("textbox", { name: "Replace with" }), { target: { value: replace } });
      await press("Replace all", window_);
    };
    beforeEach(async () => {
      there = makeTranscript({ id: "tr-1" });
      net = false;
      first("one Sam");
      respondWith("transcript_detail", () => there);
      respondWith("transcript_edit", (a) => {
        const { index, text, was } = a as { index: number; text: string; was: string };
        if (!net) return Promise.reject(NO_NET);
        const now = there.segments[index].text;
        if (!sameWords(now, was) && !sameWords(now, text)) return Promise.reject({ code: "line_changed", message: CHANGED, transcript: there });
        // As the server keeps them: spaces and line breaks in a row are one space.
        there = { ...there, segments: there.segments.map((s, i) => (i === index ? { ...s, text: text.replace(/\s+/g, " ").trim() } : s)) };
        return there;
      });
      respondWith("transcript_replace", (a) => {
        const { lines: after, count } = replaceIn(there.segments.map((s) => s.text), a as never);
        there = { ...there, segments: there.segments.map((s, i) => ({ ...s, text: after[i] })) };
        return { replaced: count, transcript: there };
      });
      await open();
    });

    it("refused, left, opened again, Replace all, a click into the line and out: the server keeps the new text", async () => {
      await type(mine);
      await again();
      expect(screen.getByRole("textbox", { name: "Edit line" })).toHaveValue(mine);
      await replaceAll("Sam", "Tom");
      expect(there.segments[0].text).toBe("one Tom");
      // The line shows the server's text like every other line; the words wait under it, with what can be done.
      expect(lines()[0]).toBe("one Tom");
      expect(waiting()).toHaveTextContent(mine);
      expect(waiting()).toHaveTextContent(NO_NET);
      net = true;
      const box = edit();
      expect(box).toHaveValue("one Tom");
      act(() => box.blur());
      await act(flushAsync);
      fireEvent.click(within(tools()).getByRole("button", { name: "Done editing" }));
      await again();
      expect(sent(), "only the first try, before the new text").toEqual([mine]);
      expect(there.segments[0].text).toBe("one Tom");
      expect(waiting()).toHaveTextContent(mine);
    });

    it("changed on another device meanwhile: only Try again puts the words in its place, and a second refusal hides nothing", async () => {
      await type(mine);
      first("one Tom");
      await again();
      expect(lines()[0]).toBe("one Tom");
      expect(waiting()).toHaveTextContent(mine);
      await press("Try again");
      expect(sent()).toEqual([mine, mine]);
      expect(lines()[0]).toBe("one Tom");
      expect(within(waiting()!).getByRole("alert")).toHaveTextContent(NO_NET);
      net = true;
      await press("Try again");
      expect(there.segments[0].text).toBe(mine);
      expect(lines()[0]).toBe(mine);
      expect(waiting()).toBeNull();
    });

    it("changed on another device and this page doesn't know it: the server saves nothing over it, the page shows it, the words wait under it", async () => {
      net = true;
      first("one Tom");
      await type(mine);
      expect(there.segments[0].text).toBe("one Tom");
      expect(lines()[0]).toBe("one Tom");
      expect(waiting()).toHaveTextContent(mine);
      expect(within(waiting()!).queryByRole("alert"), "nothing failed: the box itself says why").toBeNull();
      expect(screen.queryByText("Line saved")).toBeNull();
      // A third change before Try again is found too: what goes with it is the text that stands there now.
      first("one Tim");
      await press("Try again");
      expect(there.segments[0].text).toBe("one Tim");
      expect(lines()[0]).toBe("one Tim");
      expect(waiting()).toHaveTextContent(mine);
      await press("Try again");
      expect(there.segments[0].text).toBe(mine);
      expect(lines()[0]).toBe(mine);
      expect(waiting()).toBeNull();
      expect(callsOf("transcript_edit").map((c) => [c.text, c.was])).toEqual([[mine, "one Sam"], [mine, "one Tom"], [mine, "one Tim"]]);
    });

    it("another device has written the same words: they are saved, nobody is asked", async () => {
      net = true;
      first(mine);
      await type(mine);
      expect(lines()[0]).toBe(mine);
      expect(waiting()).toBeNull();
      expect(screen.queryByRole("textbox", { name: "Edit line" })).toBeNull();
    });

    it("another version of the transcript is there by now: the page shows it, the words wait under its line at the same moment", async () => {
      net = true;
      const was = there.segments[1];
      const improved = makeTranscript({ id: "tr-2", segments: [
        { ...was, speaker: "Me", start_ms: 0, end_ms: was.start_ms - 10, text: "First." },
        { ...was, start_ms: was.start_ms - 5, end_ms: was.start_ms + 5, text: "A breath." },
        { ...was, start_ms: was.start_ms + 5, end_ms: was.end_ms + 400, text: "Hi Samuel, thanks for calling back." },
        { ...was, start_ms: was.end_ms + 400, end_ms: was.end_ms + 900, text: "Last." },
      ] });
      respondWith("transcript_edit", (a) => {
        const { id, index, text } = a as { id: string; index: number; text: string };
        if (id === "tr-1") return Promise.reject({ code: "transcript_replaced", message: "This recording has a newer version.", transcript: improved });
        return { ...improved, segments: improved.segments.map((s, i) => (i === index ? { ...s, text } : s)) };
      });
      fireEvent.click(within(tools()).getByRole("button", { name: "Edit text" }));
      fireEvent.click(screen.getByRole("button", { name: /^Edit line 2:/ }));
      fireEvent.change(screen.getByRole("textbox", { name: "Edit line" }), { target: { value: "Hi Sam, thanks." } });
      act(() => screen.getByRole("textbox", { name: "Edit line" }).blur());
      await act(flushAsync);
      expect(lines()).toEqual(["First.", "A breath.", "Hi Samuel, thanks for calling back.", "Last."]);
      const third = document.querySelectorAll<HTMLElement>("li.el-segment")[2];
      const box = within(third).getByRole("group", { name: "This line has a newer text now. What you typed wasn't saved:" });
      expect(box).toHaveTextContent("Hi Sam, thanks.");
      await press("Try again", third);
      expect(callsOf("transcript_edit").at(-1)).toEqual({ id: "tr-2", index: 2, text: "Hi Sam, thanks.", was: "Hi Samuel, thanks for calling back." });
      expect(lines()[2]).toBe("Hi Sam, thanks.");
      expect(screen.queryByRole("group", { name: /newer text now/ })).toBeNull();
    });

    describe("the page reads another version by itself", () => {
      const was = makeTranscript({ id: "tr-1" }).segments[0];
      /** A better version: one more line before, and the first line's words at their old moment. */
      const better = (text: string) => makeTranscript({ id: "tr-2", segments: [
        { ...was, start_ms: 0, end_ms: 20, text: "Good morning." }, { ...was, start_ms: 30, end_ms: was.end_ms, text }, ...there.segments.slice(1),
      ] });
      /** The Library knows the new version by now, and the page is opened (again). */
      const showBetter = async (version: TranscriptDetail) => {
        const moved = { ...ITEM, transcript: { ...ITEM.transcript!, final_transcript_id: version.id } };
        respond("library_list", [moved]);
        respond("library_refresh", [moved]);
        respondWith("transcript_detail", (a) => ((a as { id: string }).id === version.id ? version : { ...there, kind: "previous" }));
        await again();
      };
      const second = () => document.querySelectorAll<HTMLElement>("li.el-segment")[1];

      it("words that could not be sent wait there under the line at the same moment, with their reason", async () => {
        await type(mine);
        await showBetter(better("one Sam, better"));
        expect(lines().slice(0, 2)).toEqual(["Good morning.", "one Sam, better"]);
        const box = within(second()).getByRole("group", { name: "This line has a newer text now. What you typed wasn't saved:" });
        expect(box).toHaveTextContent(mine);
        expect(box).toHaveTextContent(NO_NET);
        net = true;
        respondWith("transcript_edit", (a) => better((a as { text: string }).text));
        await press("Try again", second());
        expect(callsOf("transcript_edit").at(-1)).toEqual({ id: "tr-2", index: 1, text: mine, was: "one Sam, better" });
        expect(lines()[1]).toBe(mine);
        expect(screen.queryByRole("group", { name: /newer text now/ })).toBeNull();
      });

      it("where that line has the words they were typed over, they stand in it, not saved yet", async () => {
        await type(mine);
        await showBetter(better("one Sam"));
        expect(within(second()).getByRole("textbox", { name: "Edit line" })).toHaveValue(mine);
        expect(second()).toHaveTextContent(`The line wasn't saved: ${NO_NET}`);
      });

      it("words that wait under a newer text go along too, and back again with the version before", async () => {
        net = true;
        first("one Tom");
        await type(mine);
        expect(waiting()).toHaveTextContent(mine);
        // All of it is one long line there, and Try again fails.
        net = false;
        await showBetter(makeTranscript({ id: "tr-2", segments: [{ ...was, end_ms: there.segments[2].end_ms, text: "one Tom, and all the rest" }] }));
        await press("Try again");
        expect(waiting()).toHaveTextContent(NO_NET);
        // "Use this version": the first one is the recording's again, and the words are under the line they were typed in.
        await showBetter(there);
        expect(lines()[0]).toBe("one Tom");
        expect(waiting()).toHaveTextContent(mine);
      });

      it("words on their way when it comes: refused, they wait there too", async () => {
        let refuse: (why: string) => void = () => undefined;
        respondWith("transcript_edit", () => new Promise((_, no) => { refuse = no; }));
        await type(mine);
        await showBetter(better("one Sam, better"));
        expect(screen.queryByRole("group", { name: /newer text now/ }), "nobody knows yet").toBeNull();
        refuse(NO_NET);
        await act(flushAsync);
        expect(within(second()).getByRole("group", { name: /newer text now/ })).toHaveTextContent(mine);
      });

      it("two lines' words that are one line there both show; and words on their way when the version before is back wait in it", async () => {
        first("Yes.");
        there = { ...there, segments: there.segments.map((s, i) => (i === 1 ? { ...s, text: "Yes." } : s)) };
        await again();
        await type("Yes, 5,000.");
        fireEvent.click(screen.getByRole("button", { name: /^Edit line 2:/ }));
        const box = screen.getAllByRole("textbox", { name: "Edit line" }).at(-1)!;
        fireEvent.change(box, { target: { value: "Yes, Friday." } });
        act(() => box.blur());
        await act(flushAsync);
        await showBetter(makeTranscript({ id: "tr-2", segments: [{ ...was, end_ms: there.segments[3].end_ms, text: "Yes." }] }));
        expect(screen.getByRole("textbox", { name: "Edit line" })).toHaveValue("Yes, 5,000.");
        expect(document.querySelector(".el-line-waiting")).toHaveTextContent("Yes, Friday.");
        // On its way, and the first version comes back before the answer.
        let refuse: (why: string) => void = () => undefined;
        respondWith("transcript_edit", () => new Promise((_, no) => { refuse = no; }));
        await press("Discard", document.querySelector<HTMLElement>(".el-line-waiting")!);
        await press("Try again");
        await showBetter(there);
        await showBetter(makeTranscript({ id: "tr-3", segments: there.segments.slice(1) }));
        await showBetter(makeTranscript({ id: "tr-2", segments: [{ ...was, end_ms: there.segments[3].end_ms, text: "Yes." }] }));
        refuse(NO_NET);
        await act(flushAsync);
        expect(screen.getByRole("textbox", { name: "Edit line" })).toHaveValue("Yes, 5,000.");
      });

      it("another version that is only looked at takes nothing along, also when it has the very words; another recording neither", async () => {
        await type(mine);
        await showBetter({ ...better(mine), kind: "alternate" });
        expect(screen.queryByRole("textbox", { name: "Edit line" })).toBeNull();
        await showBetter(there);
        expect(screen.getByRole("textbox", { name: "Edit line" })).toHaveValue(mine);
        cleanup();
        const other = makeItem("s2", { title: "Standup", transcript: { final_status: "completed", final_transcript_id: "tr-9", live_available: false, preview: "Hi" } });
        respond("library_list", [ITEM, other]);
        respond("library_refresh", [ITEM, other]);
        respondWith("transcript_detail", (a) => ((a as { id: string }).id === "tr-9" ? makeTranscript({ id: "tr-9" }) : there));
        render(<LibraryV2 openRequest={{ id: "s2", seq: 1 }} />);
        await act(flushAsync);
        await act(flushAsync);
        expect(screen.getByRole("heading", { level: 1, name: "Standup" })).toBeInTheDocument();
        expect(screen.queryByRole("group", { name: /newer text now/ })).toBeNull();
        await again();
        expect(screen.getByRole("textbox", { name: "Edit line" })).toHaveValue(mine);
      });

      it("while a line has the keyboard it waits: no word goes astray, and nothing is sent to a line nobody chose", async () => {
        net = true;
        const version = better("one Sam, better");
        const moved = { ...ITEM, transcript: { ...ITEM.transcript!, final_transcript_id: "tr-2" } };
        const arrives = async () => {
          respondWith("transcript_detail", (a) => ((a as { id: string }).id === "tr-2" ? version : { ...there, kind: "previous" }));
          respondWith("transcript_edit", () => Promise.reject({ code: "transcript_replaced", message: "x", transcript: version }));
          respond("library_list", [moved]);
          respond("library_refresh", [moved]);
          await emitEvent("library:updated", 1);
          await act(flushAsync);
        };
        const box = edit();
        expect(box).toHaveFocus();
        fireEvent.change(box, { target: { value: "one S" } });
        await arrives();
        expect(screen.getByRole("textbox", { name: "Edit line" })).toBe(box);
        expect(lines()).toHaveLength(there.segments.length);
        fireEvent.change(box, { target: { value: mine } });
        act(() => box.blur());
        await act(flushAsync);
        await act(flushAsync);
        expect(callsOf("transcript_edit").map((c) => [c.id, c.text])).toEqual([["tr-1", mine]]);
        expect(lines().slice(0, 2)).toEqual(["Good morning.", "one Sam, better"]);
        expect(within(second()).getByRole("group", { name: /newer text now/ })).toHaveTextContent(mine);
      });

      it("a line opened and left without a word, or with Esc: the other version comes then", async () => {
        net = true;
        for (const leave of [(box: HTMLElement) => act(() => box.blur()), (box: HTMLElement) => void fireEvent.keyDown(box, { key: "Escape" })]) {
          const box = edit();
          const version = better("one Sam, better");
          const moved = { ...ITEM, transcript: { ...ITEM.transcript!, final_transcript_id: "tr-2" } };
          respondWith("transcript_detail", (a) => ((a as { id: string }).id === "tr-2" ? version : there));
          respond("library_list", [moved]);
          await emitEvent("library:updated", 1);
          await act(flushAsync);
          expect(lines()).toHaveLength(there.segments.length);
          leave(box);
          await act(flushAsync);
          expect(lines()).toHaveLength(version.segments.length);
          expect(callsOf("transcript_edit")).toEqual([]);
          respond("library_list", [ITEM]);
          await again();
        }
      });

      it("a refused line brings it while the next one has the keyboard: that one is not touched, and the window says where the words wait", async () => {
        const version = better("one Sam, better");
        let refuse: () => void = () => undefined;
        respondWith("transcript_edit", () => new Promise((_, no) => { refuse = () => no({ code: "transcript_replaced", message: "x", transcript: version }); }));
        await type(mine);
        fireEvent.click(screen.getByRole("button", { name: /^Edit line 2:/ }));
        const box = screen.getByRole("textbox", { name: "Edit line" });
        fireEvent.change(box, { target: { value: "Hi Sam" } });
        refuse();
        await act(flushAsync);
        expect(screen.getByRole("textbox", { name: "Edit line" })).toBe(box);
        expect(box).toHaveValue("Hi Sam");
        expect(document.body).toHaveTextContent("Your changes to Kick-off weren't saved: What you typed stays in its line until you close this window.");
      });

      it("a refusal brings it: the Library hears of it at once, and the page reads nothing twice", async () => {
        net = true;
        const version = better("one Sam, better");
        respondWith("transcript_edit", () => Promise.reject({ code: "transcript_replaced", message: "x", transcript: version }));
        const moved = { ...ITEM, transcript: { ...ITEM.transcript!, final_transcript_id: "tr-2" } };
        // As the core does: the list is kept, and every page hears of it and reads it.
        respondWith("library_refresh", () => {
          respond("library_list", [moved]);
          void emitEvent("library:updated", 1);
          return [moved];
        });
        const read = () => callsOf("transcript_detail").length;
        const synced = callsOf("library_refresh").length;
        const before = read();
        await type(mine);
        await act(flushAsync);
        await act(flushAsync);
        expect(callsOf("library_refresh").length).toBeGreaterThan(synced);
        expect(read()).toBe(before);
        expect(within(second()).getByRole("group", { name: /newer text now/ })).toHaveTextContent(mine);
        // Left and opened again: the new version, and the words under its line.
        await showBetter(version);
        expect(within(second()).getByRole("group", { name: /newer text now/ })).toHaveTextContent(mine);
      });
    });

    it("another version without a line yet: the words stay open in their line, with the reason", async () => {
      net = true;
      respondWith("transcript_edit", () => Promise.reject({ code: "transcript_replaced", message: "This recording has a newer version of its text now.", transcript: makeTranscript({ id: "tr-2", status: "processing", segments: [] }) }));
      await type(mine);
      expect(screen.getByRole("textbox", { name: "Edit line" })).toHaveValue(mine);
      expect(screen.getByRole("textbox", { name: "Edit line" })).toHaveAccessibleDescription(/This recording has a newer version of its text now\./);
    });

    it("Discard drops them for good; the new text stays", async () => {
      await type(mine);
      first("one Tom");
      await again();
      await press("Discard");
      expect(waiting()).toBeNull();
      expect(lines()[0]).toBe("one Tom");
      await again();
      expect(waiting()).toBeNull();
      expect(sent()).toEqual([mine]);
    });

    it("the text changes while a line is typed in: left, nothing is sent and the words wait under the new text", async () => {
      let answer: () => void = () => undefined;
      respondWith("transcript_edit", () => new Promise((done) => { answer = () => { first("one Tom"); done(there); }; }));
      fireEvent.click(within(tools()).getByRole("button", { name: "Edit text" }));
      fireEvent.click(screen.getByRole("button", { name: /^Edit line 2:/ }));
      fireEvent.change(screen.getByRole("textbox", { name: "Edit line" }), { target: { value: "Hi Sam." } });
      act(() => screen.getByRole("textbox", { name: "Edit line" }).blur());
      const box = edit();
      fireEvent.change(box, { target: { value: mine } });
      // The answer to line 2 brings a line 1 that another device has changed by now.
      await act(async () => answer());
      expect(screen.getByRole("textbox", { name: "Edit line" })).toHaveValue(mine);
      act(() => screen.getByRole("textbox", { name: "Edit line" }).blur());
      await act(flushAsync);
      expect(sent()).toEqual(["Hi Sam."]);
      expect(lines()[0]).toBe("one Tom");
      expect(waiting()).toHaveTextContent(mine);
      expect(within(waiting()!).queryByRole("alert"), "nothing was tried yet").toBeNull();
      // The same when the recording is left instead.
      await press("Discard");
      const more = edit();
      fireEvent.change(more, { target: { value: "one Tom and me" } });
      first("one Tim");
      cleanup();
      await open();
      expect(sent()).toEqual(["Hi Sam.", "one Tom and me"]);
    });

    it("typed in again while older words still wait: both are kept, each with its own Try again", async () => {
      await type(mine);
      first("one Tom");
      await again();
      await type("one Tom too");
      expect(screen.getByRole("textbox", { name: "Edit line" })).toHaveValue("one Tom too");
      expect(waiting()).toHaveTextContent(mine);
      net = true;
      fireEvent.click(within(document.querySelector<HTMLElement>(".el-line-editing")!).getByRole("button", { name: "Try again" }));
      await act(flushAsync);
      expect(lines()[0]).toBe("one Tom too");
      expect(waiting()).toHaveTextContent(mine);
      expect(sent()).toEqual([mine, "one Tom too", "one Tom too"]);
    });

    describe("the line goes back to the text of the older words while others are typed over the newer one", () => {
      const second = "one Tom second";
      const box = () => screen.getByRole("textbox", { name: "Edit line" });
      const reason = () => document.querySelector(".el-line-editing")!.querySelector(".el-line-editor__why");
      beforeEach(async () => {
        await type(mine);
        first("one Tom");
        await again();
        // The answer to line 2 brings line 1 as it was: another device has put it back meanwhile.
        let answer: () => void = () => undefined;
        respondWith("transcript_edit", () => new Promise((done) => { answer = () => { first("one Sam"); done(there); }; }));
        fireEvent.click(within(tools()).getByRole("button", { name: "Edit text" }));
        fireEvent.click(screen.getByRole("button", { name: /^Edit line 2:/ }));
        fireEvent.change(box(), { target: { value: "Hi Sam." } });
        act(() => box().blur());
        fireEvent.change(edit(), { target: { value: second } });
        await act(async () => answer());
        expect(box()).toHaveValue(second);
        expect(reason(), "these words were never sent: they have no reason").toBeNull();
      });

      it("left: both are kept, the older ones with their reason, the new ones without one", async () => {
        act(() => box().blur());
        await act(flushAsync);
        expect(box()).toHaveValue(mine);
        expect(reason()).toHaveTextContent(NO_NET);
        expect(waiting()).toHaveTextContent(second);
        expect(waiting()!.querySelector(".el-line-editor__why")).toBeNull();
        expect(sent()).toEqual([mine, "Hi Sam."]);
      });

      it.each([
        ["Esc", () => { fireEvent.keyDown(box(), { key: "Escape" }); }],
        ["the text they were typed over, typed back", () => { fireEvent.change(box(), { target: { value: "one Tom" } }); act(() => box().blur()); }],
      ])("%s: only the new ones are given up, the older ones stand there again", async (_, giveUp) => {
        giveUp();
        await act(flushAsync);
        expect(box()).toHaveValue(mine);
        expect(reason()).toHaveTextContent(NO_NET);
        expect(waiting()).toBeNull();
        expect(sent()).toEqual([mine, "Hi Sam."]);
      });
    });

    it("Undo brings back the text they were typed over: the line is open with them as before", async () => {
      await type(mine);
      await replaceAll("Sam", "Tom");
      expect(lines()[0]).toBe("one Tom");
      expect(waiting()).toHaveTextContent(mine);
      fireEvent.click(screen.getByRole("button", { name: "Undo" }));
      await act(flushAsync);
      expect(there.segments[0].text).toBe("one Sam");
      expect(waiting()).toBeNull();
      expect(screen.getByRole("textbox", { name: "Edit line" })).toHaveValue(mine);
      expect(sent()).toEqual([mine]);
    });

    it("the words stand there by now, written the server's way: they are forgotten", async () => {
      await type("one  Sam\nmine");
      first(mine);
      await again();
      expect(screen.queryByRole("textbox", { name: "Edit line" })).toBeNull();
      expect(waiting()).toBeNull();
      expect(lines()[0]).toBe(mine);
    });
  });

  it("a press in the line being edited never plays it", async () => {
    await open();
    fireEvent.click(within(tools()).getByRole("button", { name: "Edit text" }));
    fireEvent.click(screen.getByRole("button", { name: /^Edit line 2:/ }));
    fireEvent.click(screen.getByRole("textbox", { name: "Edit line" }));
    fireEvent.click(screen.getByText("Click outside the line to save it. Esc puts it back."));
    expect(HTMLMediaElement.prototype.play).not.toHaveBeenCalled();
  });

    it("while editing Show as is off and a line starts from the words as heard, never a view's", async () => {
    respond("transcript_detail", makeTranscript({ id: "tr-1", views: { available: ["roman"], status: "ready" } }));
    respond("transcript_views", { status: "ready", available: ["roman"], roman: ["Roman line one", null, null, null], english: null, model: null, made_at: null, error: null });
    await open();
    fireEvent.click(screen.getByRole("radio", { name: "Roman Urdu" }));
    await act(flushAsync);
    expect(lines()[0]).toBe("Roman line one");
    fireEvent.click(within(tools()).getByRole("button", { name: "Edit text" }));
    await act(flushAsync);
    expect(screen.queryByRole("radiogroup", { name: "Show as" })).toBeNull();
    expect(screen.getByText("While you edit, you see the words as they were heard.")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Edit line 1: Hello, this is Sam." }));
    expect(screen.getByRole("textbox", { name: "Edit line" })).toHaveValue("Hello, this is Sam.");
  });

  it("after an edit a view read before it is asked for again: the old words never stay under Roman Urdu", async () => {
    const views = (status: string, first: string | null) => ({ status, available: ["roman"], roman: first ? [first, null, null, null] : null, english: null, model: null, made_at: null, error: null });
    respond("transcript_detail", makeTranscript({ id: "tr-1", views: { available: ["roman"], status: "ready" } }));
    respond("transcript_views", views("ready", "Paanch hazaar."));
    await open();
    fireEvent.click(screen.getByRole("radio", { name: "Roman Urdu" }));
    await act(flushAsync);
    expect(lines()[0]).toBe("Paanch hazaar.");
    // Find and replace changes the words while the view is on screen; the server writes the view anew.
    const changed = makeTranscript({ id: "tr-1", edited_at: "2026-11-18T10:00:00Z", views: { available: ["roman"], status: "making" } });
    changed.segments = changed.segments.map((s, i) => (i === 0 ? { ...s, text: "Four thousand." } : s));
    respond("transcript_replace", { replaced: 1, transcript: changed });
    respond("transcript_views", views("making", null));
    fireEvent.click(within(tools()).getByRole("button", { name: "Find and replace" }));
    const dialog = screen.getByRole("dialog", { name: "Find and replace" });
    fireEvent.change(within(dialog).getByRole("textbox", { name: "Find" }), { target: { value: "five" } });
    fireEvent.change(within(dialog).getByRole("textbox", { name: "Replace with" }), { target: { value: "four" } });
    fireEvent.click(within(dialog).getByRole("button", { name: /^Replace/ }));
    await act(flushAsync);
    expect(lines()[0], "the new words, in their own script, until the view is written").toBe("Four thousand.");
    respond("transcript_views", views("ready", "Chaar hazaar."));
    fireEvent.click(screen.getByRole("radio", { name: "Original" }));
    fireEvent.click(screen.getByRole("radio", { name: "Roman Urdu" }));
    await act(flushAsync);
    expect(lines()[0]).toBe("Chaar hazaar.");
  });

  it("a Speakers save that fails says why in the dialog", async () => {
    respondWith("speakers_rename", () => { throw new Error("The server is out of reach"); });
    await open();
    fireEvent.click(within(tools()).getByRole("button", { name: "Speakers" }));
    const dialog = screen.getByRole("dialog", { name: "Speakers" });
    fireEvent.change(within(dialog).getByRole("textbox", { name: "Client" }), { target: { value: "Bilal" } });
    fireEvent.click(within(dialog).getByRole("button", { name: "Save" }));
    await act(flushAsync);
    expect(dialog).toHaveAccessibleDescription(/The names weren't saved: .*out of reach/);
  });

  it("Find and replace with Match case and Whole words; says how many", async () => {
    respond("transcript_replace", { replaced: 2, transcript: makeTranscript({ id: "tr-1" }) });
    await open();
    fireEvent.click(within(tools()).getByRole("button", { name: "Find and replace" }));
    const dialog = screen.getByRole("dialog", { name: "Find and replace" });
    fireEvent.change(within(dialog).getByRole("textbox", { name: "Find" }), { target: { value: "Sam" } });
    fireEvent.change(within(dialog).getByRole("textbox", { name: "Replace with" }), { target: { value: "Samir" } });
    fireEvent.click(within(dialog).getByRole("checkbox", { name: "Match case" }));
    fireEvent.click(within(dialog).getByRole("checkbox", { name: "Whole words" }));
    fireEvent.click(within(dialog).getByRole("button", { name: "Replace all" }));
    await act(flushAsync);
    expect(callsOf("transcript_replace")).toEqual([{ id: "tr-1", find: "Sam", replace: "Samir", matchCase: true, wholeWord: true }]);
    expect(screen.getByRole("status", { name: "Notifications" })).toHaveTextContent("Replaced 2 places");
  });

  describe("Replace all touches every line at once, so nothing is lost by one press", () => {
    /** The server: it changes the words it has, by its own rules (replacePlan.ts is written after them). */
    const server = () => {
      let now = makeTranscript({ id: "tr-1" });
      respondWith("transcript_replace", (args) => {
        const { lines: after, count } = replaceIn(now.segments.map((s) => s.text), args as never);
        now = { ...now, edited_at: "2026-12-30T08:00:00Z", segments: now.segments.map((s, i) => ({ ...s, text: after[i] })) };
        return { replaced: count, transcript: now };
      });
    };
    const window_ = () => screen.getByRole("dialog", { name: "Find and replace" });
    const type = (field: string, value: string) => fireEvent.change(within(window_()).getByRole("textbox", { name: field }), { target: { value } });
    const press = async (name: string) => {
      fireEvent.click(within(window_()).getByRole("button", { name }));
      await act(flushAsync);
    };
    beforeEach(async () => {
      server();
      await open();
      fireEvent.click(within(tools()).getByRole("button", { name: "Find and replace" }));
    });

    it("says how many places it changes before it runs", () => {
      const said = () => within(window_()).getByRole("status").textContent;
      expect(said()).toBe("");
      type("Find", "sam");
      expect(said()).toBe("2 places");
      fireEvent.click(within(window_()).getByRole("checkbox", { name: "Match case" }));
      expect(said()).toBe("No matches");
      type("Find", "Hi Sam");
      expect(said()).toBe("1 place");
    });

    it("an empty second field deletes the words: the button says so, and it asks first", async () => {
      const asked = answerConfirm();
      const before = lines();
      type("Find", "zebra");
      expect(within(window_()).getByRole("button", { name: "Replace all" }), "nothing to delete").toBeDisabled();
      type("Find", "Sam");
      expect(within(window_()).queryByRole("button", { name: "Replace all" })).toBeNull();
      await press("Delete all");
      expect(asked).toHaveBeenCalledWith("Delete “Sam” in 2 places? There is no Undo for this. History can bring back only the original text, without your other corrections.");
      expect(callsOf("transcript_replace"), "the answer was no").toEqual([]);
      expect(lines()).toEqual(before);
      asked.mockReturnValue(true);
      await press("Delete all");
      expect(callsOf("transcript_replace")).toEqual([{ id: "tr-1", find: "Sam", replace: "", matchCase: false, wholeWord: false }]);
    });

    it("lines that are only the word are counted too, and it says that they stay: a line can't be empty", async () => {
      respond("transcript_detail", makeTranscript({ id: "tr-1", segments: ["Okay", "We go", "Okay", "Okay then"].map((text, n) => ({ channel: 1, speaker: "Me", start_ms: n * 1000, end_ms: n * 1000 + 900, text })) }));
      cleanup();
      await open();
      fireEvent.click(within(tools()).getByRole("button", { name: "Find and replace" }));
      const asked = answerConfirm();
      const said = () => within(window_()).getByRole("status").textContent;
      type("Find", "okay");
      expect(said(), "the same number before and after the second field is filled").toBe("3 places");
      type("Replace with", "Fine");
      expect(said()).toBe("3 places");
      type("Replace with", "");
      await press("Delete all");
      expect(asked).toHaveBeenCalledWith("Delete “okay” in 1 place? 2 lines are only these words and stay, because a line can't be empty. There is no Undo for this. History can bring back only the original text, without your other corrections.");
      // The only place is a whole line: it is found, and the window says why nothing is deleted, without asking the server.
      asked.mockClear();
      type("Find", "We go");
      expect(said()).toBe("1 place");
      await press("Delete all");
      expect(within(window_()).getByRole("alert")).toHaveTextContent("A line can't be empty. Type what should stand there instead.");
      expect(asked).not.toHaveBeenCalled();
      expect(callsOf("transcript_replace")).toEqual([]);
    });

    it("the message has Undo, which puts every word back", async () => {
      const asked = answerConfirm();
      const before = lines();
      type("Find", "sam");
      type("Replace with", "Samir");
      await press("Replace all");
      expect(asked, "it can be undone exactly: no question").not.toHaveBeenCalled();
      expect(lines()).not.toEqual(before);
      fireEvent.click(screen.getByRole("button", { name: "Undo" }));
      await act(flushAsync);
      expect(lines()).toEqual(before);
      expect(screen.getByRole("status", { name: "Notifications" })).toHaveTextContent("The words are back as they were");
    });

    it("where the new words stood before too, an Undo could not tell them apart: it asks first", async () => {
      const asked = answerConfirm();
      type("Find", "Hi");
      type("Replace with", "Sam");
      await press("Replace all");
      expect(asked).toHaveBeenCalledWith(expect.stringMatching(/^Replace “Hi” in \d places\? There is no Undo for this\./));
      expect(callsOf("transcript_replace")).toEqual([]);
    });
  });

  it("Speakers: names for each label, and for the project's next recordings", async () => {
    respond("speakers_rename", { speaker_names: { Client: "Bilal" } });
    await open();
    fireEvent.click(within(tools()).getByRole("button", { name: "Speakers" }));
    const dialog = screen.getByRole("dialog", { name: "Speakers" });
    fireEvent.change(within(dialog).getByRole("textbox", { name: "Client" }), { target: { value: "Bilal" } });
    fireEvent.click(within(dialog).getByRole("checkbox", { name: "Use these names for this project's next recordings" }));
    fireEvent.click(within(dialog).getByRole("button", { name: "Save" }));
    await act(flushAsync);
    expect(callsOf("speakers_rename")).toEqual([{ sessionId: "s1", transcriptId: "tr-1", names: { Client: "Bilal" }, rememberForClient: true }]);
    expect(within(screen.getByRole("list", { name: "Transcript" })).getAllByText("Bilal")).toHaveLength(2);
  });

  describe("Speakers never takes away a name it did not show (BW-123)", () => {
    const speakers = () => {
      fireEvent.click(within(tools()).getByRole("button", { name: "Speakers" }));
      return screen.getByRole("dialog", { name: "Speakers" });
    };
    const field = (label: string) => within(screen.getByRole("dialog", { name: "Speakers" })).getByRole("textbox", { name: label });
    const save = () => within(screen.getByRole("dialog", { name: "Speakers" })).getByRole("button", { name: "Save" });

    it("opened before the names are read: no fields and no Save until they are there", async () => {
      let answer: (detail: unknown) => void = () => undefined;
      respondWith("session_detail", () => new Promise((resolve) => { answer = resolve; }));
      respond("speakers_rename", { speaker_names: {} });
      await open();
      const dialog = speakers();
      expect(save()).toBeDisabled();
      fireEvent.click(save());
      expect(callsOf("speakers_rename")).toEqual([]);
      expect(within(dialog).queryByRole("textbox")).toBeNull();
      expect(within(dialog).getByRole("status")).toHaveTextContent("Loading the names");
      answer({ playback_url: null, speaker_names: { Client: "Omar" } });
      await act(flushAsync);
      expect(field("Client")).toHaveValue("Omar");
      // Saved as it is: nothing to send, and the name stays.
      fireEvent.click(save());
      await act(flushAsync);
      expect(callsOf("speakers_rename")).toEqual([]);
      expect(screen.queryByRole("dialog", { name: "Speakers" })).toBeNull();
      expect(within(screen.getByRole("list", { name: "Transcript" })).getAllByText("Omar")).toHaveLength(2);
    });

    it("the names could not be read: it says so, Save waits, and Try again reads them", async () => {
      fail("session_detail", "The server is out of reach");
      respond("speakers_rename", { speaker_names: { Client: "Omar", Me: "Sana" } });
      await open();
      const dialog = speakers();
      expect(within(dialog).getByRole("alert")).toHaveTextContent("Couldn't load the names.");
      expect(within(dialog).queryByRole("textbox")).toBeNull();
      expect(save()).toBeDisabled();
      // Still out of reach: the same again.
      fireEvent.click(within(dialog).getByRole("button", { name: "Try again" }));
      await act(flushAsync);
      expect(within(dialog).getByRole("alert")).toHaveTextContent("Couldn't load the names.");
      expect(save()).toBeDisabled();
      respond("session_detail", { playback_url: null, speaker_names: { Client: "Omar" } });
      fireEvent.click(within(dialog).getByRole("button", { name: "Try again" }));
      await act(flushAsync);
      expect(field("Client")).toHaveValue("Omar");
      fireEvent.change(field("Me"), { target: { value: " Sana " } });
      fireEvent.click(save());
      await act(flushAsync);
      expect(callsOf("speakers_rename")).toEqual([{ sessionId: "s1", transcriptId: "tr-1", names: { Me: "Sana" }, rememberForClient: false }]);
    });

    it("a name somebody else changed meanwhile stays: only the names changed here are sent", async () => {
      respond("session_detail", { playback_url: null, speaker_names: { Client: "Omar", Me: "Sam" } });
      respond("speakers_rename", { speaker_names: { Client: "Omar Khan", Me: "Sana" } });
      await open();
      speakers();
      fireEvent.change(field("Me"), { target: { value: "Sana" } });
      fireEvent.click(save());
      await act(flushAsync);
      expect(callsOf("speakers_rename")).toEqual([{ sessionId: "s1", transcriptId: "tr-1", names: { Me: "Sana" }, rememberForClient: false }]);
      expect(within(screen.getByRole("list", { name: "Transcript" })).getAllByText("Omar Khan")).toHaveLength(2);
    });

    it("a cleared name is sent as an empty one, and only that takes it away", async () => {
      respond("session_detail", { playback_url: null, speaker_names: { Client: "Omar", Me: "Sam" } });
      respond("speakers_rename", { speaker_names: { Me: "Sam" } });
      await open();
      speakers();
      fireEvent.change(field("Client"), { target: { value: "  " } });
      fireEvent.click(save());
      await act(flushAsync);
      expect(callsOf("speakers_rename")).toEqual([{ sessionId: "s1", transcriptId: "tr-1", names: { Client: "" }, rememberForClient: false }]);
    });

    it("kept for the project's next recordings with nothing changed: the names there are", async () => {
      respond("session_detail", { playback_url: null, speaker_names: { Client: "Omar" } });
      respond("speakers_rename", { speaker_names: { Client: "Omar" } });
      await open();
      const dialog = speakers();
      fireEvent.click(within(dialog).getByRole("checkbox", { name: "Use these names for this project's next recordings" }));
      fireEvent.click(save());
      await act(flushAsync);
      expect(callsOf("speakers_rename")).toEqual([{ sessionId: "s1", transcriptId: "tr-1", names: { Client: "Omar" }, rememberForClient: true }]);
    });
  });

  it("History lists the changes; Restore original asks first", async () => {
    respond("transcript_detail", makeTranscript({ id: "tr-1", edited_at: "2026-11-18T10:00:00Z" }));
    respond("transcript_revisions", { data: [{ id: "r1", source: "original", author: null, created_at: "2026-11-17T09:00:00Z" }, { id: "r2", source: "edit", author: "Ayesha", created_at: "2026-11-18T10:00:00Z" }] });
    respond("transcript_restore", makeTranscript({ id: "tr-1" }));
    await open();
    fireEvent.click(within(tools()).getByRole("button", { name: "History" }));
    await act(flushAsync);
    const dialog = screen.getByRole("dialog", { name: "History" });
    expect(within(dialog).getByRole("list", { name: "Changes" })).toHaveTextContent("First version, as it was heard");
    expect(dialog).toHaveTextContent("by Ayesha");
    const asked = answerConfirm();
    asked.mockReturnValue(true);
    fireEvent.click(within(dialog).getByRole("button", { name: "Restore original" }));
    await act(flushAsync);
    expect(asked).toHaveBeenCalledWith("Put the original text back? All corrections in this transcript are removed, also those you made by hand.");
    expect(callsOf("transcript_restore")).toEqual([{ id: "tr-1" }]);
    expect(tools()).toHaveTextContent(/^Find/);
  });

  it("an empty transcript says no speech was detected", async () => {
    respond("transcript_detail", makeTranscript({ id: "tr-1", segments: [] }));
    await open();
    expect(screen.getByRole("region", { name: "The transcript is empty" })).toHaveTextContent("No speech was detected in this recording.");
  });

  it("call notes of a project's recording: write, the language switch, a line plays its moment", async () => {
    respond("session_notes", null);
    respond("session_notes_write", { data: { id: "n1", session_id: "s1", status: "ready", error: null, language: "roman_urdu", created_at: null,
      sections: [{ key: "asked", heading: "Asked for", items: [{ text: "Invoice by Friday", at_ms: 65_000, verify: true }] }] } });
    await open();
    fireEvent.click(screen.getByRole("tab", { name: "Call notes" }));
    await act(flushAsync);
    fireEvent.click(screen.getByRole("radio", { name: "Roman Urdu" }));
    fireEvent.click(screen.getByRole("button", { name: "Write call notes" }));
    await act(flushAsync);
    expect(callsOf("session_notes_write")).toEqual([{ id: "s1", language: "roman_urdu" }]);
    const asked = screen.getByRole("region", { name: "Asked for" });
    expect(asked).toHaveTextContent("Verify");
    fireEvent.click(within(asked).getByRole("button", { name: "Invoice by Friday · Play from 1:05" }));
    expect(screen.getByRole("tab", { name: "Transcript" })).toHaveAttribute("aria-selected", "true");
    expect(screen.getByText(/1:05 \/ 1:02:10/)).toBeInTheDocument();
  });
});
