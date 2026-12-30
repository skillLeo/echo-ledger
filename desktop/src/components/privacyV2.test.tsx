// CA-A4 and CA-A5 with ca_privacy_v2: Settings' switches, the main window's switch and line, the pill's 2 s line, the
// Live Assist card's Mac tip (once per session, kept by the core) and its line after a whole-screen share.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import type { PinnedWindow, WindowShareView } from "../lib/ipc";
import { callsOf, emitEvent, flushAsync, resetTauriMock, respond, respondAll, respondShareSwitches, respondWith } from "../test/tauri";
import { makeEntitlements, makeItem, makePrivacyStatus, makeRecording, makeSettings, makeStatus } from "../test/fixtures";
import { MainShareLine, MainShareToggle, mainShareSaid } from "./MainShareStrip";
import { SharePrivacyPageV2 } from "../v2/settings/pages/SharePrivacyV2";
import { MAC_STEP_AWAY_LINE, HONEST_LINE, macLine } from "../views/main/PrivacySettings";
import { RecordingPill as RecordingPillV2, SHARE_LINE_MS } from "../v2/controls/RecordingPill";
import { ShareLine, mainShareValue, privacyModeOf } from "./ShareVisibility";
import { SharePrivacyPage, SHARE_PRIVACY_INTRO_V2, SHARE_PRIVACY_INTRO_V2_OFF, SHARE_PRIVACY_MAIN_V2, SHARE_PRIVACY_MAIN_V2_OFF, SHARE_PRIVACY_MAIN_V2_OFF_NEXT, APPLIES_NEXT_CALL, shareFootnote, sharePrivacyTop } from "../views/main/PrivacySettings";
import { CAPTIONS_SHARE_LINE, CAPTIONS_SHARE_LINE_V2, CAPTIONS_SHARE_LINE_V2_OFF, captionsShareLine } from "../views/main/CaptureSettings";
import { CAPTURE_HELP, CAPTURE_HELP_V2, CAPTURE_HELP_V2_OFF, captureHelp } from "../views/main/HelpDialog";
import { PrivateCallsNotice } from "../views/main/ShareDefaultNotice";
import MainApp from "../views/main/MainApp";
import { resetEntitlementsForTests } from "../lib/entitlements";
import { searchSettings } from "../lib/settingsIndex";
import { isDragRegion } from "../lib/titleClick";
import { TitleRow } from "../v2/shell/TitleRow";
import { resetLanguageForTests, setLanguage } from "../i18n";
import ur from "../i18n/ur.json";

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
  resetEntitlementsForTests();
  resetLanguageForTests();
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
  it("says what is seen and where (new design), and marks when it matters; elsewhere its short word stays", async () => {
    const shown = { shown: true, line: "visible" as const, inCall: false, chosen: false };
    respond("privacy_window_share", view(shown));
    render(<MainShareToggle whole />);
    await act(flushAsync);
    expect(screen.getByRole("switch")).toHaveTextContent("Shown in screen shares");
    expect(screen.getByRole("switch").title).toContain("Shown in screen shares");
    expect(screen.getByTestId("main-share-toggle-box")).not.toHaveAttribute("data-said");
    cleanup();
    respond("privacy_window_share", view({ ...shown, inCall: true }));
    render(<MainShareToggle whole />);
    await act(flushAsync);
    expect(screen.getByTestId("main-share-toggle-box")).toHaveAttribute("data-said");
    cleanup();
    respond("privacy_window_share", view());
    render(<MainShareToggle whole />);
    await act(flushAsync);
    expect(screen.getByRole("switch")).toHaveTextContent("Hidden from screen shares");
    cleanup();
    render(<MainShareToggle />);
    await act(flushAsync);
    expect(screen.getByRole("switch")).toHaveTextContent("Private");
  });

  // The states in which nobody can promise that the window is hidden, although the person chose it: what the core says
  // of each (share.rs ShareLine::words), what the switch says, and its look.
  const UNSURE = [
    ["could_not_hide", "Couldn't keep this window private. It may show in screen shares.", "May show in screen shares", "اسکرین شیئرز میں نظر آ سکتا ہے", "failed"],
    ["may_show", "Whole-screen shares may show this · share one window or a tab", "May show in screen shares", "اسکرین شیئرز میں نظر آ سکتا ہے", "caution"],
    ["not_checked", "Not checked on this Mac", "Not checked on this Mac", "اس Mac پر جانچ نہیں ہوئی", "caution"],
    ["black_box", "Others see a black box here", "Others see a black box here", "دوسروں کو یہاں سیاہ خانہ نظر آتا ہے", "caution"],
    ["remote_desktop", "Visible in Remote Desktop", "Visible in Remote Desktop", "ریموٹ ڈیسک ٹاپ میں نظر آتا ہے", "caution"],
  ] as const;

  it.each(UNSURE)("never says Hidden while the core is not sure: %s, in English and in Urdu", async (line, lineWords, english, urdu, tone) => {
    respond("privacy_window_share", view({ shown: false, line, lineWords }));
    for (const [lang, word, hidden, whole] of [["en", english, "Hidden", lineWords], ["ur", urdu, "چھپا", ur[lineWords]]] as const) {
      await act(() => setLanguage(lang, { root: false }));
      render(<MainShareToggle whole />);
      await act(flushAsync);
      const button = screen.getByRole("switch");
      expect(button.textContent, lang).toBe(word);
      // Its tip has the core's whole sentence, and never the promise either.
      expect(button.title.startsWith(`${whole} · `), `${lang}: ${button.title}`).toBe(true);
      expect(button.title, lang).not.toContain(hidden);
      // The careful look of the line at the foot of the window: no lock, no green.
      expect(button.className, lang).toContain("share-toggle--visible");
      expect(button, lang).toHaveAttribute("data-tone", tone);
      expect(screen.getByTestId("main-share-toggle-box"), lang).toHaveAttribute("data-said");
      expect(button, "the switch stays the person's choice").toHaveAttribute("aria-checked", "true");
      cleanup();
    }
  });

  it("in Settings the hidden time is said only while the window is hidden, and in a call it is hidden by itself", () => {
    const chosen = makePrivacyStatus({ mainHide: { until: { kind: "at", at_ms: 1 }, sinceMs: 0 }, mainHiddenUntil: "until 14:30" });
    const now = new Date();
    expect(mainShareValue(chosen, now, view())).toBe("Hidden until 14:30");
    for (const [line, lineWords, english] of UNSURE) expect(mainShareValue(chosen, now, view({ line, lineWords })), line).toBe(english);
    expect(mainShareValue(makePrivacyStatus(), now, view())).toBe("Hidden from screen shares");
    expect(mainShareValue(makePrivacyStatus(), now, view({ shown: true, line: "visible" }))).toBe("Shown in screen shares");
  });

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

  it("in the app during a call, one press flips it, also while the call's status redraws the window (BA-12)", async () => {
    const call = (elapsedMs: number) => makeStatus({ platform: "macos", recording: makeRecording({ sourceApp: "zoom" }), elapsedMs });
    resetEntitlementsForTests(makeEntitlements());
    respond("app_status", makeStatus({ platform: "macos" }));
    respond("get_settings", makeSettings());
    respond("library_list", [makeItem("a", { title: "Bilal Usmani" })]);
    respond("library_refresh", [makeItem("a", { title: "Bilal Usmani" })]);
    respond("list_clients", { data: [] });
    respond("ui_flags", { ui_flags: { "ui_v2.shell": true, "ui_v2.library": true, ca_privacy_v2: true }, ui_classic: false });
    respond("privacy_window_share", view({ shown: true, inCall: false, line: "visible" }));
    respond("privacy_window_share_set", view({ shown: true, line: "visible", chosen: true }));
    render(<MainApp />);
    await act(flushAsync);
    // The new design's code loads first, then the core's answer draws the switch in its title row.
    const row = within(await screen.findByTestId("title-row", {}, { timeout: 15_000 }));
    const button = await row.findByRole("switch", { name: "Hide this window from screen shares" });
    expect(button).toHaveAttribute("aria-checked", "false");
    // The call starts with the window open (the design is never switched while a recording runs): now it is private.
    respond("app_status", call(60_000));
    respond("privacy_window_share", view());
    await emitEvent("app:status", call(60_000));
    await emitEvent("privacy:changed", null);
    await act(flushAsync);
    expect(button).toHaveAttribute("aria-checked", "true");
    // The status comes about once a second in a call: one between the press and its release must leave the same button there.
    fireEvent.mouseDown(button);
    await emitEvent("app:status", call(61_000));
    await act(flushAsync);
    expect(within(screen.getByTestId("title-row")).getByRole("switch", { name: "Hide this window from screen shares" })).toBe(button);
    fireEvent.mouseUp(button);
    fireEvent.click(button);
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

  it("in the app, Settings' search finds Private during calls by \"live translate\", and Learn more, each opening the page at its row", async () => {
    const width = window.innerWidth;
    // Wide enough for the panel beside the page (below 1100 px it is a flyout).
    Object.defineProperty(window, "innerWidth", { value: 1440, configurable: true, writable: true });
    try {
      resetEntitlementsForTests(makeEntitlements());
      respondAll({
        app_status: makeStatus({ platform: "macos" }), get_settings: makeSettings(), library_list: [], library_refresh: [], list_clients: { data: [] },
        privacy_status: makePrivacyStatus({ platform: "macos" }),
        ui_flags: { ui_flags: { "ui_v2.shell": true, "ui_v2.library": true, "ui_v2.settings": true, ca_privacy_v2: true }, ui_classic: false },
      });
      respondShareSwitches(true);
      render(<MainApp />);
      await act(flushAsync);
      await screen.findByRole("navigation", { name: "Main" }, { timeout: 15_000 });
      await emitEvent("main:navigate", { view: "settings" });
      const panel = within(await screen.findByTestId("nav-panel"));
      for (const [words, title, id] of [["live translate", "Private during calls", "share_privacy.calls"], ["learn more", "Learn more", "share_privacy.learn"]]) {
        fireEvent.change(await panel.findByRole("searchbox", { name: "Search settings" }), { target: { value: words } });
        fireEvent.click(within(panel.getByRole("list", { name: "Matches" })).getByRole("button", { name: title }));
        await vi.waitFor(() => expect(document.querySelector(".is-highlighted")?.id).toBe(`setting-${id}`), { timeout: 15_000 });
      }
    } finally {
      Object.defineProperty(window, "innerWidth", { value: width, configurable: true, writable: true });
    }
  });

  it("promises no more than the last check saw: each window's line is the core's for it, and neither page says more", async () => {
    // The core's line under a private window after each result (share.rs share_line): "only you can see this" only once
    // a check passed.
    const LINES = [
      ["private", "private", "Private · only you can see this"],
      ["visible", "may_show", "Whole-screen shares may show this · share one window or a tab"],
      ["not_checked", "not_checked", "Not checked on this Mac"],
      ["black_box", "black_box", "Others see a black box here"],
    ] as const;
    for (const [badge, line, lineWords] of LINES) {
      for (const Page of [SharePrivacyPageV2, SharePrivacyPage]) {
        respond("privacy_status", makePrivacyStatus({ platform: "macos", badge }));
        respondWith("privacy_window_share", (args) => view({ which: (args as { which: PinnedWindow | null }).which ?? "main", line, lineWords }));
        const { unmount } = render(<div className="el-root"><Page settings={makeSettings()} patch={async () => true} onCheck={() => undefined} /></div>);
        await act(flushAsync);
        const page = screen.getByTestId("share-privacy");
        expect(Array.from(page.querySelectorAll(".share-line")).map((el) => el.textContent?.startsWith(lineWords)), badge).toEqual([true, true, true, true]);
        const rest = page.cloneNode(true) as HTMLElement;
        rest.querySelectorAll(".share-line").forEach((el) => el.remove());
        expect(rest.textContent, badge).not.toMatch(/only you can see|invisible|undetectable|people see your other apps|notes stay on your screen/i);
        unmount();
      }
    }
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
