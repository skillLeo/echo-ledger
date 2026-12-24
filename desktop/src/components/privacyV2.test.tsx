// CA-A4 and CA-A5 with ca_privacy_v2: Settings' switches, the main window's switch and line, the pill's 2 s line, the
// Live Assist card's Mac tip (once per session, kept by the core) and its line after a whole-screen share.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import type { PinnedWindow, WindowShareView } from "../lib/ipc";
import { callsOf, emitEvent, flushAsync, resetTauriMock, respond, respondWith } from "../test/tauri";
import { makePrivacyStatus, makeSettings } from "../test/fixtures";
import { MainShareLine, MainShareToggle, mainShareSaid } from "./MainShareStrip";
import { SharePrivacyPageV2 } from "../v2/settings/pages/SharePrivacyV2";
import { MAC_STEP_AWAY_LINE, HONEST_LINE, macLine } from "../views/main/PrivacySettings";
import { RecordingPill as RecordingPillV2, SHARE_LINE_MS } from "../v2/controls/RecordingPill";
import { ShareLine, privacyModeOf } from "./ShareVisibility";
import { SharePrivacyPage, SHARE_PRIVACY_INTRO_V2, SHARE_PRIVACY_INTRO_V2_OFF, SHARE_PRIVACY_MAIN_V2, SHARE_PRIVACY_MAIN_V2_OFF, SHARE_PRIVACY_MAIN_V2_OFF_NEXT, APPLIES_NEXT_CALL, shareFootnote, sharePrivacyTop } from "../views/main/PrivacySettings";
import { CAPTIONS_SHARE_LINE, CAPTIONS_SHARE_LINE_V2, CAPTIONS_SHARE_LINE_V2_OFF, captionsShareLine } from "../views/main/CaptureSettings";
import { CAPTURE_HELP, CAPTURE_HELP_V2, CAPTURE_HELP_V2_OFF, captureHelp } from "../views/main/HelpDialog";
import { PrivateCallsNotice } from "../views/main/ShareDefaultNotice";
import { searchSettings } from "../lib/settingsIndex";
import { isDragRegion } from "../lib/titleClick";
import { TitleRow } from "../v2/shell/TitleRow";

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

describe("the main window's switch in the title row", () => {
  // What a press's composedPath would be: the element, its ancestors, the document and the window.
  const pathOf = (el: Element): EventTarget[] => {
    const out: EventTarget[] = [];
    for (let at: Element | null = el; at; at = at.parentElement) out.push(at);
    return [...out, document, window];
  };

  it("is outside the row's drag region: a press on it, its lock or its word is the switch's, on a Mac and on Windows", async () => {
    respond("privacy_window_share", view());
    respond("privacy_window_share_set", view({ shown: true, line: "visible", chosen: true }));
    render(<TitleRow place="library" title={{ title: "All recordings", count: null }} toggle={null} back={null} forward={null}
      onEverything={() => undefined} end={<MainShareToggle />} />);
    await act(flushAsync);
    const row = screen.getByTestId("title-row");
    expect(row).toHaveAttribute("data-tauri-drag-region", "deep");
    expect(isDragRegion(pathOf(row)), "the row's empty space still moves the window").toBe(true);
    const box = screen.getByTestId("main-share-toggle-box");
    expect(box).toHaveAttribute("data-tauri-drag-region", "false");
    const button = screen.getByRole("switch", { name: "Hide this window from screen shares" });
    const icon = button.querySelector("svg")!;
    const word = button.querySelector(".share-toggle-label")!;
    for (const part of [button, icon, word, box]) expect(isDragRegion(pathOf(part)), part.nodeName).toBe(false);
    fireEvent.click(word);
    await act(flushAsync);
    expect(callsOf("privacy_window_share_set")).toEqual([{ which: null, shown: true }]);
    expect(button).toHaveAttribute("aria-checked", "false");
  });

  it("its line puts the same gap on both sides of each dot (the reason never reads \"Private ·.Set for your account\")", () => {
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "styles.css"), "utf8");
    const gap = (rule: string) => css.match(new RegExp(`\\${rule} \\{[^}]*gap: (\\d+px)`))?.[1];
    expect(gap(".share-line-reason")).toBe(gap(".share-line"));
    render(<ShareLine view={view({ which: "main", reason: "account", reasonWords: "Set for your account" })} hideChange />);
    expect(screen.getByTestId("share-line")).toHaveTextContent("Private · Set for your account");
    expect(screen.getByTestId("share-line").textContent).not.toMatch(/·\s*\./);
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

  it("V23-11: the account's switch first, the four rows with their state and reason, the timed hide and Learn more", async () => {
    respond("privacy_status", makePrivacyStatus({ platform: "windows" }));
    respondWith("privacy_window_share", (args) => {
      const which = (args as { which: PinnedWindow | null }).which ?? "main";
      return which === "captions"
        ? view({ which, shown: true, chosen: true, line: "visible", lineWords: "Visible · others can see this in screen shares and recordings" })
        : view({ which, reason: "account", reasonWords: "Set for your account" });
    });
    const patch = vi.fn(async () => true);
    render(<div className="el-root"><SharePrivacyPageV2 settings={makeSettings({ hideFromSharing: "all" })} patch={patch} onCheck={() => undefined} /></div>);
    await act(flushAsync);
    const page = screen.getByTestId("share-privacy");
    const rows = Array.from(page.querySelectorAll("[data-setting]")).map((r) => r.getAttribute("data-setting"));
    expect(rows.slice(0, 6)).toEqual(["share_privacy.calls", "share_privacy.main", "share_privacy.always", "share_privacy.captions", "share_privacy.card", "share_privacy.main_timed"]);
    const calls = page.querySelector('[data-setting="share_privacy.calls"]')!;
    expect(calls).toHaveTextContent("Private during calls");
    expect(calls).toHaveTextContent("People watching your screen share or recording don't see the assistant card, captions or controls. You can show any window from the window itself.");
    // Each row's state in colour, and why: the account's (Change is the switch above, so the row has none).
    const card = page.querySelector('[data-setting="share_privacy.card"]')!;
    expect(card.querySelector(".share-line--private")).toHaveTextContent("Private · Set for your account");
    expect(within(card as HTMLElement).queryByRole("button", { name: "Change" })).toBeNull();
    expect(page.querySelector('[data-setting="share_privacy.captions"] .share-line--visible')).toHaveTextContent("Visible");
    // The switch is the account's: off shows the windows in calls from the next call on.
    fireEvent.click(within(calls as HTMLElement).getByRole("switch"));
    expect(patch).toHaveBeenCalledWith({ hideFromSharing: "off" });
    // Live Translate follows it: no row of its own with the flag.
    expect(page.querySelector('[data-setting="share_privacy.hiding"]')).toBeNull();
    // The main window's timed hide lives here now.
    expect(page.querySelector('[data-setting="share_privacy.main_timed"]')).toHaveTextContent("Hide main window for a while");
    // Learn more opens in place.
    fireEvent.click(within(page.querySelector('[data-setting="share_privacy.learn"]') as HTMLElement).getByRole("button"));
    expect(screen.getByTestId("share-learn-more")).toHaveTextContent("It does not change what people in the room, or monitoring and exam software, can see.");
    // Search finds it by "screen share".
    expect(searchSettings("screen share").settings.map((r) => r.entry.id)).toContain("share_privacy.calls");
  });

  it("V23-11: a window's own line says why it is private, with Change that opens Settings at the switch", async () => {
    render(<ShareLine view={view({ which: "card", reason: "account", reasonWords: "Set for your account" })} />);
    const line = screen.getByTestId("share-line");
    expect(line).toHaveTextContent("Private · Set for your account · Change");
    fireEvent.click(within(line).getByRole("button", { name: "Change" }));
    expect(callsOf("privacy_open_share_settings")).toHaveLength(1);
    cleanup();
    render(<ShareLine view={view({ which: "captions", reason: "shield", reasonWords: "Hidden while a screen picture is taken" })} />);
    expect(screen.getByTestId("share-line")).toHaveTextContent("Private · Hidden while a screen picture is taken");
    expect(screen.queryByRole("button", { name: "Change" })).toBeNull();
  });

  it("V23-11: every honest line follows the account's switch, and says nothing private while it is off", async () => {
    // The mode the pages read: legacy without the flag, then the switch as set now.
    expect(privacyModeOf(null)).toBe("legacy");
    expect(privacyModeOf(view({ toggle: false }))).toBe("legacy");
    expect(privacyModeOf(view({ accountPrivate: true }))).toBe("private");
    expect(privacyModeOf(view({ accountPrivate: false }))).toBe("shown");
    expect([captionsShareLine("legacy"), captionsShareLine("private"), captionsShareLine("shown")]).toEqual([CAPTIONS_SHARE_LINE, CAPTIONS_SHARE_LINE_V2, CAPTIONS_SHARE_LINE_V2_OFF]);
    expect([captureHelp("legacy"), captureHelp("private"), captureHelp("shown")]).toEqual([CAPTURE_HELP, CAPTURE_HELP_V2, CAPTURE_HELP_V2_OFF]);
    expect(sharePrivacyTop("all", null, null, true)[0]).toBe(SHARE_PRIVACY_INTRO_V2);
    expect(sharePrivacyTop("off", null, null, true)[0]).toBe(SHARE_PRIVACY_INTRO_V2_OFF);
    expect(shareFootnote("windows", true, {}, true)).toContain(SHARE_PRIVACY_MAIN_V2);
    expect(shareFootnote("windows", true, {}, false)).toContain(SHARE_PRIVACY_MAIN_V2_OFF);
    expect(shareFootnote("windows", true, {}, false, true)).toContain(SHARE_PRIVACY_MAIN_V2_OFF_NEXT);
    for (const off of [SHARE_PRIVACY_INTRO_V2_OFF, SHARE_PRIVACY_MAIN_V2_OFF, CAPTIONS_SHARE_LINE_V2_OFF, CAPTURE_HELP_V2_OFF]) {
      expect(off.startsWith("Private during calls is off")).toBe(true);
      expect(off).not.toMatch(/(are|is) private\b/);
    }
    // The page with the switch off, during a call: the off footnote, and the switch applies from the next call.
    respond("privacy_status", makePrivacyStatus({ platform: "windows" }));
    respondWith("privacy_window_share", (args) => view({ which: (args as { which: PinnedWindow | null }).which ?? "main", accountPrivate: false, inCall: true }));
    render(<div className="el-root"><SharePrivacyPageV2 settings={makeSettings({ hideFromSharing: "off" })} patch={async () => true} onCheck={() => undefined} /></div>);
    await act(flushAsync);
    // In a call: off from the next one (this call keeps the switch as it started).
    expect(screen.getByTestId("share-privacy-footnote")).toHaveTextContent(SHARE_PRIVACY_MAIN_V2_OFF_NEXT);
    expect(screen.getByTestId("share-privacy").querySelector('[data-setting="share_privacy.calls"]')).toHaveTextContent(APPLIES_NEXT_CALL);
    expect(within(screen.getByTestId("share-privacy").querySelector('[data-setting="share_privacy.calls"]') as HTMLElement).getByRole("switch")).not.toBeChecked();
  });

  it("V23-11: the classic page with the flag shows the account's switch in place of Live Translate's choice", async () => {
    respond("privacy_status", makePrivacyStatus({ platform: "windows" }));
    respondWith("privacy_window_share", (args) => view({ which: (args as { which: PinnedWindow | null }).which ?? "main" }));
    const patch = vi.fn(async () => true);
    render(<SharePrivacyPage settings={makeSettings({ hideFromSharing: "all" })} patch={patch} onCheck={() => undefined} />);
    await act(flushAsync);
    const page = screen.getByTestId("share-privacy");
    expect(page.querySelector('[data-setting="share_privacy.hiding"]')).toBeNull();
    const row = page.querySelector('[data-setting="share_privacy.calls"]') as HTMLElement;
    expect(row).toHaveTextContent("Private during calls");
    fireEvent.click(within(row).getByRole("switch"));
    expect(patch).toHaveBeenCalledWith({ hideFromSharing: "off" });
  });

  it("V23-11: says once that Private during calls is now on, with Settings, and closing it clears it", async () => {
    render(<PrivateCallsNotice text="Private during calls is now on: the main window, recording controls, captions and assistant card are left out of screen shares in calls. Turn it off in Settings." />);
    const notice = screen.getByTestId("private-calls-notice");
    expect(notice).toHaveTextContent("Private during calls is now on: the main window, recording controls, captions and assistant card are left out of screen shares in calls. Turn it off in Settings.");
    fireEvent.click(within(notice).getByRole("button", { name: "Settings" }));
    expect(callsOf("privacy_open_share_settings")).toHaveLength(1);
    fireEvent.click(within(notice).getByRole("button", { name: /close|dismiss/i }));
    await act(flushAsync);
    expect(callsOf("private_calls_notice_dismiss")).toHaveLength(1);
    expect(screen.queryByTestId("private-calls-notice")).toBeNull();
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
