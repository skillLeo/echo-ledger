import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import { callsOf, emitEvent, fail, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeSettings } from "../../test/fixtures";
import type { WindowShareView } from "../../lib/ipc";
import type { AssistMessage } from "./adapter";
import AssistApp from "./AssistApp";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

class NoopResizeObserver {
  observe() {}
  unobserve() {}
  disconnect() {}
}

const STARTED = { type: "started", session_id: "as-1", practice: false, mode: "balanced", meeting_type: null } as unknown as AssistMessage;
const READY: AssistMessage = { type: "ready", session_id: "as-1", mode: "balanced", requested_mode: "balanced", allowed_modes: ["balanced", "fast"], resumed: false, practice: false, meeting_type: "existing_client" };
const QUESTION: AssistMessage = { type: "turn", turn_id: "t1", channel: "other", text: "Why is the payment page still not done?", final: true };
const answered = (id: string, text: string): AssistMessage[] => [
  { type: "suggestion_start", suggestion_id: id, turn_id: "t1", kind: "answer", speculative: false, replaces: null, mode: "balanced", model: "haiku", draft: false },
  { type: "token", suggestion_id: id, text },
  { type: "suggestion_end", suggestion_id: id, status: "done" },
];
const SESSION = [STARTED, READY, QUESTION, ...answered("s1", "It's about 70% done, ready by ⟦Thursday⟧.")];

const shareView = (over: Partial<WindowShareView> = {}): WindowShareView => ({
  which: "card", shown: false, inCall: true, chosen: false, toggle: true, v2: true, state: "hidden", line: "private", lineWords: "Private · only you can see this",
  badge: "Hidden from screen shares", switchLabel: "Show this window in screen shares", ...over,
});

async function open(flags: Record<string, boolean> = { live_assist: true, ca_card_v2: true, ui_compact_floating: true }, saved: "S" | "M" | "L" | null = "S") {
  const settings = makeSettings();
  respond("ui_flags", { ui_flags: flags });
  respond("get_settings", { ...settings, shortcuts: { ...settings.shortcuts, medium_window: "CommandOrControl+Alt+Shift+2" } });
  respond("floating_state", { size: saved, urdu: false });
  respondWith("floating_size", ({ size, urdu }) => ({ size, urdu }));
  respond("floating_tab_rect", undefined);
  respond("assist_card_fit", null);
  const view = render(<AssistApp />);
  await act(flushAsync);
  for (const m of SESSION) await act(() => emitEvent("assist:message", m));
  await act(flushAsync);
  return view;
}

describe("the Call Assistant card small by default (ui_compact_floating, RD-1)", () => {
  beforeEach(() => {
    resetTauriMock();
    vi.stubGlobal("ResizeObserver", NoopResizeObserver);
    respond("assist_state", null);
    respond("set_hit_regions", null);
    respond("overlay_set_hit_regions", null);
    respond("privacy_window_share", shareView());
  });
  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it("draws card v2 in the frame at the saved size, the lock in the tab and the corners the frame's, and the core sizes it", async () => {
    const { container } = await open();
    expect(screen.getByTestId("assist-compact")).toBeInTheDocument();
    expect(callsOf("floating_state")).toEqual([{ urdu: false }]);
    const frame = container.querySelector(".el-fcard")!;
    expect(frame).toHaveAttribute("data-size", "S");
    const card = screen.getByTestId("assist-card");
    expect(within(card).getByTestId("assist-answer")).toHaveTextContent("70% done");
    // One lock (the tab's), one private edge (the frame's body), one set of corners.
    expect(screen.queryByTestId("window-share-badge")).toBeNull();
    expect(screen.getByTestId("floating-tab-share")).toHaveAttribute("data-tone", "private");
    expect(card.className).not.toContain("el-share-frame");
    expect(screen.getByTestId("floating-body")).toHaveAttribute("data-share", "private");
    expect([...container.querySelectorAll("[data-edge]")].map((h) => h.getAttribute("data-edge"))).toEqual(["ne", "nw", "se", "sw"]);
    expect(callsOf("assist_card_fit"), "the card doesn't follow what it shows").toHaveLength(0);
    // Its name follows ca_names (the CA-flags run turns it on).
    expect(screen.getByRole("heading", { name: /^(Live Assist|Call Assistant)$/ })).toBeInTheDocument();
  });

  it("a size from the tab goes to the core, and the core's news is what it draws; the tips name the size keys", async () => {
    const { container } = await open();
    await emitEvent("floating:pointer", { inside: true });
    const medium = screen.getByRole("button", { name: "Medium" });
    expect(medium.getAttribute("title")).toMatch(/2/);
    fireEvent.click(medium);
    expect(callsOf("floating_size")).toEqual([{ size: "M", urdu: false }]);
    await emitEvent("floating:size", { size: "L", urdu: false });
    expect(container.querySelector(".el-fcard")).toHaveAttribute("data-size", "L");
    await emitEvent("floating:size", { size: null, urdu: false });
    expect(container.querySelector(".el-fcard")).toHaveAttribute("data-size", "custom");
  });

  it("meant to be private but not confirmed: the warning sits above the card, outside its scroll, and the lock says so", async () => {
    respond("privacy_window_share", shareView({ line: "may_show", lineWords: "May show in some meeting apps" }));
    await open();
    const warning = screen.getByTestId("compact-share-warning");
    expect(warning).toHaveTextContent("May show in some meeting apps");
    expect(screen.getByTestId("assist-card")).not.toContainElement(warning);
    expect(warning.nextElementSibling).toBe(screen.getByTestId("assist-card"));
    expect(screen.getByTestId("floating-tab-share")).toHaveAttribute("data-tone", "caution");
    expect(screen.getByTestId("floating-body")).toHaveAttribute("data-share", "visible");
  });

  it("a toggle that fails says why above the card", async () => {
    respond("privacy_window_share", shareView({ shown: true, state: "shown", line: "visible", lineWords: "Visible · others can see this in screen shares and recordings" }));
    fail("privacy_window_share_set", "The system refused");
    await open();
    await emitEvent("floating:pointer", { inside: true });
    fireEvent.click(screen.getByTestId("floating-tab-share"));
    await act(flushAsync);
    const alert = screen.getByRole("alert");
    expect(alert).toHaveTextContent("The system refused");
    expect(screen.getByTestId("compact-share-warning")).toContainElement(alert);
    expect(screen.getByTestId("assist-card")).not.toContainElement(alert);
  });

  it("with card v2 off, or the flag off, the card is as before and never asks the core for a size", async () => {
    await open({ live_assist: true, ca_card_v2: true });
    expect(screen.queryByTestId("assist-compact")).toBeNull();
    expect(screen.getByTestId("window-share-badge")).toBeInTheDocument();
    expect(callsOf("assist_card_fit").length, "card v2 follows what it shows").toBeGreaterThan(0);
    expect(callsOf("floating_state")).toHaveLength(0);
    expect(callsOf("get_settings")).toHaveLength(0);
  });
});
