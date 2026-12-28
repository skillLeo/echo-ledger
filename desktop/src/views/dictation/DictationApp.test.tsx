import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import DictationApp, { ENDED_MESSAGE_MS, MENU_MS } from "./DictationApp";
import { language, setLanguage } from "../../i18n";
import { KEPT_LANGUAGE_KEY } from "../../i18n/language";
import { callsOf, emitEvent, listenerCount, pushChannelMessage, resetTauriMock, respond } from "../../test/tauri";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);
const playTone = vi.hoisted(() => vi.fn(() => true));
vi.mock("../../lib/sounds", () => ({ playTone }));

async function renderDictation() {
  const view = render(<DictationApp />);
  await waitFor(() => expect(callsOf("subscribe_captions")).toHaveLength(1));
  return view;
}

const root = (container: HTMLElement) => container.querySelector(".overlay-root") as HTMLElement;
const textLine = (container: HTMLElement) => container.querySelector(".dictation-capsule .dictation-words") as HTMLElement;
const capsule = (container: HTMLElement) => container.querySelector(".dictation-capsule") as HTMLElement;
const LISTENING = "Listening · ⇧⌘D to type";
/** A dictation the core started by its shortcut on a Mac. */
const running = { active: true, sounds: false, mode: "toggle", shortcut: "CommandOrControl+Shift+D" };

describe("dictation capsule", () => {
  beforeEach(() => {
    resetTauriMock();
    playTone.mockClear();
    respond("subscribe_captions", undefined);
    document.documentElement.dataset.platform = "macos";
  });
  afterEach(() => {
    delete document.documentElement.dataset.platform;
  });

  it("is hidden until the backend shows it, then says it listens and names the real shortcut that types", async () => {
    const { container } = await renderDictation();
    expect(root(container)).toHaveClass("overlay-hidden");
    await emitEvent("overlay:visibility", true);
    await emitEvent("dictation:state", running);
    expect(root(container)).not.toHaveClass("overlay-hidden");
    expect(capsule(container)).toHaveTextContent(LISTENING);
    expect(capsule(container).querySelector("kbd")).toHaveTextContent("⇧⌘D");
    // Another shortcut set in Settings is the one named.
    await emitEvent("dictation:state", { ...running, shortcut: "Alt+Space" });
    expect(capsule(container)).toHaveTextContent("Listening · ⌥Space to type");
    // None set (started from the Live menu): it only says it listens.
    await emitEvent("dictation:state", { ...running, shortcut: null });
    expect(capsule(container).querySelector(".dictation-hint")).toHaveTextContent(/^Listening$/);
    await emitEvent("overlay:visibility", false);
    expect(root(container)).toHaveClass("overlay-hidden");
  });

  it("is one small capsule: a level meter, one line and the ×, nothing else (no box, no empty bar)", async () => {
    const { container } = await renderDictation();
    await emitEvent("overlay:visibility", true);
    await emitEvent("dictation:state", running);
    expect(container.querySelector(".dictation-card")).toBeNull();
    expect(container.querySelector(".flow-bar")).toBeNull();
    const pill = capsule(container);
    expect([...pill.children].map((c) => c.className.split(" ")[0])).toEqual(["dictation-meter", "dictation-line", "overlay-tools"]);
  });

  it("can be dragged like the pill: a press on its body that moves 4 px asks the core for the drag, a click does not", async () => {
    respond("overlay_drag", null);
    const { container } = await renderDictation();
    await emitEvent("overlay:visibility", true);
    await emitEvent("dictation:state", running);
    const pill = capsule(container);
    // Its body takes clicks (a hit region) so it can be held; the rest of the window lets them through.
    expect(pill).toHaveAttribute("data-hit");
    fireEvent.mouseDown(pill, { button: 0, screenX: 100, screenY: 100 });
    fireEvent.mouseMove(window, { buttons: 1, screenX: 102, screenY: 101 });
    expect(callsOf("overlay_drag")).toHaveLength(0);
    fireEvent.mouseMove(window, { buttons: 1, screenX: 106, screenY: 101 });
    expect(callsOf("overlay_drag")).toHaveLength(1);
    fireEvent.mouseMove(window, { buttons: 1, screenX: 140, screenY: 120 });
    expect(callsOf("overlay_drag")).toHaveLength(1);
    fireEvent.mouseUp(window);
    // A press on the × is the ×'s, never a drag.
    respond("dictation_cancel", null);
    const close = screen.getByRole("button", { name: "Cancel dictation" });
    fireEvent.mouseDown(close, { button: 0, screenX: 10, screenY: 10 });
    fireEvent.mouseMove(window, { buttons: 1, screenX: 40, screenY: 10 });
    expect(callsOf("overlay_drag")).toHaveLength(1);
  });

  it("fades in the last words heard on its one line, newest kept, and keeps how to finish in its tooltip", async () => {
    const { container } = await renderDictation();
    await emitEvent("overlay:visibility", true);
    await emitEvent("dictation:state", running);
    await pushChannelMessage({ kind: "final", channel: 1, speaker: "Me", text: "Please send the signed contract and the invoice to the client before Friday.", startMs: 0, endMs: 900 });
    const words = textLine(container);
    expect(words.textContent!.startsWith("…")).toBe(true);
    expect(words.textContent!.endsWith("before Friday.")).toBe(true);
    expect(words.textContent!.length).toBeLessThanOrEqual(41);
    expect(words).toHaveAttribute("dir", "auto");
    expect(capsule(container)).toHaveAttribute("title", LISTENING);
  });

  it("hides a few seconds after a dictation that could not start, instead of staying on screen (C9)", async () => {
    const { container } = await renderDictation();
    vi.useFakeTimers();
    try {
      await emitEvent("overlay:visibility", true);
      await emitEvent("dictation:state", { active: true, sounds: false, mode: "toggle" });
      await pushChannelMessage({ kind: "status", live: false, recording: false, provider: null, message: "This computer is not signed in to an EchoLedger server yet." });
      await emitEvent("dictation:state", { active: false, sounds: false, mode: "toggle" });
      await act(async () => void vi.advanceTimersByTime(ENDED_MESSAGE_MS - 100));
      expect(root(container)).not.toHaveClass("overlay-hidden");
      respond("dictation_cancel", null);
      await act(async () => void vi.advanceTimersByTime(200));
      expect(root(container)).toHaveClass("overlay-hidden");
      // The core lets the window go too: it never stays on the screen with nothing in it.
      expect(callsOf("dictation_cancel")).toHaveLength(1);

      // The next press shows it again.
      await emitEvent("overlay:visibility", true);
      await act(async () => void vi.advanceTimersByTime(ENDED_MESSAGE_MS * 2));
      expect(root(container)).not.toHaveClass("overlay-hidden");
    } finally {
      vi.useRealTimers();
    }
  });

  it("says the microphone is off and that dictation did not start, not that it is dictating (Phase 1B)", async () => {
    await renderDictation();
    // What the core sends when it refuses: the box opens, the reason, and the state that ends it.
    await emitEvent("overlay:visibility", true);
    await pushChannelMessage({ kind: "clear" });
    await pushChannelMessage({ kind: "status", live: false, recording: false, provider: null, message: "The microphone is off for EchoLedger. Allow it in your computer's privacy settings." });
    await emitEvent("dictation:state", { active: false, sounds: false, mode: "toggle" });
    expect(screen.getByRole("status")).toHaveTextContent(/The microphone is off for EchoLedger/);
    expect(screen.queryByText(/Listening/)).not.toBeInTheDocument();
    expect(screen.queryByRole("meter")).not.toBeInTheDocument(); // nothing is listening, and the reason has the room

    // The next press that does start says how to finish again.
    await emitEvent("overlay:visibility", true);
    await emitEvent("dictation:state", running);
    expect(screen.getByText(/Listening/)).toBeInTheDocument();
    expect(screen.getByRole("meter")).toBeInTheDocument();
  });

  it("shows the in-progress phrase after the final turns", async () => {
    const { container } = await renderDictation();
    await pushChannelMessage({ kind: "partial", channel: 1, speaker: "Me", text: "send the inv" });
    expect(textLine(container).textContent?.trim()).toBe("send the inv");
    await pushChannelMessage({ kind: "final", channel: 1, speaker: "Me", text: "Send the invoice.", startMs: 0, endMs: 900 });
    expect(textLine(container).textContent?.trim()).toBe("Send the invoice.");
    await pushChannelMessage({ kind: "partial", channel: 1, speaker: "Me", text: "by friday" });
    expect(textLine(container).textContent?.trim()).toBe("Send the invoice. by friday");
  });

  it("joins several final turns with single spaces", async () => {
    const { container } = await renderDictation();
    for (const text of ["First.", "Second.", "Third."]) {
      await pushChannelMessage({ kind: "final", channel: 1, speaker: "Me", text, startMs: 0, endMs: 1 });
    }
    expect(textLine(container).textContent?.trim()).toBe("First. Second. Third.");
  });

  it("shows a status message and clears everything on clear", async () => {
    const { container } = await renderDictation();
    await pushChannelMessage({ kind: "status", live: false, recording: true, provider: null, message: "Microphone unavailable." });
    expect(screen.getByRole("status")).toHaveTextContent("Microphone unavailable.");
    await pushChannelMessage({ kind: "final", channel: 1, speaker: "Me", text: "kept until cleared", startMs: 0, endMs: 1 });
    await pushChannelMessage({ kind: "clear" });
    expect(screen.queryByText("Microphone unavailable.")).not.toBeInTheDocument();
    expect(textLine(container)).toBeNull();
  });

  it("says that the words wait for an engine, whole in the tooltip too, and goes back to how to finish", async () => {
    const { container } = await renderDictation();
    await emitEvent("overlay:visibility", true);
    await emitEvent("dictation:state", running);
    const waits = "Your words are kept and typed as soon as there is room.";
    await pushChannelMessage({ kind: "status", live: false, recording: false, provider: null, message: waits });
    expect(screen.getByRole("status")).toHaveTextContent(waits);
    expect(capsule(container)).toHaveAttribute("title", waits);
    await pushChannelMessage({ kind: "status", live: true, recording: false, provider: null, message: null });
    expect(screen.queryByRole("status")).not.toBeInTheDocument();
    expect(capsule(container)).toHaveAttribute("title", LISTENING);
  });

  // FIX-01, decision 8: the dictation box shows in screen shares (the person's own words), so it has no privacy badge.
  it("has no privacy badge: it is shown in screen shares", async () => {
    respond("privacy_status", { badge: "private" });
    await renderDictation();
    await emitEvent("overlay:visibility", true);
    expect(screen.queryByTestId("privacy-badge")).toBeNull();
  });

  // B14: the flow bar, the start / stop sounds and the push-to-talk hint.
  it("shows the microphone level in the flow bar and empties it when dictation stops", async () => {
    await renderDictation();
    const meter = screen.getByRole("meter", { name: "Microphone level" });
    expect(meter).toHaveAttribute("aria-valuenow", "0");
    await emitEvent("dictation:level", 0.2);
    expect(Number(meter.getAttribute("aria-valuenow"))).toBeGreaterThan(0);
    expect((meter.firstElementChild as HTMLElement).style.transform).toMatch(/^scaleY\(0\.[1-9]/);
    await emitEvent("dictation:state", { active: false, sounds: false, mode: "toggle" });
    // The next dictation's bar starts empty.
    await emitEvent("overlay:visibility", true);
    const next = screen.getByRole("meter", { name: "Microphone level" });
    expect(next).toHaveAttribute("aria-valuenow", "0");
    expect([...next.children].map((bar) => (bar as HTMLElement).style.transform)).toEqual(["scaleY(0.2)", "scaleY(0.2)", "scaleY(0.2)"]);
  });

  it("plays the start and stop sounds only when they are on", async () => {
    await renderDictation();
    await emitEvent("dictation:state", { active: true, sounds: true, mode: "toggle" });
    await emitEvent("dictation:state", { active: false, sounds: true, mode: "toggle" });
    expect(playTone.mock.calls).toEqual([["start"], ["stop"]]);
    await emitEvent("dictation:state", { active: true, sounds: false, mode: "toggle" });
    expect(playTone).toHaveBeenCalledTimes(2);
  });

  it("says to let go of the shortcut in hold-to-talk mode", async () => {
    const { container } = await renderDictation();
    await emitEvent("dictation:state", { ...running, mode: "push_to_talk" });
    expect(capsule(container)).toHaveTextContent("Listening · let go to type");
  });

  it("has a × that ends the dictation without typing anything, and Esc over the box does the same (PILL-06)", async () => {
    respond("dictation_cancel", null);
    const { container } = await renderDictation();
    await emitEvent("overlay:visibility", true);
    await emitEvent("dictation:state", running);
    const close = within(capsule(container)).getByRole("button", { name: "Cancel dictation" });
    expect(close).toHaveAttribute("data-hit");
    fireEvent.click(close);
    await waitFor(() => expect(callsOf("dictation_cancel")).toHaveLength(1));
    // The window never takes the keyboard: the core reads Esc while the pointer is over it.
    await emitEvent("window:escape", null);
    await waitFor(() => expect(callsOf("dictation_cancel")).toHaveLength(2));
  });

  it("speaks the main window's language: Urdu, right to left, the × too", async () => {
    localStorage.setItem(KEPT_LANGUAGE_KEY, JSON.stringify({ on: true, account: "ur" }));
    try {
      await renderDictation();
      await waitFor(() => expect(language()).toBe("ur"));
      await emitEvent("overlay:visibility", true);
      await emitEvent("dictation:state", running);
      expect(screen.getByText(/سن رہا ہے · لکھنے کے لیے/)).toBeInTheDocument();
      expect(document.querySelector(".dictation-capsule kbd")).toHaveTextContent("⇧⌘D");
      expect(screen.getByRole("button", { name: "ڈکٹیشن منسوخ کریں" })).toBeInTheDocument();
      expect(screen.getByRole("meter", { name: "مائیکروفون کی سطح" })).toBeInTheDocument();
      expect(document.documentElement).toHaveAttribute("dir", "rtl");
      // The core's line for a dictation that ended, in Urdu too, in its own direction.
      await act(async () => pushChannelMessage({ kind: "status", live: false, recording: false, provider: null, message: "Dictation lost its connection. Try again." }));
      expect(screen.getByRole("status")).toHaveTextContent("ڈکٹیشن کا رابطہ ٹوٹ گیا۔ دوبارہ کوشش کریں۔");
      expect(screen.getByRole("status")).toHaveAttribute("dir", "auto");
      // One the catalogue doesn't have stays as the core said it.
      await act(async () => pushChannelMessage({ kind: "status", live: false, recording: false, provider: null, message: "Audio device error 42" }));
      expect(screen.getByRole("status")).toHaveTextContent("Audio device error 42");
    } finally {
      localStorage.removeItem(KEPT_LANGUAGE_KEY);
      await act(() => setLanguage("en"));
    }
  });

  it("removes its visibility listener on unmount", async () => {
    const { unmount } = await renderDictation();
    await waitFor(() => expect(listenerCount("overlay:visibility")).toBe(1));
    unmount();
    await waitFor(() => expect(listenerCount("overlay:visibility")).toBe(0));
    expect(listenerCount("dictation:level") + listenerCount("dictation:state")).toBe(0);
  });

  describe("when the microphone kept dictation from starting (D-108)", () => {
    const NO_DICTATION = "The microphone is off for EchoLedger. Allow it in your computer's privacy settings.";
    /** What the core sends when the microphone is off: the box opens, the reason, and the state naming the permission. */
    async function refuse() {
      await emitEvent("overlay:visibility", true);
      await pushChannelMessage({ kind: "clear" });
      await pushChannelMessage({ kind: "status", live: false, recording: false, provider: null, message: NO_DICTATION });
      await emitEvent("dictation:state", { active: false, sounds: false, mode: "toggle", permission: "microphone" });
    }
    afterEach(() => {
      vi.useRealTimers();
    });

    it("stays until it is closed, with the button that opens the microphone's settings, focused, and a close", async () => {
      document.documentElement.dataset.platform = "macos";
      respond("open_privacy_settings", null);
      const { container } = await renderDictation();
      vi.useFakeTimers();
      await refuse();
      await act(async () => void vi.advanceTimersByTime(ENDED_MESSAGE_MS * 5));
      expect(root(container)).not.toHaveClass("overlay-hidden");
      const card = capsule(container);
      expect(within(card).getByText("Microphone is off")).toBeInTheDocument();
      // A screen reader hears why, as a status.
      expect(within(card).getByRole("status")).toHaveTextContent(NO_DICTATION);
      const open = within(card).getByRole("button", { name: "Open System Settings" });
      expect(open).toHaveFocus();
      // The window lets clicks through except where it says: the buttons are its hit regions.
      expect(open).toHaveAttribute("data-hit");
      expect(within(card).getByRole("button", { name: "Close" })).toHaveAttribute("data-hit");
      fireEvent.click(open);
      expect(callsOf("open_privacy_settings")).toEqual([{ kind: "microphone" }]);
      expect(root(container)).not.toHaveClass("overlay-hidden");

      respond("dictation_cancel", null);
      fireEvent.click(within(card).getByRole("button", { name: "Close" }));
      expect(root(container)).toHaveClass("overlay-hidden");
      // The core lets the box go too: nothing keeps a place for it beside the pill (PILL-06).
      expect(callsOf("dictation_cancel")).toHaveLength(1);
      // Hidden, nothing in it takes clicks any more.
      expect(callsOf("overlay_set_hit_regions").at(-1)).toEqual({ regions: [], scale: 1 });
    });

    it("Esc closes it", async () => {
      const { container } = await renderDictation();
      await refuse();
      expect(root(container)).not.toHaveClass("overlay-hidden");
      fireEvent.keyDown(window, { key: "Escape" });
      expect(root(container)).toHaveClass("overlay-hidden");
    });

    it("says Windows Settings on Windows (its microphone privacy page)", async () => {
      document.documentElement.dataset.platform = "windows";
      respond("open_privacy_settings", null);
      await renderDictation();
      await refuse();
      fireEvent.click(screen.getByRole("button", { name: "Open Windows Settings" }));
      expect(callsOf("open_privacy_settings")).toEqual([{ kind: "microphone" }]);
    });

    it("the next press that fails for another reason hides after a few seconds as before, with no settings button or close", async () => {
      delete document.documentElement.dataset.platform;
      const { container } = await renderDictation();
      await refuse();
      expect(screen.getByRole("button", { name: "Open settings" })).toBeInTheDocument();
      vi.useFakeTimers();
      await emitEvent("overlay:visibility", true);
      await emitEvent("dictation:state", { active: true, sounds: false, mode: "toggle", permission: null });
      await pushChannelMessage({ kind: "status", live: false, recording: false, provider: null, message: "This computer is not signed in to an EchoLedger server yet." });
      await emitEvent("dictation:state", { active: false, sounds: false, mode: "toggle", permission: null });
      expect(screen.queryByRole("button", { name: "Open settings" })).not.toBeInTheDocument();
      expect(screen.queryByRole("button", { name: "Close" })).not.toBeInTheDocument();
      expect(container.querySelector("button[data-hit]")).toBeNull();
      await act(async () => void vi.advanceTimersByTime(ENDED_MESSAGE_MS - 100));
      expect(root(container)).not.toHaveClass("overlay-hidden");
      respond("dictation_cancel", null);
      await act(async () => void vi.advanceTimersByTime(200));
      expect(root(container)).toHaveClass("overlay-hidden");
    });

    it("a dictation that starts has no settings button, and only its × takes clicks", async () => {
      const { container } = await renderDictation();
      await refuse();
      await emitEvent("overlay:visibility", true);
      await emitEvent("dictation:state", { ...running, permission: null });
      expect(screen.getByText(/Listening/)).toBeInTheDocument();
      // PILL-06: every floating window closes with its × (and Esc over it); its other region is the capsule held to drag.
      expect(screen.getAllByRole("button").map((b) => b.getAttribute("aria-label"))).toEqual(["Cancel dictation"]);
      expect([...container.querySelectorAll("[data-hit]")].map((e) => e.getAttribute("aria-label") ?? e.className.split(" ")[0])).toEqual(["dictation-capsule", "Cancel dictation"]);
    });
  });
  it("offers Reset position on a right-click, which puts the capsule back beside the pill", async () => {
    respond("overlay_reset_place", null);
    const { container } = await renderDictation();
    await emitEvent("overlay:visibility", true);
    await emitEvent("dictation:state", running);
    expect(screen.queryByRole("menu")).toBeNull();
    fireEvent.contextMenu(capsule(container));
    const menu = screen.getByRole("menu", { name: "Dictation" });
    // In the line's place, inside the capsule, so the window takes the click.
    expect(capsule(container)).toContainElement(menu);
    expect(capsule(container).querySelector(".dictation-hint")).toBeNull();
    fireEvent.click(within(menu).getByRole("menuitem", { name: "Reset position" }));
    await waitFor(() => expect(callsOf("overlay_reset_place")).toHaveLength(1));
    expect(screen.queryByRole("menu")).toBeNull();
    expect(capsule(container)).toHaveTextContent(LISTENING);
    expect(callsOf("dictation_cancel")).toHaveLength(0);
  });

  it("gives the live words back: the menu closes by itself after a few seconds, or when a new phrase is heard", async () => {
    const { container } = await renderDictation();
    await emitEvent("overlay:visibility", true);
    await emitEvent("dictation:state", running);
    vi.useFakeTimers();
    try {
      fireEvent.contextMenu(capsule(container));
      expect(screen.getByRole("menu")).toBeInTheDocument();
      act(() => vi.advanceTimersByTime(MENU_MS - 100));
      expect(screen.getByRole("menu")).toBeInTheDocument();
      act(() => vi.advanceTimersByTime(200));
      expect(screen.queryByRole("menu")).toBeNull();
      // Open again: a new phrase closes it at once, and the words show.
      fireEvent.contextMenu(capsule(container));
      await act(async () => pushChannelMessage({ kind: "partial", text: "still talking" }));
      expect(screen.getByRole("menu")).toBeInTheDocument();
      await act(async () => pushChannelMessage({ kind: "final", text: "Send it today." }));
      expect(screen.queryByRole("menu")).toBeNull();
      expect(textLine(container)).toHaveTextContent("Send it today.");
    } finally {
      vi.useRealTimers();
    }
  });

  it("keeps the menu while the pointer is over it, then gives it the full few seconds again once it leaves", async () => {
    const { container } = await renderDictation();
    await emitEvent("overlay:visibility", true);
    await emitEvent("dictation:state", running);
    vi.useFakeTimers();
    try {
      fireEvent.contextMenu(capsule(container));
      const menu = screen.getByRole("menu");
      act(() => vi.advanceTimersByTime(MENU_MS - 500));
      fireEvent.pointerEnter(menu);
      act(() => vi.advanceTimersByTime(MENU_MS * 3));
      expect(screen.getByRole("menu")).toBeInTheDocument();
      fireEvent.pointerLeave(menu);
      act(() => vi.advanceTimersByTime(MENU_MS - 100));
      expect(screen.getByRole("menu")).toBeInTheDocument();
      act(() => vi.advanceTimersByTime(200));
      expect(screen.queryByRole("menu")).toBeNull();
    } finally {
      vi.useRealTimers();
    }
  });

  it("keeps the menu while the core says the pointer is over the capsule (a Mac's window never hears the mouse)", async () => {
    const { container } = await renderDictation();
    await emitEvent("overlay:visibility", true);
    await emitEvent("dictation:state", running);
    vi.useFakeTimers();
    try {
      fireEvent.contextMenu(capsule(container));
      await act(async () => emitEvent("dictation:pointer", true));
      act(() => vi.advanceTimersByTime(MENU_MS * 3));
      expect(screen.getByRole("menu")).toBeInTheDocument();
      await act(async () => emitEvent("dictation:pointer", false));
      act(() => vi.advanceTimersByTime(MENU_MS + 100));
      expect(screen.queryByRole("menu")).toBeNull();
    } finally {
      vi.useRealTimers();
    }
  });

  it("holds the menu while either the core or the window says the pointer is over it, and lets go only when neither does", async () => {
    const { container } = await renderDictation();
    await emitEvent("overlay:visibility", true);
    await emitEvent("dictation:state", running);
    vi.useFakeTimers();
    try {
      fireEvent.contextMenu(capsule(container));
      const menu = screen.getByRole("menu");
      // The window hears the pointer come in; the core's late look says it is not over the capsule: still held.
      fireEvent.pointerEnter(menu);
      await act(async () => emitEvent("dictation:pointer", false));
      act(() => vi.advanceTimersByTime(MENU_MS * 3));
      expect(screen.getByRole("menu")).toBeInTheDocument();
      // The core says it is over the capsule; the window hears it leave the menu: still held.
      await act(async () => emitEvent("dictation:pointer", true));
      fireEvent.pointerLeave(menu);
      act(() => vi.advanceTimersByTime(MENU_MS * 3));
      expect(screen.getByRole("menu")).toBeInTheDocument();
      // Neither: the full few seconds, then it closes.
      await act(async () => emitEvent("dictation:pointer", false));
      act(() => vi.advanceTimersByTime(MENU_MS - 100));
      expect(screen.getByRole("menu")).toBeInTheDocument();
      act(() => vi.advanceTimersByTime(200));
      expect(screen.queryByRole("menu")).toBeNull();
    } finally {
      vi.useRealTimers();
    }
  });

  it("closes that menu on Escape without ending the dictation, and a press on it never drags", async () => {
    respond("overlay_drag", null);
    const { container } = await renderDictation();
    await emitEvent("overlay:visibility", true);
    await emitEvent("dictation:state", running);
    fireEvent.contextMenu(capsule(container));
    const item = screen.getByRole("menuitem", { name: "Reset position" });
    fireEvent.mouseDown(item, { button: 0, screenX: 10, screenY: 10 });
    fireEvent.mouseMove(window, { buttons: 1, screenX: 30, screenY: 10 });
    expect(callsOf("overlay_drag")).toHaveLength(0);
    fireEvent.mouseUp(window);
    fireEvent.keyDown(document, { key: "Escape" });
    expect(screen.queryByRole("menu")).toBeNull();
    expect(callsOf("dictation_cancel")).toHaveLength(0);
    // The next Escape ends the dictation, as before.
    fireEvent.keyDown(document, { key: "Escape" });
    expect(callsOf("dictation_cancel")).toHaveLength(1);
  });

  it("names Reset position in Urdu", async () => {
    localStorage.setItem(KEPT_LANGUAGE_KEY, JSON.stringify({ on: true, account: "ur" }));
    try {
      const { container } = await renderDictation();
      await waitFor(() => expect(language()).toBe("ur"));
      await emitEvent("overlay:visibility", true);
      await emitEvent("dictation:state", running);
      fireEvent.contextMenu(capsule(container));
      expect(screen.getByRole("menuitem", { name: "جگہ ری سیٹ کریں" })).toBeInTheDocument();
    } finally {
      localStorage.removeItem(KEPT_LANGUAGE_KEY);
      await act(() => setLanguage("en"));
    }
  });
});
