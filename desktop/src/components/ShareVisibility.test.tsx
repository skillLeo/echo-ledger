import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { CUSTOM_RANGE, HideDurations, MainShareControl, PinnedShareControl, ShareLine, WindowShareBadge, customMinutes, hideChoices, lineTone, mainShareValue } from "./ShareVisibility";
import { ShareDefaultNotice } from "../views/main/ShareDefaultNotice";
import { callsOf, emitEvent, flushAsync, resetTauriMock, respond } from "../test/tauri";
import { makePrivacyStatus } from "../test/fixtures";
import { resetClosedBanners } from "./StateBanner";
import type { WindowShareView } from "../lib/ipc";

vi.mock("@tauri-apps/api/core", async () => (await import("../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../test/tauri")).eventModule);

const view = (over: Partial<WindowShareView> = {}): WindowShareView => ({
  which: "card", shown: false, inCall: true, chosen: false, toggle: true, v2: true, state: "hidden", line: "private", lineWords: "Private · only you can see this",
  badge: "Hidden from screen shares", switchLabel: "Show this card in screen shares", ...over,
});

beforeEach(() => {
  resetTauriMock();
  resetClosedBanners();
  respond("privacy_status", makePrivacyStatus());
  respond("privacy_main_hide", makePrivacyStatus());
  respond("privacy_main_show", makePrivacyStatus());
  respond("share_notice_dismiss", null);
});
afterEach(cleanup);

describe("the main window's durations", () => {
  it("offers Until this call ends only while a call is detected", () => {
    expect(hideChoices(false).map((c) => c.label)).toEqual(["15 min", "1 hour", "Until tomorrow", "Until I turn it off", "Custom…"]);
    expect(hideChoices(true).map((c) => c.label)).toEqual(["Until this call ends", "15 min", "1 hour", "Until tomorrow", "Until I turn it off", "Custom…"]);
  });

  it("takes a custom time from 1 minute to 7 days", () => {
    expect(customMinutes(1, "minutes")).toBe(1);
    expect(customMinutes(7, "days")).toBe(7 * 24 * 60);
    expect(customMinutes(2, "hours")).toBe(120);
    expect(customMinutes(0, "minutes")).toBeNull();
    expect(customMinutes(8, "days")).toBeNull();
    expect(customMinutes(Number.NaN, "minutes")).toBeNull();
  });

  it("sends each choice as the core reads it", async () => {
    const expected = [{ kind: "call_ends" }, { kind: "minutes15" }, { kind: "hour1" }, { kind: "tomorrow" }, { kind: "until_off" }];
    render(<HideDurations callDetected />);
    for (const label of ["Until this call ends", "15 min", "1 hour", "Until tomorrow", "Until I turn it off"]) {
      fireEvent.click(screen.getByRole("menuitem", { name: label }));
      await act(flushAsync);
    }
    expect(callsOf("privacy_main_hide").map((c) => c.choice)).toEqual(expected);
  });

  it("Custom… sends minutes, and refuses a time outside 1 minute to 7 days before sending anything", async () => {
    render(<HideDurations callDetected={false} />);
    fireEvent.click(screen.getByRole("menuitem", { name: "Custom…" }));
    fireEvent.change(screen.getByLabelText("How long"), { target: { value: "8" } });
    fireEvent.change(screen.getByLabelText("Unit"), { target: { value: "days" } });
    fireEvent.click(screen.getByRole("button", { name: "Hide" }));
    expect(screen.getByRole("alert")).toHaveTextContent(CUSTOM_RANGE);
    expect(callsOf("privacy_main_hide")).toEqual([]);
    fireEvent.change(screen.getByLabelText("How long"), { target: { value: "90" } });
    fireEvent.change(screen.getByLabelText("Unit"), { target: { value: "minutes" } });
    fireEvent.click(screen.getByRole("button", { name: "Hide" }));
    await act(flushAsync);
    expect(callsOf("privacy_main_hide")).toEqual([{ choice: { kind: "custom", minutes: 90 } }]);
  });

  it("says shown, or hidden until when with Show now", async () => {
    expect(mainShareValue(makePrivacyStatus())).toBe("Shown in screen shares");
    const hidden = makePrivacyStatus({ mainHide: { until: { kind: "at", at_ms: 1 }, sinceMs: 0 }, mainHiddenUntil: "until 14:30" });
    expect(mainShareValue(hidden)).toBe("Hidden until 14:30");
    render(<MainShareControl status={hidden} />);
    fireEvent.click(screen.getByRole("button", { name: "Show now" }));
    await act(flushAsync);
    expect(callsOf("privacy_main_show")).toHaveLength(1);
    cleanup();
    render(<MainShareControl status={makePrivacyStatus()} />);
    fireEvent.click(screen.getByRole("button", { name: "Hide from screen shares" }));
    expect(screen.getByTestId("share-durations")).toBeInTheDocument();
  });
});

describe("PrivacyToggle (CA-A4): one switch on every window and in Settings", () => {
  it("is a real switch, on while private: a lock and Private, or an eye and Visible, read back from the system", async () => {
    respond("privacy_window_share", view());
    render(<WindowShareBadge />);
    const toggle = await screen.findByRole("switch", { name: "Hide this window from screen shares" });
    expect(toggle).toHaveAttribute("aria-checked", "true");
    expect(toggle).toHaveTextContent("Private");
    expect(toggle).toHaveAttribute("title", "Private · Show this card in screen shares");
    respond("privacy_window_share", view({ shown: true, state: "shown", line: "visible", lineWords: "Visible · others can see this in screen shares and recordings", switchLabel: "Hide this card from screen shares" }));
    await act(async () => emitEvent("privacy:changed"));
    await act(flushAsync);
    expect(screen.getByRole("switch")).toHaveAttribute("aria-checked", "false");
    expect(screen.getByRole("switch")).toHaveTextContent("Visible");
  });

  it("one press makes the window visible, another private again; nothing changes by itself", async () => {
    respond("privacy_window_share", view());
    respond("privacy_window_share_set", view({ shown: true, state: "shown", line: "visible", switchLabel: "Hide this card from screen shares" }));
    render(<WindowShareBadge />);
    const toggle = await screen.findByRole("switch");
    expect(callsOf("privacy_window_share_set")).toEqual([], "nothing changes by itself");
    fireEvent.click(toggle);
    await act(flushAsync);
    expect(callsOf("privacy_window_share_set")).toEqual([{ which: null, shown: true }]);
    expect(screen.getByRole("switch")).toHaveAttribute("aria-checked", "false");
  });

  it("is not there for a window the core offers no toggle for (the pill and the main window without ca_privacy_v2)", async () => {
    respond("privacy_window_share", view({ which: "pill", toggle: false }));
    render(<WindowShareBadge />);
    await act(flushAsync);
    expect(screen.queryByRole("switch")).toBeNull();
  });

  it("says the line in CA-A4's words and tones, with Run Share Check on a Mac never checked", async () => {
    const tones: [WindowShareView["line"], string, string][] = [
      ["private", "Private · only you can see this", "share-line--private"],
      ["visible", "Visible · others can see this in screen shares and recordings", "share-line--visible"],
      ["may_show", "Whole-screen shares may show this · share one window or a tab", "share-line--caution"],
      ["black_box", "Others see a black box here", "share-line--caution"],
      ["could_not_hide", "Couldn't keep this window private. It may show in screen shares.", "share-line--failed"],
    ];
    for (const [line, words, tone] of tones) {
      const { unmount } = render(<ShareLine view={view({ line, lineWords: words })} />);
      expect(screen.getByTestId("share-line")).toHaveTextContent(words);
      expect(screen.getByTestId("share-line")).toHaveClass(tone);
      expect(screen.queryByRole("button")).toBeNull();
      unmount();
    }
    respond("privacy_open_check", null);
    render(<ShareLine view={view({ line: "not_checked", lineWords: "Not checked on this Mac" })} />);
    fireEvent.click(screen.getByRole("button", { name: "Run Share Check" }));
    await act(flushAsync);
    expect(callsOf("privacy_open_check")).toHaveLength(1);
    expect(lineTone("not_checked")).toBe("caution");
  });

  it("in Settings is the same switch and line, by the window's name", async () => {
    respond("privacy_window_share", view({ which: "captions", switchLabel: "Show captions in screen shares" }));
    respond("privacy_window_share_set", view({ which: "captions", shown: true, state: "shown", line: "visible", switchLabel: "Hide captions from screen shares" }));
    render(<PinnedShareControl which="captions" />);
    const toggle = await screen.findByRole("switch", { name: "Hide this window from screen shares" });
    expect(callsOf("privacy_window_share")).toEqual([{ which: "captions" }]);
    expect(screen.getByTestId("share-line")).toHaveTextContent("Private · only you can see this");
    fireEvent.click(toggle);
    await act(flushAsync);
    expect(callsOf("privacy_window_share_set")).toEqual([{ which: "captions", shown: true }]);
  });
});

describe("the one-time notice", () => {
  const TEXT = "EchoLedger now shows in screen shares unless you hide it.";

  it("says it with Hide ▸, which opens the durations", async () => {
    render(<ShareDefaultNotice text={TEXT} />);
    await act(flushAsync);
    expect(screen.getByTestId("share-default-notice")).toHaveTextContent(TEXT);
    fireEvent.click(screen.getByRole("button", { name: "Hide ▸" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "1 hour" }));
    await act(flushAsync);
    expect(callsOf("privacy_main_hide")).toEqual([{ choice: { kind: "hour1" } }]);
    expect(screen.queryByTestId("share-default-notice")).toBeNull();
  });

  it("is shown once: closing it is remembered by the core, and nothing shows without it", async () => {
    render(<ShareDefaultNotice text={TEXT} />);
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: /close|dismiss/i }));
    await act(flushAsync);
    expect(callsOf("share_notice_dismiss")).toHaveLength(1);
    expect(screen.queryByTestId("share-default-notice")).toBeNull();
    cleanup();
    render(<ShareDefaultNotice text={null} />);
    expect(screen.queryByTestId("share-default-notice")).toBeNull();
  });
});
