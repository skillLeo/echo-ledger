import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import ReviewApp from "./ReviewApp";
import { callsOf, emitEvent, fail, flushAsync, listenerCount, resetTauriMock, respond, respondAll, respondWith, setWindowLabel } from "../../test/tauri";
import { makeAfterCallState, makeAskPayload, makeCallDone, makeCallGroup, makeChipItem } from "../../test/fixtures";
import type { AfterCallState } from "../../lib/ipc";
import { readFileSync } from "node:fs";
import { join } from "node:path";
import { resetLanguageForTests } from "../../i18n";
import { KEPT_LANGUAGE_KEY } from "../../i18n/language";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);
vi.mock("@tauri-apps/api/webviewWindow", async () => (await import("../../test/tauri")).windowModule);

class NoopResizeObserver {
  observe() {}
  unobserve() {}
  disconnect() {}
}

async function renderWindow(initial: AfterCallState = makeAfterCallState()) {
  respond("after_call_state", initial);
  const view = render(<ReviewApp />);
  await waitFor(() => expect(callsOf("after_call_state").length).toBeGreaterThan(0));
  await flushAsync();
  return view;
}

// What is shown: the card, a confirmation, the grouped card.
const chip = () => document.querySelector<HTMLElement>("[data-testid=keep-chip]");
const done = () => screen.queryByTestId("call-done");
const askChip = () => screen.queryByTestId("ask-chip");
const button = (name: string | RegExp) => screen.getByRole("button", { name });

function setup() {
  resetTauriMock();
  setWindowLabel("review");
  vi.stubGlobal("ResizeObserver", NoopResizeObserver);
  respondAll({
    overlay_set_hit_regions: undefined, pending_open: undefined, ask_answer: undefined, call_card_answer: undefined, call_undo: undefined,
    call_done_transcribe: undefined, call_always: undefined, call_group_close: undefined, call_rule_offer: undefined, call_undo_hover: undefined,
    call_card_hide: undefined, pill_drag: undefined,
  });
}

describe("the card (Ask me, after the call)", () => {
  beforeEach(setup);
  afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
  });

  it("reads what to show when the window starts: the logo, the name and 0:44 · just now, Delete and Transcribe", async () => {
    await renderWindow(makeAfterCallState({ ask: makeChipItem("p1", { callerName: "Muneeb Quraishi", durationMs: 44_000 }) }));
    const card = chip()!;
    expect(card).toHaveTextContent("Muneeb Quraishi");
    expect(card).toHaveTextContent("0:44 · just now");
    expect(card).toHaveTextContent("Close to keep audio only");
    expect(card.querySelector(".call-card-logo .source-logo"), "WhatsApp's own logo, as in the Library").not.toBeNull();
    // One filled button, Transcribe; Delete is a quiet text button; the × only closes.
    expect(button("Transcribe")).toHaveClass("ctl-btn", "primary");
    expect(button("Delete")).toHaveClass("call-text-btn");
    expect(button("Close")).toBeInTheDocument();
    expect(card.querySelectorAll(".primary")).toHaveLength(1);
    expect(card.textContent).not.toMatch(/\b(Keep|Skip|Discard)\b/);
  });

  it("names the call by its title, else who it was with, else Call, readable in its own direction", async () => {
    await renderWindow(makeAfterCallState({ ask: makeChipItem("p1", { title: null, callerName: null }) }));
    expect(chip()).toHaveTextContent(/^Call/);
    await emitEvent("aftercall:state", makeAfterCallState({ ask: makeChipItem("p2", { title: "عمر کے ساتھ ملاقات", callerName: "Omar" }) }));
    const title = chip()!.querySelector(".call-card-title")!;
    expect(title).toHaveTextContent("عمر کے ساتھ ملاقات");
    expect(title).toHaveAttribute("dir", "auto");
  });

  it("Transcribe and Delete send the card's answer; the core applies it after its Undo time", async () => {
    await renderWindow(makeAfterCallState({ ask: makeChipItem("p1") }));
    fireEvent.click(button("Transcribe"));
    await flushAsync();
    fireEvent.click(button("Delete"));
    await flushAsync();
    expect(callsOf("call_card_answer")).toEqual([{ id: "p1", choice: "transcribe" }, { id: "p1", choice: "delete" }]);
    expect(callsOf("pending_keep")).toEqual([]);
  });

  it.each([
    ["the ×", () => fireEvent.click(button("Close"))],
    ["Esc", () => fireEvent.keyDown(window, { key: "Escape" })],
  ])("%s puts the card away and answers nothing", async (_how, close) => {
    await renderWindow(makeAfterCallState({ ask: makeChipItem("p1") }));
    close();
    await flushAsync();
    expect(callsOf("call_card_hide")).toEqual([{ ids: ["p1"] }]);
    expect(callsOf("call_card_answer")).toEqual([]);
    expect(chip()).toBeNull();
  });

  it("8 s with no choice: the core sends Saved as audio, with Transcribe and Undo", async () => {
    await renderWindow(makeAfterCallState({ ask: makeChipItem("p1") }));
    await emitEvent("aftercall:state", makeAfterCallState({ done: makeCallDone({ id: "p1", kind: "audio" }) }));
    expect(chip()).not.toBeInTheDocument();
    expect(done()).toHaveTextContent("Saved as audio");
    fireEvent.click(button("Transcribe"));
    await flushAsync();
    expect(callsOf("call_done_transcribe")).toEqual([{ id: "p1" }]);
  });

  it("the mouse over a confirmation or the grouped card holds its Undo time, and leaving lets it count on", async () => {
    await renderWindow(makeAfterCallState({ done: makeCallDone({ id: "p1", kind: "delete" }) }));
    fireEvent.pointerEnter(done()!);
    await flushAsync();
    expect(callsOf("call_undo_hover")).toEqual([{ over: true }]);
    fireEvent.pointerLeave(done()!);
    await flushAsync();
    expect(callsOf("call_undo_hover")).toEqual([{ over: true }, { over: false }]);
    await emitEvent("aftercall:state", makeAfterCallState({ group: makeCallGroup([makeCallDone({ id: "g1" }), makeCallDone({ id: "g2" })]) }));
    fireEvent.pointerEnter(screen.getByTestId("call-group"));
    await flushAsync();
    expect(callsOf("call_undo_hover").at(-1)).toEqual({ over: true });
  });

  it("focus inside a confirmation holds its Undo time as the mouse does; moving focus within it keeps the hold", async () => {
    await renderWindow(makeAfterCallState({ done: makeCallDone({ id: "p1", kind: "audio" }) }));
    const undo = button("Undo");
    const transcribe = button("Transcribe");
    fireEvent.focus(transcribe);
    await flushAsync();
    expect(callsOf("call_undo_hover")).toEqual([{ over: true }]);
    // Tab to Undo: still inside, nothing changes.
    fireEvent.blur(transcribe, { relatedTarget: undo });
    fireEvent.focus(undo);
    // The mouse comes and goes while it has focus: still held.
    fireEvent.pointerEnter(done()!);
    fireEvent.pointerLeave(done()!);
    await flushAsync();
    expect(callsOf("call_undo_hover")).toEqual([{ over: true }]);
    // Focus leaves the card: it counts on.
    fireEvent.blur(undo, { relatedTarget: null });
    await flushAsync();
    expect(callsOf("call_undo_hover")).toEqual([{ over: true }, { over: false }]);
  });

  it("the first card ever says where to change it", async () => {
    await renderWindow(makeAfterCallState({ hint: true, ask: makeChipItem("p1") }));
    expect(screen.getByTestId("call-hint")).toHaveTextContent("You can change this in Settings › After each call.");
    await emitEvent("aftercall:state", makeAfterCallState({ ask: makeChipItem("p2") }));
    expect(screen.queryByTestId("call-hint")).not.toBeInTheDocument();
  });

  it("the name opens the recording in the main window with its title field", async () => {
    await renderWindow(makeAfterCallState({ ask: makeChipItem("p1", { callerName: "Omar" }) }));
    fireEvent.click(button(/^Omar, .*Rename or choose a project$/));
    await flushAsync();
    expect(callsOf("pending_open")).toEqual([{ id: "p1", rename: true }]);
  });

  it("draws the 8 s line over the time that is left, from where it is", async () => {
    vi.useFakeTimers({ toFake: ["Date"] });
    vi.setSystemTime(new Date("2026-11-04T10:00:04Z"));
    const item = makeChipItem("p1", { deadlineAt: "2026-11-04T10:00:08Z" });
    const { container } = await renderWindow(makeAfterCallState({ ask: item }));
    const line = container.querySelector<HTMLElement>(".call-card-line > span")!;
    expect(line.style.animationDuration).toBe("4s");
    expect(line.style.getPropertyValue("--from")).toBe("0.5");
  });

  it("held by the core (its menu open), the line stands still where it was, then runs on from there", async () => {
    vi.useFakeTimers({ toFake: ["Date"] });
    vi.setSystemTime(new Date("2026-11-04T10:00:04Z"));
    const item = makeChipItem("p1", { deadlineAt: "2026-11-04T10:00:08Z" });
    const { container } = await renderWindow(makeAfterCallState({ ask: item }));
    const line = () => container.querySelector<HTMLElement>(".call-card-line > span")!;
    const before = line();
    await emitEvent("aftercall:state", makeAfterCallState({ ask: { ...item, deadlineAt: "2026-11-04T10:01:04Z" } }));
    expect(line(), "the same line, not a new one from full").toBe(before);
    expect(line().style.animationDuration).toBe("4s");
    expect(line().style.getPropertyValue("--from")).toBe("0.5");
    expect(line().style.animationPlayState).toBe("paused");
    // Let go 20 s later with its 4 s left: a new line from the same place, running.
    vi.setSystemTime(new Date("2026-11-04T10:00:24Z"));
    await emitEvent("aftercall:state", makeAfterCallState({ ask: { ...item, deadlineAt: "2026-11-04T10:00:28Z" } }));
    expect(line()).not.toBe(before);
    expect(line().style.animationDuration).toBe("4s");
    expect(line().style.getPropertyValue("--from")).toBe("0.5");
    expect(line().style.animationPlayState).toBe("");
  });

  it("keeps the card and says why when an answer fails", async () => {
    fail("call_card_answer", "This recording is no longer waiting.");
    await renderWindow(makeAfterCallState({ ask: makeChipItem("p1") }));
    fireEvent.click(button("Transcribe"));
    expect(await screen.findByRole("alert")).toHaveTextContent("This recording is no longer waiting.");
    expect(chip()).toBeInTheDocument();
  });

  it("removes its event listeners on unmount", async () => {
    const { unmount } = await renderWindow();
    await waitFor(() => expect(listenerCount("aftercall:state")).toBe(1));
    unmount();
    await waitFor(() => expect(listenerCount("aftercall:state")).toBe(0));
    expect(listenerCount("ask:show")).toBe(0);
  });
});

describe("the confirmation (one at a time, Undo for 5 s)", () => {
  beforeEach(setup);
  afterEach(() => vi.unstubAllGlobals());

  it.each([
    ["transcribe", "Transcribing…", false],
    ["audio", "Saved as audio", true],
    ["delete", "Deleted", false],
  ] as const)("after %s it says %s with Undo, and Undo brings the card back", async (kind, words, transcribe) => {
    await renderWindow(makeAfterCallState({ done: makeCallDone({ id: "p1", kind, callerName: "Omar" }) }));
    expect(done()).toHaveTextContent(words);
    expect(done()).toHaveTextContent("Omar");
    expect(screen.queryByRole("button", { name: "Transcribe" }) !== null).toBe(transcribe);
    fireEvent.click(button("Undo"));
    await flushAsync();
    expect(callsOf("call_undo")).toEqual([{ id: "p1" }]);
    await emitEvent("aftercall:state", makeAfterCallState({ ask: makeChipItem("p1") }));
    expect(done()).not.toBeInTheDocument();
    expect(chip()).toBeInTheDocument();
  });

  it("names Transcribe every call after 3 Transcribes, and offers nothing after Deletes (the core sends no offer then)", async () => {
    await renderWindow(makeAfterCallState({ done: makeCallDone({ id: "p1", kind: "transcribe", offerAlways: "always_transcribe" }) }));
    expect(screen.getByTestId("call-always")).toHaveTextContent("Always do this? Transcribe every call");
    await emitEvent("aftercall:state", makeAfterCallState({ done: makeCallDone({ id: "p2", kind: "delete", offerAlways: null }) }));
    expect(screen.queryByTestId("call-always")).not.toBeInTheDocument();
    expect(done()).not.toHaveTextContent(/Don't record|Always/);
  });

  it("says so when Undo comes too late", async () => {
    fail("call_undo", "Too late to undo: it was already done.");
    await renderWindow(makeAfterCallState({ done: makeCallDone({ id: "p1", kind: "delete" }) }));
    fireEvent.click(button("Undo"));
    expect(await screen.findByRole("alert")).toHaveTextContent("Too late to undo: it was already done.");
  });

  it("after 3 same choices offers Always do this? once, naming the setting; Yes sets it", async () => {
    await renderWindow(makeAfterCallState({ done: makeCallDone({ id: "p1", kind: "audio", offerAlways: "always_audio" }) }));
    expect(screen.getByTestId("call-always")).toHaveTextContent("Always do this? Save audio only");
    fireEvent.click(button("Yes"));
    await flushAsync();
    expect(callsOf("call_always")).toEqual([{ id: "p1", value: "always_audio" }]);
  });

  it("offers a rule for the contact or the app once (2.0.0-x): Yes makes it, No turns it down", async () => {
    await renderWindow(makeAfterCallState({ done: makeCallDone({ id: "p1", kind: "transcribe", offerRule: { kind: "contact", name: "Omar", action: "always_transcribe" } }) }));
    expect(screen.getByTestId("call-rule-offer")).toHaveTextContent("Always transcribe calls with Omar?");
    fireEvent.click(button("Yes"));
    await flushAsync();
    await emitEvent("aftercall:state", makeAfterCallState({ done: makeCallDone({ id: "p2", kind: "audio", offerRule: { kind: "source", sourceApp: "zoom", action: "always_audio" } }) }));
    expect(screen.getByTestId("call-rule-offer")).toHaveTextContent("Always save audio only for Zoom calls?");
    fireEvent.click(button("No"));
    await flushAsync();
    expect(callsOf("call_rule_offer")).toEqual([{ id: "p1", yes: true }, { id: "p2", yes: false }]);
    await emitEvent("aftercall:state", makeAfterCallState({ done: makeCallDone({ id: "p3", kind: "audio", offerAlways: "always_audio", offerRule: { kind: "source", sourceApp: "zoom", action: "always_audio" } }) }));
    expect(screen.queryByTestId("call-rule-offer")).not.toBeInTheDocument();
  });

  it("never shows two things at once: the card comes first, then the grouped card, then a confirmation", async () => {
    await renderWindow(makeAfterCallState({ ask: makeChipItem("p1"), group: makeCallGroup([makeCallDone({ id: "g1" }), makeCallDone({ id: "g2" })]), done: makeCallDone() }));
    expect(chip()).toBeInTheDocument();
    expect(done()).not.toBeInTheDocument();
    expect(screen.queryByTestId("call-group")).not.toBeInTheDocument();
  });
});

describe("back-to-back calls", () => {
  beforeEach(setup);
  afterEach(() => vi.unstubAllGlobals());

  it("Undo on the Audio row reopens its card; the Delete row stays on screen under it with its own Undo, never applied", async () => {
    const group = makeCallGroup([makeCallDone({ id: "del", kind: "delete", callerName: "Muneeb" }), makeCallDone({ id: "aud", kind: "audio", callerName: "Omar" })]);
    await renderWindow(makeAfterCallState({ group }));
    fireEvent.click(button("Undo: Omar"));
    await flushAsync();
    expect(callsOf("call_undo")).toEqual([{ id: "aud" }]);
    // The core reopens Omar's card with Muneeb's Delete held under it (its time paused).
    await emitEvent("aftercall:state", makeAfterCallState({ ask: makeChipItem("aud", { callerName: "Omar" }), held: [group.calls[0]] }));
    expect(chip()).toHaveTextContent("Omar");
    const held = screen.getByTestId("call-held");
    expect(held).toHaveTextContent("DeletedMuneeb");
    expect(button("Undo: Muneeb")).toBeInTheDocument();
    expect(callsOf("call_group_close"), "nothing was applied").toEqual([]);
    fireEvent.click(button("Undo: Muneeb"));
    await flushAsync();
    expect(callsOf("call_undo")).toEqual([{ id: "aud" }, { id: "del" }]);
  });

  it("5 calls where the oldest is a Delete: it stays visible with its Undo, the rest fold into +N more", async () => {
    const calls = [makeCallDone({ id: "d1", kind: "delete", callerName: "Oldest" }), ...["a1", "a2", "a3", "a4"].map((id) => makeCallDone({ id, kind: "audio", callerName: id }))];
    await renderWindow(makeAfterCallState({ group: makeCallGroup(calls) }));
    const rows = screen.getAllByTestId("call-group-row").map((r) => r.textContent);
    expect(rows).toEqual(["DeletedOldestUndo", "Saved as audioa3TranscribeUndo", "Saved as audioa4TranscribeUndo"]);
    expect(screen.getByTestId("call-more")).toHaveTextContent("+2 more");
    expect(screen.getByTestId("call-group")).toHaveTextContent("5 calls");
    expect(screen.getByTestId("call-group")).not.toHaveTextContent("saved as audio5");
  });

  it("after Review the Delete rows stay on screen with their Undo (the core applied only the rest)", async () => {
    await renderWindow(makeAfterCallState({ group: makeCallGroup([makeCallDone({ id: "d", kind: "delete", callerName: "Muneeb" }), makeCallDone({ id: "a", kind: "audio" })]) }));
    fireEvent.click(button("Review"));
    await flushAsync();
    expect(callsOf("call_group_close")).toEqual([{ review: true }]);
    await emitEvent("aftercall:state", makeAfterCallState({ group: makeCallGroup([makeCallDone({ id: "d", kind: "delete", callerName: "Muneeb" })]) }));
    expect(screen.getAllByTestId("call-group-row").map((r) => r.textContent)).toEqual(["DeletedMuneebUndo"]);
    expect(button("Undo: Muneeb")).toBeInTheDocument();
  });

  it("a mixed group opens with the deck's headline, never an empty line", async () => {
    await renderWindow(makeAfterCallState({ group: makeCallGroup([makeCallDone({ id: "a", kind: "audio" }), makeCallDone({ id: "t", kind: "transcribe" })]) }));
    expect(screen.getByTestId("call-group").querySelector(".call-group-headline")).toHaveTextContent(/^2 calls$/);
  });

  it("a pill's Stop and delete while another call's card was up: both in one card, each with its Undo", async () => {
    await renderWindow(makeAfterCallState({ group: makeCallGroup([makeCallDone({ id: "a", kind: "audio", callerName: "Omar" }), makeCallDone({ id: "b", kind: "delete", callerName: "Muneeb" })]) }));
    const rows = screen.getAllByTestId("call-group-row");
    expect(rows.map((r) => r.textContent)).toEqual(["Saved as audioOmarTranscribeUndo", "DeletedMuneebUndo"]);
    fireEvent.click(screen.getByRole("button", { name: "Undo: Muneeb" }));
    await flushAsync();
    expect(callsOf("call_undo")).toEqual([{ id: "b" }]);
  });

  it("one grouped card says how many were saved as audio; Review opens the Library, × only hides it", async () => {
    await renderWindow(makeAfterCallState({ group: makeCallGroup(["g1", "g2", "g3"].map((id) => makeCallDone({ id, kind: "audio" }))) }));
    expect(screen.getByTestId("call-group")).toHaveTextContent("3 calls saved as audio");
    expect(document.querySelectorAll("[data-testid=keep-chip], [data-testid=call-group]")).toHaveLength(1);
    fireEvent.click(button("Review"));
    await flushAsync();
    expect(screen.queryByTestId("call-group")).not.toBeInTheDocument();
    await emitEvent("aftercall:state", makeAfterCallState({ group: makeCallGroup(["g1", "g2", "g3", "g4"].map((id) => makeCallDone({ id, kind: "audio" }))) }));
    expect(screen.getByTestId("call-group")).toHaveTextContent("4 calls saved as audio");
    expect(screen.getAllByTestId("call-group-row"), "the newest three; the rest are a Review away").toHaveLength(3);
    fireEvent.click(button("Close"));
    await flushAsync();
    expect(callsOf("call_group_close"), "the × applies nothing").toEqual([{ review: true }]);
    expect(callsOf("call_card_hide")).toEqual([{ ids: ["g1", "g2", "g3", "g4"] }]);
    expect(screen.queryByTestId("call-group")).not.toBeInTheDocument();
  });
});

describe("ask chip, its first look (ca_mic_prompt_v2 off)", () => {
  beforeEach(setup);
  afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
  });

  it("names the site for a browser and offers Record, Ignore, Always ignore this site", async () => {
    await renderWindow();
    await emitEvent("ask:show", makeAskPayload({ name: "chrome.exe", site: "call.example.test" }));
    expect(askChip()).toBeInTheDocument();
    expect(screen.getByTestId("ask-text")).toHaveTextContent("call.example.test is using the microphone");
    expect(button("Record")).toBeInTheDocument();
    expect(button("Ignore")).toBeInTheDocument();
    expect(button("Always ignore this site")).toBeInTheDocument();
  });

  it("names the app as people know it, never its bundle id or file name", async () => {
    await renderWindow();
    await emitEvent("ask:show", makeAskPayload({ name: "Softphone.exe", app: null, browser: false, site: null }));
    expect(screen.getByTestId("ask-text")).toHaveTextContent("Softphone is using the microphone");
    expect(button("Always ignore this app")).toBeInTheDocument();
    await emitEvent("ask:show", makeAskPayload({ id: "ask-2", name: "com.google.Chrome", app: "Google Chrome", site: null, canRule: false }));
    expect(screen.getByTestId("ask-text")).toHaveTextContent("Google Chrome is using the microphone");
    expect(askChip()).not.toHaveTextContent("com.google.Chrome");
    // No rule for the whole browser when its tab's site can't be told.
    expect(screen.queryByRole("button", { name: /Always ignore/ })).toBeNull();
  });

  it.each([
    ["Record", "record"],
    ["Ignore", "ignore"],
    ["Always ignore this site", "always_ignore"],
  ])("%s answers %s and closes the chip", async (name, answer) => {
    await renderWindow();
    await emitEvent("ask:show", makeAskPayload({ id: "ask-7" }));
    fireEvent.click(button(name));
    await waitFor(() => expect(callsOf("ask_answer")).toEqual([{ id: "ask-7", answer }]));
    await flushAsync();
    expect(askChip()).not.toBeInTheDocument();
  });

  it("names the app and offers Always ignore this app for a non-browser", async () => {
    await renderWindow();
    await emitEvent("ask:show", makeAskPayload({ name: "Softphone.exe", app: null, browser: false, site: null }));
    expect(screen.getByTestId("ask-text")).toHaveTextContent("Softphone is using the microphone");
    // The line names the app, so the button shows "Always ignore"; its name and tip keep which one.
    expect(button("Always ignore this app")).toHaveTextContent(/^Always ignore$/);
    expect(button("Always ignore this app")).toHaveAttribute("title", "Always ignore this app");
  });

  it("says An app for a process the system won't name (BA-09)", async () => {
    await renderWindow();
    await emitEvent("ask:show", makeAskPayload({ name: "a protected process", app: null, browser: false, site: null, canRule: false }));
    expect(screen.getByTestId("ask-text")).toHaveTextContent("An app is using the microphone");
    expect(askChip()).not.toHaveTextContent("protected");
  });

  it("a refused Record keeps the chip its whole time again, however late it came", async () => {
    let refuse: (why: string) => void = () => undefined;
    respondWith("ask_answer", () => new Promise((_, reject) => { refuse = reject; }));
    await renderWindow();
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout", "Date"] });
    try {
      const pass = (ms: number) => act(async () => { await vi.advanceTimersByTimeAsync(ms); });
      await emitEvent("ask:show", makeAskPayload());
      await pass(7_000);
      fireEvent.click(button("Record"));
      await pass(5_000);
      expect(askChip()).toBeInTheDocument();
      await act(async () => { refuse("Not recorded: your storage is full. Free up space to record calls again."); await vi.advanceTimersByTimeAsync(0); });
      expect(screen.getByRole("alert")).toHaveTextContent("Not recorded: your storage is full.");
      await pass(7_000);
      expect(askChip()).toBeInTheDocument();
      await pass(1_100);
      expect(askChip()).not.toBeInTheDocument();
    } finally {
      vi.useRealTimers();
    }
  });

  it("keeps the chip and shows the message when the answer fails", async () => {
    // The core is a stand-in here: that it leaves the prompt up until the start was tried, and opens the main window with the
    // same reason, is not proven here but by its own tests (src-tauri: detect/outcome.rs, detect/mod.rs, refusal.rs).
    fail("ask_answer", "Not paired");
    await renderWindow();
    await emitEvent("ask:show", makeAskPayload());
    fireEvent.click(button("Record"));
    expect(await screen.findByRole("alert")).toHaveTextContent("Not paired");
    expect(askChip()).toBeInTheDocument();
  });

  it("goes away on its own ask:hide, not on that of a chip it replaced", async () => {
    await renderWindow();
    await emitEvent("ask:show", makeAskPayload({ id: "ask-first" }));
    await emitEvent("ask:show", makeAskPayload({ id: "ask-second", name: "Softphone.exe", app: null, browser: false, site: null }));
    // The first one's 8 s are over: the second stays for its own.
    await emitEvent("ask:hide", "ask-first");
    expect(screen.getByTestId("ask-text")).toHaveTextContent("Softphone is using the microphone");
    await emitEvent("ask:hide", "ask-second");
    expect(askChip()).not.toBeInTheDocument();
  });

  it("hides itself after the payload's seconds", async () => {
    await renderWindow();
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    await emitEvent("ask:show", makeAskPayload({ seconds: 8 }));
    await act(async () => {
      await vi.advanceTimersByTimeAsync(7_900);
    });
    expect(askChip()).toBeInTheDocument();
    await act(async () => {
      await vi.advanceTimersByTimeAsync(200);
    });
    expect(askChip()).not.toBeInTheDocument();
  });

  it("shows in front of the after-call chip, which comes back when it goes", async () => {
    await renderWindow(makeAfterCallState({ ask: makeChipItem("p1") }));
    await emitEvent("ask:show", makeAskPayload({ id: "ask-front" }));
    expect(askChip()).toBeInTheDocument();
    expect(chip()).not.toBeInTheDocument();
    await emitEvent("ask:hide", "ask-front");
    expect(chip()).toBeInTheDocument();
  });
});

describe("after-call hit regions", () => {
  const rect = (x: number, y: number, w: number, h: number) => ({ left: x, top: y, width: w, height: h, right: x + w, bottom: y + h, x, y, toJSON: () => ({}) }) as DOMRect;

  beforeEach(() => {
    setup();
    vi.stubGlobal("devicePixelRatio", 2);
    vi.spyOn(HTMLElement.prototype, "getBoundingClientRect").mockImplementation(function (this: HTMLElement) {
      return this.hasAttribute("data-hit") ? rect(100, 122, 250, 36) : rect(0, 0, 0, 0);
    });
  });

  afterEach(() => {
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
  });

  const lastRegions = () => {
    const calls = callsOf("overlay_set_hit_regions");
    return calls[calls.length - 1]?.regions;
  };
  const pillRegion = [{ x: (100 - 6) * 2, y: (122 - 6) * 2, w: (250 + 12) * 2, h: (36 + 12) * 2 }];

  it("reports no hit regions when there is nothing to show", async () => {
    await renderWindow();
    await waitFor(() => expect(lastRegions()).toEqual([]));
    expect(screen.queryByRole("button")).not.toBeInTheDocument();
  });

  it("draws the small card's Deleted · Undo at once after Stop and delete, never waiting for the flags read again", async () => {
    // A busy core answers the flags late (or never): the window stood on the screen with nothing in it for seconds.
    // The small card's look is the core's (`compact`), so it draws at once and reports its region, which is what
    // brings the window on (overlay::regions_drawn).
    respondWith("ui_flags", () => new Promise(() => undefined));
    await renderWindow();
    await emitEvent("aftercall:state", makeAfterCallState({ compact: true, done: makeCallDone({ kind: "delete", id: "c1" }) }));
    const card = await screen.findByTestId("after-call-mini-done");
    expect(card).toHaveTextContent("Deleted");
    expect(within(card).getByRole("button", { name: "Undo" })).toBeInTheDocument();
    await waitFor(() => expect(lastRegions()).toEqual(pillRegion));
  });

  it("gives every error line drawn alone a region too, so the window comes on with it", async () => {
    // Nothing in the window is drawn without a region: the core shows the window only while one is reported.
    const source = readFileSync(join(__dirname, "ReviewApp.tsx"), "utf8");
    expect(source).toContain(`return error ? <p className="call-error" role="alert" data-hit>{error}</p> : null;`);
    const stack = readFileSync(join(__dirname, "../../v2/controls/AfterCallStack.tsx"), "utf8");
    expect(stack).toContain(`: error ? <p className="el-field__error" role="alert" data-hit>{error}</p> : null}`);
  });

  it("reports the confirmation while it is shown and nothing after it is gone", async () => {
    await renderWindow();
    await emitEvent("aftercall:state", makeAfterCallState({ done: makeCallDone() }));
    await waitFor(() => expect(lastRegions()).toEqual(pillRegion));
    await emitEvent("aftercall:state", makeAfterCallState());
    await waitFor(() => expect(lastRegions()).toEqual([]));
  });

  it("reports the card while it is shown", async () => {
    await renderWindow();
    await emitEvent("aftercall:state", makeAfterCallState({ ask: makeChipItem("p1") }));
    await waitFor(() => expect(lastRegions()).toEqual(pillRegion));
    await emitEvent("aftercall:state", makeAfterCallState());
    await waitFor(() => expect(lastRegions()).toEqual([]));
  });
});

describe("a call not recorded for full storage (STO-C)", () => {
  beforeEach(() => {
    setup();
    respondAll({ after_call_refused: undefined });
  });
  afterEach(() => vi.unstubAllGlobals());
  const refused = () => ({ reason: "storage_full" as const, sourceApp: "whatsapp", until: new Date(Date.now() + 15_000).toISOString() });

  it("says Not recorded · storage full with Free up space and Not now, with no recording", async () => {
    await renderWindow(makeAfterCallState({ refused: refused() }));
    const card = await screen.findByTestId("call-not-recorded");
    expect(card).toHaveTextContent("Not recorded · storage full");
    expect(card).toHaveAttribute("data-hit");
    fireEvent.click(within(card).getByRole("button", { name: "Free up space" }));
    await waitFor(() => expect(callsOf("after_call_refused")).toEqual([{ freeUp: true }]));
    await waitFor(() => expect(screen.queryByTestId("call-not-recorded")).toBeNull());
  });

  it("Not now, or Esc, closes it", async () => {
    await renderWindow(makeAfterCallState({ refused: refused() }));
    fireEvent.click(within(await screen.findByTestId("call-not-recorded")).getByRole("button", { name: "Not now" }));
    await waitFor(() => expect(callsOf("after_call_refused")).toEqual([{ freeUp: false }]));
    await emitEvent("aftercall:state", makeAfterCallState({ refused: refused() }));
    await screen.findByTestId("call-not-recorded");
    fireEvent.keyDown(window, { key: "Escape" });
    await waitFor(() => expect(callsOf("after_call_refused")).toHaveLength(2));
    expect(callsOf("after_call_refused")[1]).toEqual({ freeUp: false });
  });

  it.each([true, false])("its × is Not now (small card: %s)", async (compact) => {
    await renderWindow(makeAfterCallState({ refused: refused(), compact }));
    fireEvent.click(within(await screen.findByTestId("call-not-recorded")).getByRole("button", { name: "Close" }));
    await waitFor(() => expect(callsOf("after_call_refused")).toEqual([{ freeUp: false }]));
    await waitFor(() => expect(screen.queryByTestId("call-not-recorded")).toBeNull());
  });

  it("the small card says it too", async () => {
    await renderWindow(makeAfterCallState({ refused: refused(), compact: true }));
    const card = await screen.findByTestId("call-not-recorded");
    expect(card).toHaveClass("el-mini");
    expect(card).toHaveTextContent("Not recorded · storage full");
    expect(within(card).getByRole("button", { name: "Free up space" })).toBeInTheDocument();
  });

  it("a call's card comes first", async () => {
    await renderWindow(makeAfterCallState({ refused: refused(), ask: makeChipItem("p1") }));
    expect(chip()).not.toBeNull();
    expect(screen.queryByTestId("call-not-recorded")).toBeNull();
  });
});

describe("the after-call window speaks the main window's language (STO-C)", () => {
  const UR = JSON.parse(readFileSync(join(__dirname, "../../i18n/ur.json"), "utf8")) as Record<string, string>;
  beforeEach(() => {
    setup();
    respondAll({ after_call_refused: undefined });
    resetLanguageForTests(UR);
    localStorage.setItem(KEPT_LANGUAGE_KEY, JSON.stringify({ on: true, account: "ur" }));
  });
  afterEach(() => {
    localStorage.clear();
    resetLanguageForTests();
    vi.unstubAllGlobals();
  });
  const refused = () => ({ reason: "storage_full" as const, sourceApp: "whatsapp", until: new Date(Date.now() + 15_000).toISOString() });

  it("the larger card's Not recorded in Urdu, right to left, its buttons too", async () => {
    await renderWindow(makeAfterCallState({ refused: refused() }));
    const card = await screen.findByTestId("call-not-recorded");
    expect(document.documentElement).toHaveAttribute("dir", "rtl");
    expect(card).toHaveTextContent("ریکارڈ نہیں ہوئی · اسٹوریج بھر گئی");
    expect(card).not.toHaveAttribute("lang", "en");
    expect(within(card).getByRole("button", { name: "جگہ خالی کریں" })).toBeInTheDocument();
    expect(within(card).getByRole("button", { name: "ابھی نہیں" })).toBeInTheDocument();
  });

  it("the classic card, its confirmation and the grouped card in Urdu", async () => {
    await renderWindow(makeAfterCallState({ ask: makeChipItem("p1", { callerName: "Ali", durationMs: 44_000 }) }));
    const card = chip()!;
    expect(document.documentElement).toHaveAttribute("dir", "rtl");
    expect(card).not.toHaveAttribute("lang", "en");
    expect(within(card).getByRole("button", { name: "ٹرانسکرائب کریں" })).toBeInTheDocument();
    expect(within(card).getByRole("button", { name: "حذف کریں" })).toBeInTheDocument();
    expect(card).toHaveTextContent("صرف آڈیو رکھنے کے لیے بند کریں");
    expect(card.querySelector(".call-card-name")!.getAttribute("aria-label")).not.toMatch(/Rename/);
    await emitEvent("aftercall:state", makeAfterCallState({ done: makeCallDone({ id: "p1", kind: "audio" }) }));
    expect(done()).toHaveTextContent("آڈیو محفوظ ہو گئی");
    expect(done()).not.toHaveAttribute("lang", "en");
    await emitEvent("aftercall:state", makeAfterCallState({ group: makeCallGroup([makeCallDone({ id: "a", kind: "audio" }), makeCallDone({ id: "b", kind: "audio" })]) }));
    const group = screen.getByTestId("call-group");
    expect(group).not.toHaveAttribute("lang", "en");
    expect(within(group).getByRole("button", { name: "بند کریں" })).toBeInTheDocument();
    expect(within(group).getByRole("button", { name: "دیکھیں" })).toBeInTheDocument();
  });

  it("stays in the window's language when a card goes: never back to English by itself", async () => {
    await renderWindow(makeAfterCallState({ refused: refused(), compact: true }));
    await screen.findByTestId("call-not-recorded");
    await emitEvent("aftercall:state", makeAfterCallState({ compact: true }));
    await waitFor(() => expect(screen.queryByTestId("call-not-recorded")).toBeNull());
    expect(document.documentElement).toHaveAttribute("dir", "rtl");
  });
});
