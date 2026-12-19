// CA-A4 and CA-A5 with ca_privacy_v2: Settings' switches, the main window's switch and line, the pill's 2 s line, the
// Live Assist card's Mac tip (once per session, kept by the core) and its line after a whole-screen share.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import type { PinnedWindow, WindowShareView } from "../lib/ipc";
import { callsOf, emitEvent, flushAsync, resetTauriMock, respond, respondWith } from "../test/tauri";
import { makePrivacyStatus, makeSettings } from "../test/fixtures";
import { MainShareLine, MainShareToggle, mainShareSaid } from "./MainShareStrip";
import { SharePrivacyPageV2 } from "../v2/settings/pages/SharePrivacyV2";
import { MAC_STEP_AWAY_LINE, HONEST_LINE, macLine } from "../views/main/PrivacySettings";
import { RecordingPill as RecordingPillV2, SHARE_LINE_MS } from "../v2/controls/RecordingPill";

vi.mock("@tauri-apps/api/core", async () => (await import("../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../test/tauri")).eventModule);

const view = (over: Partial<WindowShareView> = {}): WindowShareView => ({
  which: "main", shown: false, inCall: true, chosen: false, toggle: true, v2: true, state: "hidden", line: "private",
  lineWords: "Private · only you can see this", badge: "Hidden from screen shares", switchLabel: "Show this window in screen shares", ...over,
});

beforeEach(() => resetTauriMock());
afterEach(() => {
  cleanup();
  vi.useRealTimers();
});

describe("the main window's switch and line", () => {
  it("says its line while it matters: in a call, while private, or while a choice holds", () => {
    expect(mainShareSaid(view())).toBe(true);
    expect(mainShareSaid(view({ inCall: false, shown: true }))).toBe(false, "outside a call, visible: an ordinary window");
    expect(mainShareSaid(view({ inCall: false, shown: false, chosen: true }))).toBe(true);
    expect(mainShareSaid(view({ toggle: false }))).toBe(false, "without ca_privacy_v2: nothing");
    expect(mainShareSaid(null)).toBe(false);
  });

  it("puts the switch next to the avatar and the line in a footer, with the window's frame", async () => {
    respond("privacy_window_share", view());
    render(<><MainShareToggle /><MainShareLine /></>);
    await act(flushAsync);
    expect(screen.getByRole("switch", { name: "Hide this window from screen shares" })).toHaveAttribute("aria-checked", "true");
    expect(screen.getByTestId("main-share")).toHaveTextContent("Private · only you can see this");
    expect(document.documentElement.dataset.shareFrame).toBe("hidden");
    cleanup();
    expect(document.documentElement.dataset.shareFrame).toBeUndefined();
    respond("privacy_window_share", view({ toggle: false, v2: false, shown: true }));
    render(<><MainShareToggle /><MainShareLine /></>);
    await act(flushAsync);
    expect(screen.queryByRole("switch")).toBeNull();
    expect(screen.queryByTestId("main-share")).toBeNull();
  });
});

describe("Settings with ca_privacy_v2", () => {
  it("lists the four windows with the same switch and line, the after-call card and the dictation box always shown", async () => {
    respond("privacy_status", makePrivacyStatus({ platform: "macos", permission: true }));
    respondWith("privacy_window_share", (args) => view({ which: ((args as { which: PinnedWindow | null }).which ?? "main") }));
    render(<div className="el-root"><SharePrivacyPageV2 settings={makeSettings()} patch={async () => true} onCheck={() => undefined} /></div>);
    await act(flushAsync);
    const page = screen.getByTestId("share-privacy");
    expect(within(page).getAllByRole("switch", { name: "Hide this window from screen shares" })).toHaveLength(4);
    expect(page.querySelector('[data-setting="share_privacy.after_call"]')).toHaveTextContent("After-call card");
    expect(page).toHaveTextContent("Dictation box");
    expect(screen.getByTestId("share-privacy-footnote").textContent).toContain(MAC_STEP_AWAY_LINE);
  });

  it("claims the Mac's step-away only while it can work", () => {
    expect(macLine(true, true, false)).toBe(MAC_STEP_AWAY_LINE);
    expect(macLine(true, false, false), "no Screen Recording: no safety net").toBe(HONEST_LINE.macos);
    expect(macLine(true, undefined, false), "not known yet: never claimed").toBe(HONEST_LINE.macos);
    expect(macLine(true, true, true), "I share one window or a tab: no safety net").toBe(HONEST_LINE.macos);
    expect(macLine(false, true, false), "without the flag, as before").toBe(HONEST_LINE.macos);
  });
});

describe("the pill's lock", () => {
  it("shows its line under the pill for 2 seconds after a press", async () => {
    vi.useFakeTimers();
    const onShareToggle = vi.fn();
    render(<RecordingPillV2 model={{ elapsed: "0:42", name: "Zoom", captions: false, language: "EN", screens: null, share: view({ which: "pill" }) }}
      actions={{ onCaptions: vi.fn(), onPause: vi.fn(), onStop: vi.fn(), onScreens: vi.fn(), onCapture: vi.fn(), onLanguage: vi.fn(), onChoice: vi.fn(), onShareToggle }} />);
    expect(screen.queryByTestId("share-line")).toBeNull();
    fireEvent.click(screen.getByTestId("pill-share"));
    expect(onShareToggle).toHaveBeenCalledTimes(1);
    expect(screen.getByTestId("share-line")).toHaveTextContent("Private · only you can see this");
    act(() => { vi.advanceTimersByTime(SHARE_LINE_MS); });
    expect(screen.queryByTestId("share-line")).toBeNull();
    expect(screen.getByTestId("recording-pill-v2")).toHaveClass("el-share-frame--hidden");
  });
});

describe("the Live Assist card on a Mac whose Share Check didn't pass (CA-A5)", () => {
  it("asks the core once per session for the tip, and says when a whole-screen share hid it", async () => {
    const { default: AssistApp } = await import("../v2/assist/AssistApp");
    window.history.replaceState(null, "", "?assistfixture=1");
    respond("privacy_window_share", view({ which: "card" }));
    respond("privacy_status", makePrivacyStatus({ platform: "macos", lastCheck: null, hiddenForShare: false }));
    respond("privacy_share_tip_once", true);
    render(<AssistApp />);
    // The fixture's session starts a moment after the card opens.
    await vi.waitFor(() => expect(callsOf("privacy_share_tip_once")).toHaveLength(1), { timeout: 4000 });
    const calls = callsOf("privacy_share_tip_once");
    expect(calls[0]).toEqual({ session: expect.any(String) });
    expect(await screen.findByTestId("assist-share-tip")).toHaveTextContent("share one window or a tab");
    fireEvent.click(screen.getByRole("button", { name: "Got it" }));
    expect(screen.queryByTestId("assist-share-tip")).toBeNull();
    // A card window built again for the same session doesn't show it: the core says it was shown.
    expect(calls).toHaveLength(1);
    // A whole-screen share holds the private card off, then ends: the card says so.
    respond("privacy_status", makePrivacyStatus({ platform: "macos", lastCheck: null, hiddenForShare: true }));
    await act(async () => emitEvent("privacy:changed"));
    await act(flushAsync);
    respond("privacy_status", makePrivacyStatus({ platform: "macos", lastCheck: null, hiddenForShare: false }));
    await act(async () => emitEvent("privacy:changed"));
    await act(flushAsync);
    expect(screen.getByTestId("assist-after-share")).toHaveTextContent("Your Assistant was hidden while you shared the whole screen.");
    window.history.replaceState(null, "", "/");
  });
});
