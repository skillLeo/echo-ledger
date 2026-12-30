// Screen-share privacy v2 (the v1.8.1 headline): today's behaviour tests, held against the new page, and parity with
// today's page in each of its states.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import type { ReactElement } from "react";
import type { PrivacyStatus, ShareCheckView } from "../../../lib/ipc";
import { callsOf, emitEvent, fail, flushAsync, resetTauriMock, respond, respondShareSwitches } from "../../../test/tauri";
import { makePrivacyStatus, makeSettings } from "../../../test/fixtures";
import { keepsFlagsAsSet, runHas } from "../../../test/caFlags";
import { collectControls, findControls, stale, type ControlRole } from "../../../test/parity";
import { SETTINGS, setting } from "../../../lib/settingsRegistry";
import { GUIDED_ALONE, HIDDEN_WHILE_SHARING, LAST_CHECK_SENTENCE, LIMITS, ONE_WINDOW_TIP, OPEN_SYSTEM_SETTINGS, OnboardingShareCheck, SHARE_PRIVACY_INTRO, ShareCheckPage, SharePrivacyPage } from "../../../views/main/PrivacySettings";
import { settingsAvailability } from "../../../views/main/SettingsView";
import { ShareCheckPageV2, SharePrivacyPageV2 } from "./SharePrivacyV2";
import { resetLanguageForTests, setLanguage } from "../../../i18n";

vi.mock("@tauri-apps/api/core", async () => (await import("../../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../../test/tauri")).eventModule);

const PICTURE = "data:image/webp;base64,UklGRg==";
const view = (overrides: Partial<ShareCheckView> = {}): ShareCheckView => ({
  result: "pass", reason: null, methods: [{ method: "sck", result: "pass", reason: null }], system: "macOS 27.3", at: new Date().toISOString(),
  picture: PICTURE, width: 960, height: 620, testArea: [0.3, 0.4, 0.1, 0.1], controlArea: [0.5, 0.4, 0.1, 0.1], ...overrides,
});
const MAC_APPS: PrivacyStatus["apps"] = [
  { app: "zoom", name: "Zoom", version: "7.1.9", state: "hidden", line: "Zoom: hidden", needsTest: false },
  { app: "teams", name: "Teams", version: null, state: "not_checked", line: "Teams: not checked", needsTest: false },
  { app: "meet", name: "Meet", version: "142.0", state: "share_tab", line: "Meet: share a tab", needsTest: true },
];
const page = (settings = makeSettings(), patch = vi.fn(async () => true), onCheck = vi.fn()) =>
  render(<div className="el-root"><SharePrivacyPageV2 settings={settings} patch={patch} onCheck={onCheck} /></div>);

beforeEach(() => resetTauriMock());
afterEach(() => resetTauriMock());

describe("Screen-share privacy v2", () => {
  it("the status, the last check, the tip and the limits; the hiding choice and diagnostics save at once", async () => {
    respond("privacy_status", makePrivacyStatus({ badge: "visible", badgeLabel: "Visible in screen share", oldWindows: true, platform: "windows",
      lines: [{ warning: true, text: "In Remote Desktop, EchoLedger windows are visible to the remote side.", fix: null }] }));
    const patch = vi.fn(async () => true);
    const onCheck = vi.fn();
    page(makeSettings(), patch, onCheck);
    await act(flushAsync);
    expect(screen.getByText("In Remote Desktop, EchoLedger windows are visible to the remote side.")).toBeInTheDocument();
    expect(screen.getByText(ONE_WINDOW_TIP)).toBeInTheDocument();
    expect(screen.getByText(LIMITS)).toBeInTheDocument();
    expect(screen.getByText("Visible in screen share")).toHaveClass("el-privacy-value--warning");
    fireEvent.click(screen.getByRole("combobox", { name: /^On this Windows version/ }));
    fireEvent.click(screen.getAllByRole("option").find((o) => o.getAttribute("aria-selected") === "false")!);
    fireEvent.click(screen.getByRole("switch", { name: "Send diagnostics" }));
    expect(patch.mock.calls.map((c) => Object.keys(c[0] as object)[0])).toEqual(["oldWindowsSharing", "sendDiagnostics"]);
    fireEvent.click(screen.getByRole("button", { name: "Check screen-share privacy" }));
    expect(onCheck).toHaveBeenCalled();
  });

  it("Status says which windows it speaks for, so Private there never reads as the main window's (shown in shares)", async () => {
    respond("privacy_status", makePrivacyStatus({ badge: "private", badgeLabel: "Private", mainHide: null }));
    const { container } = page();
    await act(flushAsync);
    const status = container.querySelector<HTMLElement>('[data-setting="share_privacy.status"]')!;
    expect(within(status).getByText("The windows you use during calls")).toBeInTheDocument();
    expect(within(status).getAllByText("Private").length).toBeGreaterThan(0);
    // The main window's own row (with ca_privacy_v2 the timed hide's says it; its switch's row says Visible).
    const main = container.querySelector('[data-setting="share_privacy.main_timed"]') ?? container.querySelector('[data-setting="share_privacy.main"]');
    expect(main).toHaveTextContent("Shown in screen shares");
  });

  it("the main window is hidden for a while from the app's own menu, which goes away by itself; Custom… asks in a window", async () => {
    respond("privacy_status", makePrivacyStatus({ mainHide: null }));
    respond("privacy_main_hide", makePrivacyStatus());
    page();
    await act(flushAsync);
    const button = () => screen.getByRole("button", { name: "Hide from screen shares" });
    fireEvent.click(button());
    const menu = screen.getByRole("menu", { name: "Hide from screen shares" });
    expect(within(menu).getAllByRole("menuitem").map((i) => i.textContent)).toEqual(["15 min", "1 hour", "Until tomorrow", "Until I turn it off", "Custom…"]);
    expect(menu.closest("[data-setting]"), "over the page, not inside the row").toBeNull();
    fireEvent.keyDown(within(menu).getAllByRole("menuitem")[0]!, { key: "Escape" });
    expect(screen.queryByRole("menu")).toBeNull();
    fireEvent.click(button());
    fireEvent.pointerDown(document.body);
    expect(screen.queryByRole("menu")).toBeNull();
    fireEvent.click(button());
    fireEvent.click(screen.getByRole("menuitem", { name: "1 hour" }));
    await act(flushAsync);
    fireEvent.click(button());
    fireEvent.click(screen.getByRole("menuitem", { name: "Custom…" }));
    const box = within(screen.getByRole("dialog", { name: "Hide from screen shares" }));
    fireEvent.change(box.getByRole("spinbutton", { name: "How long" }), { target: { value: "0" } });
    expect(box.getByRole("alert")).toHaveTextContent("Choose between 1 minute and 7 days.");
    expect(box.getByRole("button", { name: "Hide" })).toBeDisabled();
    fireEvent.change(box.getByRole("spinbutton", { name: "How long" }), { target: { value: "90" } });
    fireEvent.click(box.getByRole("button", { name: "Hide" }));
    await act(flushAsync);
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(callsOf("privacy_main_hide").map((c) => c.choice)).toEqual([{ kind: "hour1" }, { kind: "custom", minutes: 90 }]);
  });

  it("a status line's fix: Open System Settings or Hide again", async () => {
    respond("privacy_status", makePrivacyStatus({ platform: "macos", lines: [{ warning: true, text: "Screen Recording is off for EchoLedger.", fix: "open_settings" }] }));
    respond("open_privacy_settings", null);
    page();
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: OPEN_SYSTEM_SETTINGS }));
    expect(callsOf("open_privacy_settings")).toEqual([{ kind: "screen" }]);
  });

  it("on a Mac: each installed meeting app with what is known about it, Zoom's one setting opened in place, and the one-window switch", async () => {
    respond("privacy_status", makePrivacyStatus({ platform: "macos", zoomInstalled: true, apps: MAC_APPS }));
    page();
    await act(flushAsync);
    const app = (name: string) => screen.queryByText(name)?.closest("li");
    expect(app("Zoom")).toHaveTextContent("ZoomVersion 7.1.9Hidden");
    expect(app("Meet")).toHaveTextContent("Share a tab");
    expect(app("Teams"), "not installed").toBeUndefined();
    expect(screen.getByText("Chrome 142.0"), "Meet's result is kept for Chrome's version").toBeInTheDocument();
    expect(screen.queryByTestId("zoom-steps")).toBeNull();
    const zoom = screen.getByRole("button", { name: "Set up Zoom" });
    expect(zoom).toHaveAttribute("aria-expanded", "false");
    fireEvent.click(zoom);
    expect(screen.getByTestId("zoom-steps")).toHaveTextContent("Settings › Share Screen › Advanced and set Screen capture mode to Advanced capture with window filtering");
    expect(zoom).toHaveAttribute("aria-expanded", "true");
    // What the switch does, true whether it is on or off: off, the windows leave the screen (privacy/watch.rs).
    const one = screen.getByRole("switch", { name: "I share one window or a tab" });
    expect(one.closest("li")).toHaveTextContent("With this on, EchoLedger stays on screen even when you share your whole screen.");
    expect(screen.queryByText(setting("share_privacy.one_window").description!)).toBeNull();
  });

  it("on a Mac in Urdu: what is known about a meeting app is said in Urdu, not in the core's English", async () => {
    await setLanguage("ur", { root: false });
    try {
      const apps = [...MAC_APPS.slice(0, 1), { ...MAC_APPS[1], version: "26.1" }, MAC_APPS[2]];
      respond("privacy_status", makePrivacyStatus({ platform: "macos", apps }));
      page();
      await act(flushAsync);
      const app = (name: string) => screen.getByText(name).closest("li")!;
      expect(app("Zoom")).toHaveTextContent("چھپا ہوا");
      expect(app("Teams")).toHaveTextContent("ابھی جانچا نہیں گیا");
      expect(app("Meet")).toHaveTextContent("ایک ٹیب شیئر کریں");
      expect(document.body.textContent).not.toMatch(/hidden|not checked|share a tab|With this on/i);
    } finally {
      resetLanguageForTests();
    }
  });

  it("Hide now, and the demo counted down here; Show in screen share waits while hiding is off", async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    try {
      respond("privacy_status", makePrivacyStatus({ demoSecondsLeft: 120 }));
      respond("privacy_set_hidden", null);
      page();
      await act(flushAsync);
      expect(screen.getByRole("button", { name: "Hide from screen share again" })).toHaveAccessibleDescription("2 min left");
      await act(async () => { vi.advanceTimersByTime(61_000); });
      expect(screen.getByRole("button", { name: "Hide from screen share again" })).toHaveAccessibleDescription("1 min left");
      fireEvent.click(screen.getByRole("button", { name: "Hide now" }));
      expect(callsOf("privacy_set_hidden")).toEqual([{ hidden: true }]);
    } finally {
      vi.useRealTimers();
    }
    cleanup();
    respond("privacy_status", makePrivacyStatus({ hiding: "off" }));
    const { container } = page(makeSettings({ hideFromSharing: "off" }));
    await act(flushAsync);
    expect(screen.getByRole("button", { name: "Show Live Translate for 10 min" })).toBeDisabled();
    // With ca_privacy_v2 Live Translate follows the account's switch, which says it.
    if (runHas("ca_privacy_v2")) expect(within(container.querySelector<HTMLElement>('[data-setting="share_privacy.calls"]')!).getByRole("switch")).not.toBeChecked();
    else expect(screen.getByText("Shows in your screen shares and screenshots")).toBeInTheDocument();
  });

  it("no Show while the sharing bar is on screen, with the tray's words; Show again once the bar went", async () => {
    respond("privacy_status", makePrivacyStatus({ platform: "macos", hiddenForShare: true, barOnScreen: true }));
    page();
    await act(flushAsync);
    expect(screen.getByTestId("back-after-share")).toHaveTextContent(HIDDEN_WHILE_SHARING);
    expect(screen.queryByRole("button", { name: "Show EchoLedger windows" })).toBeNull();
    respond("privacy_status", makePrivacyStatus({ platform: "macos", hiddenForShare: true, barOnScreen: false }));
    respond("privacy_set_hidden", null);
    await act(async () => emitEvent("privacy:changed", null));
    fireEvent.click(await screen.findByRole("button", { name: "Show EchoLedger windows" }));
    expect(callsOf("privacy_set_hidden")).toEqual([{ hidden: false }]);
    expect(screen.queryByTestId("back-after-share")).toBeNull();
  });

  it("moves to the other display only when something is open, and says why a move didn't happen", async () => {
    respond("privacy_status", makePrivacyStatus({ displays: 2, floatingOpen: false }));
    page();
    await act(flushAsync);
    expect(screen.getByRole("button", { name: "Move to the other display" })).toBeDisabled();
    expect(screen.getByRole("button", { name: "Move to the other display" })).toHaveAccessibleDescription("Nothing open to move");
    cleanup();
    respond("privacy_status", makePrivacyStatus({ displays: 2, floatingOpen: true }));
    fail("privacy_move_to_other_display", "Only one display is connected now.");
    page();
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "Move to the other display" }));
    await act(flushAsync);
    expect(screen.getByRole("alert")).toHaveTextContent("Only one display is connected now.");
  });

  it("Copy diagnostics copies and says so", async () => {
    respond("privacy_status", makePrivacyStatus());
    respond("privacy_diagnostics", "hiding=all badge=private");
    const writeText = vi.fn(async () => undefined);
    Object.assign(navigator, { clipboard: { writeText } });
    page();
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "Copy diagnostics" }));
    await act(flushAsync);
    expect(writeText).toHaveBeenCalledWith("hiding=all badge=private");
    expect(screen.getByRole("button", { name: "Copy diagnostics" })).toHaveAccessibleDescription("Copied");
  });

  it("names the floating windows the way people know them, in every hiding choice", async () => {
    const internal = /\b(pill|bubble|overlay|chip|popup|toast)s?\b|Share Check|Hide all|Hide cards/i;
    for (const hiding of ["all", "floating", "off"] as const) {
      cleanup();
      respond("privacy_status", makePrivacyStatus({ platform: "macos", hiding, hiddenForShare: true }));
      page(makeSettings({ hideFromSharing: hiding }));
      await act(flushAsync);
      expect(screen.getByTestId("share-privacy").textContent ?? "", hiding).not.toMatch(internal);
    }
  });
});

describe("Settings' search offers the page's own rows, all of them and nothing else", () => {
  // Computers on which every row that depends on the computer shows.
  const COMPUTERS: PrivacyStatus[] = [
    makePrivacyStatus({ platform: "macos", zoomInstalled: true, apps: MAC_APPS, displays: 2, floatingOpen: true }),
    makePrivacyStatus({ platform: "windows", oldWindows: true, displays: 2, floatingOpen: true }),
  ];
  const LAYOUTS = [
    ["the old layout", SharePrivacyPage, {}],
    ["the new design", SharePrivacyPageV2, { rail: true, settingsV2: true }],
  ] as const;

  it.each(LAYOUTS.flatMap(([layout, Page, settings]) => [false, true].map((privacyV2) => [layout, privacyV2 ? "with" : "without", Page, { ...settings, privacyV2 }] as const)))(
    "%s, %s ca_privacy_v2", async (_layout, _with, Page, asked) => {
      respondShareSwitches(asked.privacyV2);
      for (const status of COMPUTERS) {
        respond("privacy_status", status);
        const { container, unmount } = render(<div className="el-root"><Page settings={makeSettings()} patch={async () => true} onCheck={() => undefined} /></div>);
        await act(flushAsync);
        const available = settingsAvailability({ platform: status.platform, account: null, entitlements: null, role: null, ...asked });
        const offered = SETTINGS.filter((e) => e.page === "share_privacy" && available(e)).map((e) => e.id);
        const rows = Array.from(container.querySelectorAll<HTMLElement>("[data-setting]"), (row) => row.dataset.setting!);
        expect(offered.filter((id) => !rows.includes(id)), `${status.platform}: found by search, not on the page`).toEqual([]);
        expect(rows.filter((id) => !offered.includes(id)), `${status.platform}: on the page, not found by search`).toEqual([]);
        unmount();
      }
    });
});

describe("the page promises no more than the last check saw", () => {
  // The pages before ca_privacy_v2. With it each window's line is the core's, which follows the same check
  // (src/components/privacyV2.test.tsx).
  keepsFlagsAsSet(["ca_privacy_v2"]);

  const OLD = [/people see your other apps/i, /not EchoLedger\./, /notes stay on your screen/i, /keeps its windows out of screen shares in Zoom/i,
    /invisible/i, /undetectable/i, /only you can see/i,
    // The opening sentence never assumes the check passed: a visible or black-box result follows it.
    /checks .* that it works/];
  const hidings = ["all", "floating", "off"] as const;
  const badges = ["private", "visible", "not_checked", "black_box"] as const;
  it.each(hidings.flatMap((hiding) => badges.map((badge) => [hiding, badge] as const)))("hiding %s, badge %s: today's page, onboarding and the v2 page", async (hiding, badge) => {
    expect(SHARE_PRIVACY_INTRO).toBe("Live words (Live Assist, captions, translation) are hidden from screen shares. To show one, use its own window's menu.");
    // One sentence for what EchoLedger does; what the last check saw is said once, in its own sentence.
    expect(SHARE_PRIVACY_INTRO).not.toMatch(/last check/i);
    const settings = makeSettings({ hideFromSharing: hiding });
    const pages: [string, () => ReactElement][] = [
      ["today's page", () => <SharePrivacyPage settings={settings} patch={async () => true} onCheck={() => undefined} />],
      ["onboarding", () => <OnboardingShareCheck platform="macos" />],
      ["the v2 page", () => <div className="el-root"><SharePrivacyPageV2 settings={settings} patch={async () => true} onCheck={() => undefined} /></div>],
    ];
    const said = {
      visible: "The last check saw the live words in the screen share.",
      not_checked: "not checked yet",
      black_box: "The last check saw a black box where the live words are.",
      private: "The last check saw the live words hidden from the screen share.",
    }[badge];
    for (const [name, make] of pages) {
      respond("privacy_status", makePrivacyStatus({ badge, hiding, platform: "macos" }));
      const { unmount } = render(make());
      await act(flushAsync);
      const text = document.body.textContent ?? "";
      for (const old of OLD) expect(text, `${name}: ${old}`).not.toMatch(old);
      // Since FIX-01 "floating" (v1.8.1's choice) reads as hidden, like "all": no main-window line of its own.
      expect(text, name).not.toContain("The main window is visible in screen share");
      if (name === "onboarding") {
        // Onboarding's first lines: what is hidden, and what the last check saw (never with Live Translate shown).
        expect(text, name).toContain(SHARE_PRIVACY_INTRO);
        if (hiding !== "off") expect(text, `${name}: ${badge}`).toContain(said);
      } else {
        // The pages (the visual review): one lead line; the last check is the Check row's value only.
        expect(text, name).toContain("What others see when you share your screen.");
        expect(text, name).not.toContain(SHARE_PRIVACY_INTRO);
        expect(text, `${name}: ${badge}`).not.toContain(said);
      }
      // Never another result than the badge's.
      for (const [other, sentence] of Object.entries(LAST_CHECK_SENTENCE)) if (other !== badge) expect(text, `${name}: ${badge}, not ${other}`).not.toContain(sentence);
      unmount();
    }
  });
});

describe("Check screen-share privacy v2", () => {
  const check = () => render(<div className="el-root"><ShareCheckPageV2 /></div>);

  it("what you see next to what others see, and the plain line, after a pass; one main button", async () => {
    respond("privacy_status", makePrivacyStatus({ platform: "macos", system: "macOS 27.3" }));
    respond("share_check_run", view());
    respond("share_check_card", null);
    check();
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "Check now" }));
    await act(flushAsync);
    expect(screen.getByRole("status")).toHaveTextContent("Hidden in this check. Each meeting app captures differently on a Mac: test yours below. Checked on macOS 27.3, today.");
    expect(screen.getByText("What you see")).toBeInTheDocument();
    expect(screen.getByAltText("Your screen as a screen share captured it")).toHaveAttribute("src", PICTURE);
    expect(callsOf("share_check_run")).toEqual([{ why: "asked" }]);
    expect(document.querySelectorAll(".el-button--primary")).toHaveLength(1);
    expect(screen.getByRole("button", { name: "Check again" })).toBeInTheDocument();
  });

  it("a missing permission before any run and after one, with Open System Settings; a failed capture with Try again", async () => {
    respond("privacy_status", makePrivacyStatus({ platform: "macos", permission: false }));
    respond("open_privacy_settings", null);
    check();
    await act(flushAsync);
    fireEvent.click(within(screen.getByTestId("permission-first")).getByRole("button", { name: OPEN_SYSTEM_SETTINGS }));
    expect(callsOf("open_privacy_settings")).toEqual([{ kind: "screen" }]);
    cleanup();
    respond("privacy_status", makePrivacyStatus({ platform: "macos", permission: true }));
    respond("share_check_run", view({ result: "error", reason: "capture_failed", picture: null, testArea: null, controlArea: null }));
    check();
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "Check now" }));
    await act(flushAsync);
    expect(screen.getByRole("button", { name: "Try again" })).toBeInTheDocument();
    expect(screen.queryByText("What others see")).toBeNull();
  });

  it("keeps Check now off while an automatic run is on", async () => {
    respond("privacy_status", makePrivacyStatus({ checkRunning: true }));
    check();
    await act(flushAsync);
    expect(screen.getByRole("button", { name: "Checking…" })).toBeDisabled();
  });

  it("asks per meeting app on a Mac and keeps the answer; Cancel leaves no answer", async () => {
    respond("privacy_status", makePrivacyStatus({ platform: "macos", apps: [
      { app: "zoom", name: "Zoom", version: "7.1.9", state: "not_checked", line: "Zoom: not checked", needsTest: true },
      { app: "meet", name: "Meet", version: "142.0", state: "share_tab", line: "Meet: share a tab", needsTest: true },
    ] }));
    respond("share_check_card", null);
    respond("share_check_answer", makePrivacyStatus({ platform: "macos" }));
    check();
    await act(flushAsync);
    expect(screen.getByText("Chrome 142.0")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Test Zoom" }));
    await act(flushAsync);
    const question = screen.getByText(/A test card is on your screen now/);
    await waitFor(() => expect(question).toHaveFocus());
    expect(screen.getByText(GUIDED_ALONE)).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Cancel" }));
    expect(callsOf("share_check_answer")).toEqual([]);
    fireEvent.click(screen.getByRole("button", { name: "Test Zoom" }));
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "I can't see it" }));
    await act(flushAsync);
    expect(callsOf("share_check_answer")).toEqual([{ meetingApp: "zoom", visible: false }]);
    expect(callsOf("share_check_card")).toEqual([{ open: true }, { open: false }, { open: true }]);
  });

  it("an app tested before says Test again, and its name holds those words in order with the app's (WCAG 2.5.3)", async () => {
    respond("privacy_status", makePrivacyStatus({ platform: "macos", apps: [
      { app: "zoom", name: "Zoom", version: "7.1.9", state: "hidden", line: "Zoom: hidden", needsTest: false },
    ] }));
    check();
    await act(flushAsync);
    const again = screen.getByRole("button", { name: "Test again for Zoom" });
    expect(again).toHaveTextContent(/^Test again$/);
  });
});

/** Parity: every control today's pages show, in each state, is on the v2 pages. */
describe("parity with today's Screen-share privacy pages", () => {
  const settings = makeSettings();
  const patch = async () => true;
  type State = { name: string; status: PrivacyStatus; today: () => ReactElement; v2: () => ReactElement; run?: ShareCheckView; guided?: boolean;
    map?: Record<string, [ControlRole | "password", string | RegExp]> };
  // With ca_privacy_v2 neither page has Live Translate's own choice: it follows the account's switch.
  const liveTranslate: State["map"] = runHas("ca_privacy_v2") ? {} : { "combobox: Live Translate": ["combobox", /^Live Translate/] };
  const pageMap: State["map"] = {
    ...liveTranslate,
    "combobox: On this Windows version": ["combobox", /^On this Windows version/],
  };
  const STATES: State[] = [
    { name: "Windows, older, two displays", status: makePrivacyStatus({ platform: "windows", oldWindows: true, displays: 2, floatingOpen: true }),
      today: () => <SharePrivacyPage settings={settings} patch={patch} onCheck={() => undefined} />, v2: () => <SharePrivacyPageV2 settings={settings} patch={patch} onCheck={() => undefined} />,
      map: { ...pageMap, "button: Check screen-share privacyHidden, today": ["button", "Check screen-share privacy"], "button: Move to the other displayThen share your main display": ["button", "Move to the other display"] } },
    { name: "Mac with Zoom, the demo running, a line with its fix", status: makePrivacyStatus({ platform: "macos", zoomInstalled: true, apps: MAC_APPS, demoSecondsLeft: 300,
      lines: [{ warning: true, text: "Something changed a flag.", fix: "hide_again" }] }),
      today: () => <SharePrivacyPage settings={settings} patch={patch} onCheck={() => undefined} />, v2: () => <SharePrivacyPageV2 settings={settings} patch={patch} onCheck={() => undefined} />,
      map: { ...liveTranslate, "button: Check screen-share privacyHidden, today": ["button", "Check screen-share privacy"], "button: Set up Zoom1 setting": ["button", "Set up Zoom"],
        "button: Hide from screen share again5 min left": ["button", "Hide from screen share again"] } },
    { name: "Check, Mac, after a run", status: makePrivacyStatus({ platform: "macos", apps: [{ app: "zoom", name: "Zoom", version: "7.1.9", state: "not_checked", line: "Zoom: not checked", needsTest: true }] }),
      run: view(), today: () => <ShareCheckPage />, v2: () => <ShareCheckPageV2 />, map: { "button: Test": ["button", "Test Zoom"] } },
    { name: "Check, Mac, testing with the phone", status: makePrivacyStatus({ platform: "macos", apps: [{ app: "zoom", name: "Zoom", version: "7.1.9", state: "not_checked", line: "Zoom: not checked", needsTest: true }] }),
      guided: true, today: () => <ShareCheckPage />, v2: () => <ShareCheckPageV2 /> },
  ];

  const into = async (state: State) => {
    await act(flushAsync);
    if (state.run) {
      fireEvent.click(screen.getByRole("button", { name: "Check now" }));
      await act(flushAsync);
    }
    if (state.guided) {
      fireEvent.click(screen.getAllByRole("button", { name: /^Test/ })[0]);
      await act(flushAsync);
    }
  };

  it.each(STATES.map((s) => [s.name, s] as const))("%s", async (_, state) => {
    respond("privacy_status", state.status);
    respond("share_check_card", null);
    if (state.run) respond("share_check_run", state.run);
    const first = render(state.today());
    await into(state);
    const today = [...collectControls(new Set())];
    first.unmount();
    expect(today.length).toBeGreaterThan(0);
    render(<div className="el-root">{state.v2()}</div>);
    await into(state);
    const missing = today.filter((control) => {
      const [role, name] = state.map?.[control] ?? [control.split(": ")[0] as ControlRole, control.slice(control.indexOf(": ") + 2)];
      return findControls(role, name).length === 0;
    });
    expect(missing).toEqual([]);
    expect(stale(today, Object.keys(state.map ?? {}))).toEqual([]);
  });
});
