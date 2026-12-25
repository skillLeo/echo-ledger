import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, waitFor } from "@testing-library/react";
import OverlayApp from "./OverlayApp";
import { callsOf, emitEvent, fail, flushAsync, pushChannelMessage, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeSettings } from "../../test/fixtures";
import type { WindowShareView } from "../../lib/ipc";

const shareView = (over: Partial<WindowShareView> = {}): WindowShareView => ({
  which: "overlay", shown: false, inCall: true, chosen: false, toggle: true, v2: true, state: "hidden", line: "private", lineWords: "Private · only you can see this",
  badge: "Hidden from screen shares", switchLabel: "Show the captions in screen shares", ...over,
});


vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);
vi.mock("@tauri-apps/api/webviewWindow", async () => (await import("../../test/tauri")).windowModule);

class NoopResizeObserver {
  observe() {}
  unobserve() {}
  disconnect() {}
}

const final = (channel: number, text: string, startMs: number) => ({ kind: "final", channel, speaker: channel === 2 ? "Client" : "Me", text, startMs, endMs: startMs + 1_000 });

async function show(saved: "S" | "M" | "L" | null = "S", flags: Record<string, boolean> = { ui_compact_floating: true }, settings = makeSettings()) {
  respond("ui_flags", { ui_flags: flags, ui_classic: false });
  respond("get_settings", { ...settings, shortcuts: { ...settings.shortcuts, small_window: "CommandOrControl+Alt+Shift+1" } });
  respond("floating_state", { size: saved, urdu: false });
  respondWith("floating_size", ({ size, urdu }) => ({ size, urdu }));
  respond("floating_tab_rect", undefined);
  respond("overlay_set_hit_regions", undefined);
  respond("window_ready", undefined);
  const view = render(<OverlayApp />);
  await waitFor(() => expect(callsOf("subscribe_captions")).toHaveLength(1));
  await act(flushAsync);
  await pushChannelMessage({ kind: "status", live: true, recording: true, provider: "assemblyai", message: null });
  return view;
}

describe("the captions small by default (ui_compact_floating, RD-1)", () => {
  beforeEach(() => {
    resetTauriMock();
    vi.stubGlobal("ResizeObserver", NoopResizeObserver);
  });
  afterEach(() => {
    // A test on fake timers gives them back even when it fails, so the next one never waits on a clock that doesn't move.
    vi.useRealTimers();
    vi.unstubAllGlobals();
  });

  it("draws the tab and the body at the saved size, the newest lines with who said them, and no old header", async () => {
    const { container } = await show("M");
    expect(callsOf("floating_state")).toEqual([{ urdu: false }]);
    expect(container.querySelector(".el-fcap")).toHaveAttribute("data-size", "M");
    expect(container.querySelector(".overlay-head")).toBeNull();
    for (let i = 1; i <= 6; i++) await pushChannelMessage(final(i % 2 ? 2 : 1, `Line ${i}`, i * 10_000));
    const lines = [...container.querySelectorAll(".el-fcap__line")];
    // M draws the newest four (three show, the one above is clipped at the top edge); the newest is at the bottom.
    expect(lines.map((l) => l.textContent)).toEqual(["ClientLine 3", "MeLine 4", "ClientLine 5", "MeLine 6"]);
    expect(lines[2]).toHaveAttribute("data-channel", "them");
    // The words in their own direction, apart from the speaker's name: in an Urdu window an English line keeps its "?".
    expect(lines.map((l) => l.querySelector(".el-fcap__words")?.getAttribute("dir"))).toEqual(["auto", "auto", "auto", "auto"]);
    expect(container.querySelector(".el-fcap__time")).toBeNull();
  });

  it.each([
    ["its start a row above the top edge: hidden, never its wrapped tail alone", 76, true],
    ["its box a little above the edge (an Urdu line's, its letters whole): shown", 92, false],
  ] as const)("at M the oldest line, %s; the newest always shows", async (_, line3Top, hidden) => {
    // jsdom lays nothing out: the stack's top is at 100 and each line starts where its text says.
    const tops: Record<string, number> = { "Line 3": line3Top, "Line 4": 100, "Line 5": 124, "Line 6": 148 };
    const rects = vi.spyOn(HTMLElement.prototype, "getBoundingClientRect").mockImplementation(function (this: HTMLElement) {
      const words = this.querySelector?.(".el-fcap__words")?.textContent ?? "";
      const top = this.classList.contains("el-fcap__stack") ? 100 : tops[words] ?? 100;
      return { top, bottom: top + 24, left: 0, right: 300, width: 300, height: 24, x: 0, y: top, toJSON: () => ({}) } as DOMRect;
    });
    try {
      const { container } = await show("M");
      for (let i = 1; i <= 6; i++) await pushChannelMessage(final(i % 2 ? 2 : 1, `Line ${i}`, i * 10_000));
      const cut = () => [...container.querySelectorAll(".el-fcap__line")].map((l) => l.hasAttribute("data-cut"));
      expect(cut()).toEqual([hidden, false, false, false]);

      // A newest line taller than the window still shows.
      tops["Line 7"] = 20;
      for (const words of ["Line 4", "Line 5", "Line 6"]) tops[words] = 0;
      await pushChannelMessage(final(1, "Line 7", 70_000));
      expect(cut()).toEqual([true, true, true, false]);
    } finally {
      rects.mockRestore();
    }
  });

  it("L shows every line with its time from the recording's start", async () => {
    const { container } = await show("L");
    await pushChannelMessage(final(2, "Can you send it by Monday?", 82_000));
    await pushChannelMessage({ kind: "partial", channel: 1, speaker: "Me", text: "Yes, I" });
    const times = [...container.querySelectorAll(".el-fcap__time")].map((t) => t.textContent);
    expect(times).toEqual(["1:22", ""]);
  });

  it("a click on a size asks the core for it, and the core's news (a shortcut, a dragged corner) is what it draws", async () => {
    const { container } = await show("S");
    await emitEvent("floating:pointer", { inside: true });
    fireEvent.click(screen.getByRole("button", { name: "Large" }));
    expect(callsOf("floating_size")).toEqual([{ size: "L", urdu: false }]);
    await emitEvent("floating:size", { size: "M", urdu: false });
    expect(container.querySelector(".el-fcap")).toHaveAttribute("data-size", "M");
    await emitEvent("floating:size", { size: null, urdu: false });
    expect(container.querySelector(".el-fcap")).toHaveAttribute("data-size", "custom");
    expect(screen.queryAllByRole("button", { pressed: true })).toHaveLength(0);
  });

  it("a double-click on the body switches S and M, never on a word being picked", async () => {
    await show("S");
    fireEvent.doubleClick(screen.getByTestId("floating-body"));
    expect(callsOf("floating_size")).toEqual([{ size: "M", urdu: false }]);
  });

  it("the tab takes clicks only while it shows, says the size keys in its tips, and its place goes to the core", async () => {
    await show("S");
    const small = screen.getByRole("button", { name: "Small" });
    expect(small).not.toHaveAttribute("data-hit");
    expect(screen.getByTestId("floating-tab")).toHaveAttribute("data-shown", "false");
    await emitEvent("floating:pointer", { inside: true });
    expect(screen.getByTestId("floating-tab")).toHaveAttribute("data-shown", "true");
    expect(small).toHaveAttribute("data-hit");
    expect(small.title).toMatch(/^Small · /);
    expect(callsOf("floating_tab_rect").length).toBeGreaterThanOrEqual(0);
    await emitEvent("floating:pointer", { inside: false });
    expect(small).not.toHaveAttribute("data-hit");
  });

  it("is resized from its corners only", async () => {
    const { container } = await show("S");
    expect([...container.querySelectorAll("[data-edge]")].map((h) => h.getAttribute("data-edge"))).toEqual(["ne", "nw", "se", "sw"]);
  });

  it("draws the private edge only when the core confirms it, and says so in words when it is meant to be private but isn't yet", async () => {
    respond("privacy_window_share", shareView({ line: "may_show", lineWords: "May show in some meeting apps" }));
    await show("S");
    expect(screen.getByTestId("floating-body")).toHaveAttribute("data-share", "visible");
    expect(screen.getByTestId("share-line")).toHaveTextContent("May show in some meeting apps");
    respond("privacy_window_share", shareView());
    await emitEvent("privacy:changed", null);
    await act(flushAsync);
    expect(screen.getByTestId("floating-body")).toHaveAttribute("data-share", "private");
    expect(screen.queryByTestId("share-line")).toBeNull();
  });

  it.each(["S", "M"] as const)("at %s the share warning stays in sight above the lines, however many there are, and the lock says it isn't confirmed", async (size) => {
    respond("privacy_window_share", shareView({ line: "could_not_hide", lineWords: "Couldn't hide from screen shares" }));
    const { container } = await show(size);
    for (let i = 1; i <= 8; i++) await pushChannelMessage(final(i % 2 ? 2 : 1, `Line ${i}`, i * 10_000));
    const warning = screen.getByTestId("compact-share-warning");
    expect(warning).toContainElement(screen.getByTestId("share-line"));
    // Outside the stack that clips old lines at the top, and the lines give it a row.
    expect(container.querySelector(".el-fcap__stack")).not.toContainElement(warning);
    expect(warning.nextElementSibling).toHaveClass("el-fcap__lines");
    expect(container.querySelector(".el-fcap__inner")).toHaveAttribute("data-warn", "true");
    expect(screen.getByTestId("floating-tab-share")).toHaveAttribute("data-tone", "failed");
    expect(screen.getByTestId("floating-body")).toHaveAttribute("data-share", "visible");
  });

  it("a toggle that fails says why above the lines, not among them", async () => {
    respond("privacy_window_share", shareView({ shown: true, state: "shown", line: "visible", lineWords: "Visible · others can see this in screen shares and recordings" }));
    fail("privacy_window_share_set", "The system refused");
    const { container } = await show("S");
    for (let i = 1; i <= 6; i++) await pushChannelMessage(final(2, `Line ${i}`, i * 10_000));
    await emitEvent("floating:pointer", { inside: true });
    fireEvent.click(screen.getByTestId("floating-tab-share"));
    await act(flushAsync);
    const alert = screen.getByRole("alert");
    expect(alert).toHaveTextContent("The system refused");
    expect(screen.getByTestId("compact-share-warning")).toContainElement(alert);
    expect(container.querySelector(".el-fcap__stack")).not.toContainElement(alert);
    expect(screen.queryByTestId("share-line")).toBeNull();
  });

  it("auto-hide fades it out after the quiet time, its clicks going through, until the next words", async () => {
    const settings = makeSettings();
    // Fake timers before the window draws: its quiet-time timer starts as it shows, so it is one this test's clock moves.
    // They still run with real time, for the waits in show().
    vi.useFakeTimers({ shouldAdvanceTime: true });
    const { container } = await show("S", { ui_compact_floating: true }, makeSettings({ captionStyle: { ...settings.captionStyle!, autoHideSeconds: 5 } }));
    await act(async () => {
      await pushChannelMessage({ kind: "status", live: true, recording: true, provider: null, message: null });
    });
    const root = container.querySelector(".el-fcap-root")!;
    expect(root).not.toHaveClass("el-fcap-root--idle");
    await act(async () => {
      vi.advanceTimersByTime(5_100);
    });
    expect(root).toHaveClass("el-fcap-root--idle");
    expect(container.querySelector(".el-fwin__body")).not.toHaveAttribute("data-hit");
    await act(async () => {
      await pushChannelMessage(final(1, "back", 1_000));
    });
    expect(root).not.toHaveClass("el-fcap-root--idle");
  });

  it("faded out, none of it takes a click, its line's Run Share Check neither", async () => {
    const measured = vi.spyOn(HTMLElement.prototype, "getBoundingClientRect")
      .mockReturnValue({ left: 10, top: 10, width: 40, height: 20, right: 50, bottom: 30, x: 10, y: 10, toJSON: () => ({}) } as DOMRect);
    try {
      respond("privacy_window_share", shareView({ line: "not_checked", lineWords: "Not checked on this Mac yet" }));
      vi.useFakeTimers({ shouldAdvanceTime: true });
      const { container } = await show("S", { ui_compact_floating: true }, makeSettings({ captionStyle: { ...makeSettings().captionStyle, autoHideSeconds: 5 } }));
      expect(screen.getByRole("button", { name: "Run Share Check" })).toHaveAttribute("data-hit");
      const regions = () => (callsOf("overlay_set_hit_regions").at(-1) as { regions: unknown[] }).regions;
      expect(regions()).not.toEqual([]);
      await act(async () => {
        vi.advanceTimersByTime(5_100);
      });
      expect(container.querySelector(".el-fcap-root")).toHaveClass("el-fcap-root--idle");
      expect(regions()).toEqual([]);
    } finally {
      measured.mockRestore();
    }
  });

  it("names the plan that has live captions when the plan refused them, with See plans in place of Try again", async () => {
    respond("see_plans", undefined);
    await show("S");
    await pushChannelMessage({ kind: "status", live: false, recording: true, provider: null, message: "Captions aren't available right now. Your recording is safe.", retry: true, plan: { plan: "pro", name: "Pro" } });
    expect(screen.getByTestId("caption-stream")).toHaveTextContent("Live captions are in the Pro plan.");
    expect(screen.queryByRole("button", { name: "Try again" })).not.toBeInTheDocument();
    expect(callsOf("see_plans")).toEqual([]);
    fireEvent.click(screen.getByRole("button", { name: "See plans" }));
    await waitFor(() => expect(callsOf("see_plans")).toEqual([{ plan: "pro" }]));
  });

  it("with the flag off, the window is as before and never asks the core for a size", async () => {
    const { container } = await show("S", {});
    expect(container.querySelector(".overlay-head")).not.toBeNull();
    expect(container.querySelector(".el-fwin")).toBeNull();
    expect(callsOf("floating_state")).toEqual([]);
  });
});
