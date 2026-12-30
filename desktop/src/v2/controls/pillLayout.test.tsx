import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { callsOf, emitEvent, resetTauriMock, respondAll } from "../../test/tauri";
import { RecordingPill, pillLabel, type PillActions, type PillModel } from "./RecordingPill";
import { resetLanguageForTests, setLanguage } from "../../i18n";
import UR from "../../i18n/ur.json";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const CALL: PillModel = {
  elapsed: "1:40", name: "Muneeb · WhatsApp", paused: false, captions: false, language: "Auto", screens: { on: true, count: 2 }, call: true,
  shortcuts: { stop: "⌘⌥⇧R", capture: "⌘⌥⇧M", captions: "⌘⇧Space" },
};
const NOTE: PillModel = { ...CALL, name: "Voice note", call: false, screens: null };
const actions = (): PillActions => ({
  onCaptions: vi.fn(), onPause: vi.fn(), onStop: vi.fn(), onScreens: vi.fn(), onCapture: vi.fn(), onLanguage: vi.fn(), onChoice: vi.fn(),
  onAutoSlides: vi.fn(),
});
const open = () => fireEvent.click(screen.getByRole("button", { name: /Show the controls$/ }));
const buttonNames = () => [...document.querySelectorAll("#el-pill-controls button")].map((b) => b.getAttribute("aria-label"));
const items = (menu: HTMLElement) => [...menu.querySelectorAll("[role^=menuitem]")].map((i) => i.textContent?.replace(/\s+/g, " ").trim());

describe("one layout for every recording", () => {
  beforeEach(() => resetTauriMock());

  it("names who and where: the person, then the app; a voice note or a recording otherwise", () => {
    expect(pillLabel({ callerName: "Muneeb", sourceApp: "whatsapp", mode: "call" })).toBe("Muneeb · WhatsApp");
    expect(pillLabel({ callerName: null, sourceApp: "google_meet", mode: "call" })).toBe("Google Meet");
    expect(pillLabel({ callerName: "  ", sourceApp: "zoom", mode: "call" })).toBe("Zoom");
    expect(pillLabel({ callerName: null, sourceApp: "voice_note", mode: "mic_note" })).toBe("Voice note");
    expect(pillLabel({ callerName: null, sourceApp: "other", mode: "call" })).toBe("Recording");
    expect(pillLabel({ callerName: null, sourceApp: null, mode: "call" })).toBe("Recording");
  });

  it("collapsed: the dot, the time in the app's font with even figures, and the name", () => {
    render(<RecordingPill model={CALL} actions={actions()} />);
    const summary = screen.getByRole("button", { name: /Show the controls$/ });
    expect(summary).toHaveTextContent("1:40Muneeb · WhatsApp");
    const time = summary.querySelector(".el-pill__time")!;
    expect(time).toHaveTextContent("1:40");
    expect(time.classList.contains("el-num"), "not the monospace number style").toBe(false);
    expect(document.getElementById("el-pill-controls")).toBeNull();
  });

  it("a call opens to Pause, Stop, Captions, Screens, Capture screen and More, each with its name and shortcut; no grey dot or Auto", () => {
    render(<RecordingPill model={CALL} actions={actions()} />);
    open();
    // SCR-01: the screens button turns them on or off for the recording.
    expect(buttonNames()).toEqual(["Pause recording", "Stop and save", "Turn captions on", "Turn screens off", "Capture screen now", "More"]);
    expect(screen.getByRole("button", { name: "Stop and save" })).toHaveAttribute("data-tip", "Stop and save (⌘⌥⇧R)");
    expect(screen.getByRole("button", { name: "Capture screen now" })).toHaveAttribute("data-tip", "Capture screen now (⌘⌥⇧M)");
    expect(screen.getByRole("button", { name: "Turn captions on" })).toHaveAttribute("data-tip", "Turn captions on (⌘⇧Space)");
    expect(screen.getByRole("button", { name: "Pause recording" })).toHaveAttribute("data-tip", "Pause recording");
    expect(screen.getByRole("button", { name: "More" })).toHaveAttribute("data-tip", "More");
    // Our own tooltip: a window that never takes focus may never show a title.
    expect(document.querySelectorAll("#el-pill-controls [title]")).toHaveLength(0);
    expect(screen.queryByRole("button", { name: /^Language/ }), "no Auto chip").toBeNull();
    expect(document.querySelectorAll("#el-pill-controls button[disabled]"), "no greyed button").toHaveLength(0);
  });

  it("a control's name and key show in the pill's own tooltip while the pointer or the keyboard is on it", () => {
    render(<RecordingPill model={CALL} actions={actions()} />);
    open();
    const stop = screen.getByRole("button", { name: "Stop and save" });
    expect(screen.queryByRole("tooltip")).toBeNull();
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    try {
      fireEvent.pointerEnter(stop);
      expect(screen.queryByRole("tooltip"), "after the app's tooltip delay").toBeNull();
      act(() => {
        vi.advanceTimersByTime(500);
      });
    } finally {
      vi.useRealTimers();
    }
    expect(screen.getByRole("tooltip")).toHaveTextContent("Stop and save (⌘⌥⇧R)");
    expect(stop).toHaveAttribute("aria-describedby", screen.getByRole("tooltip").id);
    fireEvent.pointerLeave(stop);
    expect(screen.queryByRole("tooltip")).toBeNull();
    fireEvent.focus(screen.getByRole("button", { name: "Capture screen now" }));
    expect(screen.getByRole("tooltip")).toHaveTextContent("Capture screen now (⌘⌥⇧M)");
  });

  it("a click shows no tooltip, and Stop's goes with its button when the pill says Saving…", () => {
    const { rerender } = render(<RecordingPill model={CALL} actions={actions()} />);
    open();
    const stop = screen.getByRole("button", { name: "Stop and save" });
    fireEvent.pointerDown(stop);
    fireEvent.focus(stop);
    fireEvent.click(stop);
    expect(screen.queryByRole("tooltip"), "a press focuses the button too: no tooltip for it").toBeNull();
    fireEvent.blur(stop);
    fireEvent.focus(stop);
    expect(screen.getByRole("tooltip"), "the keyboard's focus").toHaveTextContent("Stop and save");
    rerender(<RecordingPill model={{ ...CALL, saving: true }} actions={actions()} />);
    expect(screen.queryByRole("button", { name: "Stop and save" })).toBeNull();
    expect(screen.queryByRole("tooltip"), "gone with its button").toBeNull();
    rerender(<RecordingPill model={CALL} actions={actions()} />);
    expect(screen.queryByRole("tooltip"), "never back on its own").toBeNull();
  });

  it("collapsed it reads the dot, the time and the name, with no dot between the time and the name", () => {
    render(<RecordingPill model={CALL} actions={actions()} />);
    const summary = document.querySelector(".el-pill__summary")!;
    expect(summary.querySelector(".el-pill__sep")).toBeNull();
    expect(summary).toHaveTextContent(/^1:40\s*Muneeb · WhatsApp$/);
  });

  it("while it saves, the pill's face says Saving… to a screen reader too", () => {
    render(<RecordingPill model={{ ...CALL, saving: true }} actions={actions()} />);
    expect(screen.getByRole("button", { name: /^Saving…/ })).toBeInTheDocument();
  });

  it("the call's choice: a radio dot marks the one that will happen, the person's own setting until they choose", () => {
    const dots = (menu: HTMLElement) => ["Transcribe this call", "Save audio only"].map((name) => {
      const item = within(menu).getByRole("menuitemradio", { name });
      return [item.getAttribute("aria-checked"), !!item.querySelector(".el-pill-menu__radio--on"), !!item.querySelector(".el-pill-menu__radio")];
    });
    const { unmount } = render(<RecordingPill model={{ ...CALL, choice: null, defaultChoice: "audio" }} actions={actions()} />);
    open();
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    expect(dots(screen.getByRole("menu")), "Save audio only, from the setting").toEqual([["false", false, true], ["true", true, true]]);
    unmount();
    render(<RecordingPill model={{ ...CALL, choice: "transcribe", defaultChoice: "audio" }} actions={actions()} />);
    open();
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    expect(dots(screen.getByRole("menu")), "the person's choice").toEqual([["true", true, true], ["false", false, true]]);
  });

  it("the chosen choice is bold in the menu's own accent with its ◉, readable in both themes: never the window's accent on the always-dark menu", () => {
    // The window's accent in the light theme is dark teal: 2.3:1 on the menu's dark grey. The menu's accent is the same
    // in both themes (docs/v2/pill.md: role.hud).
    const style = document.createElement("style");
    style.textContent = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "../styles/v2.css"), "utf8");
    document.head.appendChild(style);
    const words = (item: HTMLElement) => [getComputedStyle(item).color, getComputedStyle(item).fontWeight];
    try {
      render(<RecordingPill model={{ ...CALL, choice: "transcribe", defaultChoice: "audio", shareHide: "hour1" }} actions={actions()} />);
      open();
      fireEvent.click(screen.getByRole("button", { name: "More" }));
      const menu = screen.getByRole("menu");
      const [chosen, other] = ["Transcribe this call", "Save audio only"].map((name) => within(menu).getByRole("menuitemradio", { name }));
      expect(chosen).toHaveAttribute("aria-checked", "true");
      expect(words(chosen), "the chosen one").toEqual(["var(--el-role-hud-accent)", "var(--el-text-body-strong-weight)"]);
      expect(getComputedStyle(other).color, "the other one").toBe("var(--el-role-hud-text)");
      expect(getComputedStyle(chosen.querySelector(".el-pill-menu__mark")!).color, "its ◉").toBe("var(--el-role-hud-accent)");
      // A ticked switch keeps the menu's own words: only its tick says it is on.
      const ticked = within(menu).getByRole("menuitemcheckbox", { name: "Capture slides automatically" });
      expect(ticked).toHaveAttribute("aria-checked", "true");
      expect(getComputedStyle(ticked).color).toBe("var(--el-role-hud-text)");
      // Hide from screen shares' times are a choice too: the one in force the same way.
      fireEvent.click(within(menu).getByRole("menuitem", { name: "Hide from screen shares" }));
      const times = screen.getByRole("menu", { name: "Hide from screen shares" });
      const hour = within(times).getByRole("menuitemradio", { name: "For 1 hour" });
      expect(hour).toHaveAttribute("aria-checked", "true");
      expect(words(hour), "the time in force").toEqual(["var(--el-role-hud-accent)", "var(--el-text-body-strong-weight)"]);
    } finally {
      style.remove();
    }
  });

  it("a problem is one calm line in place of the name, and Retry sits beside it while the pill is closed too", () => {
    const a = { ...actions(), onRetry: vi.fn() };
    render(<RecordingPill model={{ ...CALL, problem: { text: "Couldn't pause", retry: true } }} actions={a} />);
    const summary = screen.getByRole("button", { name: /Show the controls$/ });
    // Beside Retry the line has the time's room (the time stays in its name for a screen reader).
    expect(summary).toHaveTextContent(/^Couldn't pause$/);
    expect(summary).toHaveAccessibleName(/^Recording 1:40, Couldn't pause\./);
    expect(summary).not.toHaveTextContent("Muneeb");
    expect(summary.querySelector(".el-pill__name")).toHaveClass("el-pill__name--problem");
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(a.onRetry).toHaveBeenCalledTimes(1);
    expect(summary, "Retry is not a press on the pill").toHaveAttribute("aria-expanded", "false");
  });

  it("a problem the app deals with on its own is said with no button", () => {
    render(<RecordingPill model={{ ...CALL, problem: { text: "No microphone: recording the other side only.", retry: false } }} actions={actions()} />);
    expect(screen.getByRole("button", { name: /Show the controls$/ })).toHaveTextContent("No microphone: recording the other side only.");
    expect(screen.queryByRole("button", { name: "Try again" })).toBeNull();
  });

  it("a voice note opens to Pause, Stop and More only", () => {
    render(<RecordingPill model={NOTE} actions={actions()} />);
    open();
    expect(buttonNames()).toEqual(["Pause recording", "Stop and save", "More"]);
  });

  it("every control does what its name says", () => {
    respondAll({ privacy_hide_all: undefined, privacy_move_to_other_display: undefined, privacy_open_check: undefined });
    const a = actions();
    render(<RecordingPill model={CALL} actions={a} />);
    open();
    fireEvent.click(screen.getByRole("button", { name: "Pause recording" }));
    fireEvent.click(screen.getByRole("button", { name: "Stop and save" }));
    fireEvent.click(screen.getByRole("button", { name: "Turn captions on" }));
    fireEvent.click(screen.getByRole("button", { name: "Capture screen now" }));
    expect([a.onPause, a.onStop, a.onCaptions, a.onCapture].map((f) => (f as ReturnType<typeof vi.fn>).mock.calls.length)).toEqual([1, 1, 1, 1]);
  });

  it("More holds the call's choice, captions, screen capture, screen shares and, last and red, Stop and delete", () => {
    respondAll({ privacy_hide_all: undefined, privacy_move_to_other_display: undefined, privacy_open_check: undefined });
    const a = actions();
    render(<RecordingPill model={{ ...CALL, choice: "transcribe" }} actions={a} />);
    open();
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    const menu = screen.getByRole("menu");
    expect(items(menu)).toEqual([
      "Transcribe this call", "Save audio only",
      "Show captions", "Capture screen now ⌘⌥⇧M", "Capture slides automatically",
      "Hide from screen shares ›",
      "Stop and delete",
    ]);
    expect(within(menu).getByRole("menuitemradio", { name: "Transcribe this call" })).toHaveAttribute("aria-checked", "true");
    expect(within(menu).getByRole("menuitemcheckbox", { name: "Show captions" })).toHaveAttribute("aria-checked", "false");
    expect(within(menu).getByRole("menuitemcheckbox", { name: "Capture slides automatically" })).toHaveAttribute("aria-checked", "true");
    const last = [...menu.querySelectorAll("[role^=menuitem]")].at(-1)!;
    expect(last).toHaveTextContent("Stop and delete");
    expect(last).toHaveClass("el-pill-menu__item--danger");
    // For this meeting's app (MOM-01b), never the recording's pause of screens.
    fireEvent.click(within(menu).getByRole("menuitemcheckbox", { name: "Capture slides automatically" }));
    expect(a.onAutoSlides).toHaveBeenCalledWith(false);
    expect(a.onScreens).not.toHaveBeenCalled();
  });

  it("More shows the Live Assist card again while its session runs with the card hidden, and only then (PILL-06)", () => {
    respondAll({ privacy_hide_all: undefined, privacy_move_to_other_display: undefined, privacy_open_check: undefined });
    const a = { ...actions(), onShowAssist: vi.fn() };
    const { unmount } = render(<RecordingPill model={CALL} actions={a} />);
    open();
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    expect(items(screen.getByRole("menu"))).not.toContain("Show Live Assist card");
    unmount();
    render(<RecordingPill model={{ ...CALL, assistHidden: true }} actions={a} />);
    open();
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    const menu = screen.getByRole("menu");
    expect(items(menu).slice(2, 4)).toEqual(["Show captions", "Show Live Assist card"]);
    fireEvent.click(within(menu).getByRole("menuitem", { name: "Show Live Assist card" }));
    expect(a.onShowAssist).toHaveBeenCalledTimes(1);
  });

  it("Hide from screen shares offers the menus' times in place of its list, the one in force ticked, and the way back", () => {
    respondAll({ privacy_open_check: undefined });
    const a = { ...actions(), onHideFromShares: vi.fn() };
    render(<RecordingPill model={CALL} actions={a} />);
    open();
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Hide from screen shares" }));
    const menu = screen.getByRole("menu", { name: "Hide from screen shares" });
    expect(within(menu).queryAllByRole("menu"), "no menu inside a menu").toHaveLength(0);
    expect(items(menu)).toEqual(["‹Hide from screen shares", "For 15 minutes", "For 1 hour", "Until I quit", "Until I turn it off", "Check what a share shows…"]);
    // What it hides: the main window; the pill itself always shows in a share. A screen reader hears it with the menu.
    expect(within(menu).getByText("The main window. These controls always show.")).toBeInTheDocument();
    expect(menu).toHaveAccessibleDescription("The main window. These controls always show.");
    const back = within(menu).getByRole("menuitem", { name: "Hide from screen shares: back to More" });
    expect(back, "the sub-menu's heading, in the secondary colour").toHaveClass("el-pill-menu__heading");
    expect(within(menu).getAllByRole("menuitemradio").map((i) => i.getAttribute("aria-checked"))).toEqual(["false", "false", "false", "false"]);
    fireEvent.click(within(menu).getByRole("menuitemradio", { name: "For 1 hour" }));
    expect(a.onHideFromShares.mock.calls).toEqual([[{ kind: "hour1" }]]);
    expect(callsOf("privacy_hide_all"), "never the main window's own commands").toHaveLength(0);
  });

  it("V23-11: with ca_privacy_v2 it is Show in screen shares, the four windows' own switches, a closed one greyed", () => {
    const a = { ...actions(), onShareWindow: vi.fn() };
    const shareWindows = { line: "Unticked windows are private", windows: [
      { which: "main" as const, shown: false, open: true, held: true }, { which: "pill" as const, shown: false, open: true, held: true },
      { which: "captions" as const, shown: true, open: true, held: true }, { which: "card" as const, shown: false, open: false, held: true },
    ] };
    render(<RecordingPill model={{ ...CALL, shareWindows }} actions={a} />);
    open();
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Show in screen shares" }));
    const menu = screen.getByRole("menu", { name: "Show in screen shares" });
    expect(items(menu)).toEqual(["‹Show in screen shares", "Main window", "Recording controls", "Captions", "Live Assist card", "Check what a share shows…"], "without ca_names, as the tray says it");
    expect(within(menu).getAllByRole("menuitemcheckbox").map((i) => i.getAttribute("aria-checked"))).toEqual(["false", "false", "true", "false"]);
    expect(within(menu).getByText("Unticked windows are private")).toBeInTheDocument();
    fireEvent.click(within(menu).getByRole("menuitemcheckbox", { name: "Captions" }));
    expect(a.onShareWindow.mock.calls).toEqual([["captions", false]]);
    // A closed window can't be picked.
    expect(within(menu).getByRole("menuitemcheckbox", { name: "Live Assist card" })).toHaveAttribute("aria-disabled", "true");
    cleanup();
    render(<RecordingPill model={{ ...CALL, shareWindows: { ...shareWindows, names: true } }} actions={a} />);
    open();
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Show in screen shares" }));
    expect(within(screen.getByRole("menu", { name: "Show in screen shares" })).getByRole("menuitemcheckbox", { name: "Assistant card" })).toBeInTheDocument();
  });

  it("More always opens on its own list, even when it opens again while it is still closing", () => {
    render(<RecordingPill model={CALL} actions={actions()} />);
    open();
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Hide from screen shares" }));
    expect(screen.getByRole("menu", { name: "Hide from screen shares" })).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    expect(screen.getByRole("menu", { name: "More" })).toBeInTheDocument();
    expect(screen.getByRole("menuitem", { name: "Hide from screen shares" })).toBeInTheDocument();
  });

  it("while the main window is hidden from screen shares its time is ticked, with Stop hiding", () => {
    const a = { ...actions(), onHideFromShares: vi.fn() };
    render(<RecordingPill model={{ ...CALL, shareHide: "until_off" }} actions={a} />);
    open();
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Hide from screen shares" }));
    const menu = screen.getByRole("menu", { name: "Hide from screen shares" });
    const on = within(menu).getByRole("menuitemradio", { name: "Until I turn it off" });
    expect(on).toHaveAttribute("aria-checked", "true");
    expect(on.querySelector(".el-pill-menu__mark svg"), "a ✓, not colour alone").not.toBeNull();
    fireEvent.click(within(menu).getByRole("menuitem", { name: "Stop hiding" }));
    expect(a.onHideFromShares.mock.calls).toEqual([[null]]);
  });

  it("a voice note's More: Transcribe or Save audio only, and Stop and delete", () => {
    const a = actions();
    render(<RecordingPill model={NOTE} actions={a} />);
    open();
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    expect(items(screen.getByRole("menu")), "a note is not a call: Transcribe, and Stop and delete last as for a call").toEqual(["Transcribe", "Save audio only", "Stop and delete"]);
    fireEvent.click(screen.getByRole("menuitemradio", { name: "Save audio only" }));
    expect((a.onChoice as ReturnType<typeof vi.fn>).mock.calls).toEqual([["audio"]]);
  });

  it("paused: an amber dot and the word Paused, never a grey dot", () => {
    render(<RecordingPill model={{ ...CALL, paused: true }} actions={actions()} />);
    const summary = screen.getByRole("button", { name: /Show the controls$/ });
    expect(summary).toHaveTextContent("Paused");
    expect(summary.querySelector(".el-pill__dot")).toHaveClass("el-pill__dot--paused");
    expect(summary.querySelector(".el-status--idle"), "the grey dot").toBeNull();
    open();
    expect(screen.getByRole("button", { name: "Resume recording" })).toBeInTheDocument();
  });
});

describe("the pill in its window", () => {
  it("is never wider than its window: with the controls open, the name or a problem line with Retry gives way first", () => {
    // Pictures caught "Couldn't pause · Retry" with the controls open running past both sides of the 352 px window.
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "styles", "v2.css"), "utf8");
    expect(css).toContain(".el-pill-stack > .el-pill { max-inline-size: 100%; }");
    expect(css).toContain(".el-pill__summary { min-inline-size: 0; }");
    expect(css).toMatch(/\.el-pill__name \{[^}]*min-inline-size: 0;[^}]*text-overflow: ellipsis;/);
    expect(css, "the controls never squeeze").toMatch(/\.el-pill__controls \{ flex: none;/);
    expect(css, "nor Retry").toMatch(/\.el-pill__retry \{ flex: none;/);
    expect(css, "nor the time").toContain(".el-pill__time { flex: none; }");
  });
});

describe("the buttons never move under the pointer", () => {
  beforeEach(() => resetTauriMock());

  /** Lays the pill out as in its 352 px window (jsdom lays nothing out): the pill's box, the window's around it. */
  const laidOut = (pill: { left: number; right: number }) => vi.spyOn(HTMLElement.prototype, "getBoundingClientRect").mockImplementation(function (this: HTMLElement) {
    const { left, right } = this.classList.contains("el-pill") ? pill : { left: 0, right: 352 };
    return { x: left, y: 0, top: 0, left, bottom: 40, right, width: right - left, height: 40, toJSON: () => ({}) } as DOMRect;
  });
  const inWindow = (ui: React.ReactElement) => render(<div className="pill-root" style={{ padding: "4px" }}>{ui}</div>);
  const pill = () => screen.getByTestId("recording-pill-v2");

  it("with the controls open, the pill keeps its buttons' end where it was whatever comes in the name's place", () => {
    const rect = laidOut({ left: 90, right: 262 });
    try {
      const { rerender } = inWindow(<RecordingPill model={NOTE} actions={actions()} />);
      expect(pill().style.marginInlineEnd, "closed: placed as before").toBe("");
      open();
      // 352 - 4 (the window's padding) - 262.
      expect(pill().style.marginInlineEnd).toBe("86px");
      expect(pill().style.alignSelf).toBe("flex-end");
      expect(pill().style.maxInlineSize, "never past the window's other side: the line gives way first").toBe("calc(100% - 86px)");
      expect(pill().parentElement).toHaveClass("el-pill-stack--held");
      // What took Stop to More's place on a Mac: the core's line in place of the name, while the pointer was on the pill.
      rect.mockImplementation(() => ({ x: 40, y: 0, top: 0, left: 40, bottom: 40, right: 312, width: 272, height: 40, toJSON: () => ({}) }) as DOMRect);
      for (const model of [
        { ...NOTE, problem: { text: "No microphone: recording the other side only.", retry: false } },
        { ...NOTE, paused: true },
        { ...NOTE, problem: { text: "Couldn't pause", retry: true } },
      ]) {
        rerender(<div className="pill-root" style={{ padding: "4px" }}><RecordingPill model={model} actions={actions()} /></div>);
        expect(pill().style.marginInlineEnd, JSON.stringify(model)).toBe("86px");
      }
      // Closed, it is placed as before; opened again, its end is taken anew.
      fireEvent.keyDown(window, { key: "Escape" });
      expect(pill().style.marginInlineEnd).toBe("");
      expect(pill().parentElement).not.toHaveClass("el-pill-stack--held");
    } finally {
      rect.mockRestore();
    }
  });

  /** The pill closed at `closed`, and where it would be drawn open (centred, before it is held). */
  const opening = (closed: { left: number; right: number }, open: { left: number; right: number }, face = 100) =>
    vi.spyOn(HTMLElement.prototype, "getBoundingClientRect").mockImplementation(function (this: HTMLElement) {
      const isOpen = !!document.getElementById("el-pill-controls");
      const { left, right } = this.classList.contains("el-pill") ? (isOpen ? open : closed)
        : this.classList.contains("el-pill__summary") ? { left: 0, right: face } : { left: 0, right: 352 };
      return { x: left, y: 0, top: 0, left, bottom: 40, right, width: right - left, height: 40, toJSON: () => ({}) } as DOMRect;
    });

  it("a click on the closed pill opens it with its face where it was: the controls grow towards its end, never under the pointer", () => {
    // A click on the middle of the closed pill once opened it outwards and put Pause under the pointer: a second click paused.
    const rect = opening({ left: 130, right: 222 }, { left: 90, right: 262 });
    try {
      inWindow(<RecordingPill model={NOTE} actions={actions()} />);
      open();
      // Its start stays at 130 (126 into the window's 344): 344 - 126 - 172 from the end.
      expect(pill().style.marginInlineEnd).toBe("46px");
    } finally {
      rect.mockRestore();
    }
  });

  it("near the window's end it grows towards the middle instead, never past the window", () => {
    const rect = opening({ left: 256, right: 348 }, { left: 176, right: 348 });
    try {
      inWindow(<RecordingPill model={NOTE} actions={actions()} />);
      open();
      expect(pill().style.marginInlineEnd).toBe("0px");
    } finally {
      rect.mockRestore();
    }
  });

  it("Retry never comes where the face was: it goes before it, and the face keeps its width while the controls show", () => {
    // A click on the face after "Couldn't stop" must not stop the recording again.
    const rect = opening({ left: 90, right: 262 }, { left: 90, right: 262 }, 120);
    try {
      const { rerender } = inWindow(<RecordingPill model={NOTE} actions={actions()} />);
      open();
      const face = screen.getByRole("button", { name: /Hide the controls$|Keep the controls open$/ });
      expect(face.style.minInlineSize, "the face's width when they opened").toBe("120px");
      rerender(<div className="pill-root" style={{ padding: "4px" }}><RecordingPill model={{ ...NOTE, problem: { text: "Couldn't stop", retry: true } }} actions={actions()} /></div>);
      const retry = screen.getByRole("button", { name: /Try again/ });
      expect(retry.compareDocumentPosition(face) & Node.DOCUMENT_POSITION_FOLLOWING, "Retry ahead of the face").toBeTruthy();
      expect(face.style.minInlineSize).toBe("120px");
    } finally {
      rect.mockRestore();
    }
  });

  it("a Stop that fails leaves the pill where it was: Saving… holds its place, then the controls come back with Retry before the face", () => {
    const rect = opening({ left: 90, right: 262 }, { left: 90, right: 262 }, 120);
    try {
      const { rerender } = inWindow(<RecordingPill model={NOTE} actions={actions()} />);
      open();
      const held = { end: pill().style.marginInlineEnd, width: pill().style.minInlineSize };
      expect(held).toEqual({ end: "86px", width: "172px" });
      rerender(<div className="pill-root" style={{ padding: "4px" }}><RecordingPill model={{ ...NOTE, saving: true }} actions={actions()} /></div>);
      expect(document.getElementById("el-pill-controls"), "nothing to press while it saves").toBeNull();
      expect({ end: pill().style.marginInlineEnd, width: pill().style.minInlineSize }, "Saving… in the same place, as wide").toEqual(held);
      rerender(<div className="pill-root" style={{ padding: "4px" }}><RecordingPill model={{ ...NOTE, problem: { text: "Couldn't stop", retry: true } }} actions={actions()} /></div>);
      expect(document.getElementById("el-pill-controls"), "the controls are back where they were").not.toBeNull();
      expect({ end: pill().style.marginInlineEnd, width: pill().style.minInlineSize }).toEqual(held);
    } finally {
      rect.mockRestore();
    }
  });

  it("a failed control's line is read whole: the time steps aside for it, and the pill's tooltip says it all", () => {
    render(<RecordingPill model={{ ...CALL, problem: { text: "Couldn't stop", retry: true } }} actions={actions()} />);
    const face = document.querySelector<HTMLElement>(".el-pill__summary")!;
    expect(face.querySelector(".el-pill__time"), "no time beside Retry's line").toBeNull();
    expect(face).toHaveTextContent("Couldn't stop");
    expect(face).toHaveAttribute("data-tip", "Couldn't stop");
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    try {
      fireEvent.pointerEnter(face);
      act(() => {
        vi.advanceTimersByTime(500);
      });
    } finally {
      vi.useRealTimers();
    }
    expect(screen.getByRole("tooltip")).toHaveTextContent("Couldn't stop");
    // A line with no Retry keeps the time.
    render(<RecordingPill model={{ ...CALL, problem: { text: "Not hearing the other side", retry: false } }} actions={actions()} />);
    expect(document.querySelectorAll(".el-pill__time")).toHaveLength(1);
  });

  it("in Urdu a failed control says it in Urdu in the Urdu face, and Retry is named in Urdu; the pill keeps its left-to-right order", async () => {
    const ur = UR as Record<string, string>;
    resetLanguageForTests(ur);
    try {
      await act(async () => { await setLanguage("ur", { root: false }); });
      for (const line of ["Couldn't pause", "Couldn't stop", "Couldn't delete", "Couldn't keep your choice", "Captions didn't change", "Couldn't hide the pill",
        "Couldn't bookmark", "Couldn't change the language", "Couldn't capture the screen", "Live Assist didn't start", "Couldn't hide from screen shares"]) {
        expect(ur[line], line).toMatch(/[\u0600-\u06FF]/);
      }
      render(<RecordingPill model={{ ...NOTE, problem: { text: "Couldn't stop", retry: true } }} actions={actions()} />);
      const name = document.querySelector(".el-pill__name--problem")!;
      expect(name).toHaveTextContent(ur["Couldn't stop"]);
      expect(name).toHaveAttribute("lang", "ur");
      expect(document.querySelector(".el-pill__summary")).toHaveAttribute("data-tip", ur["Couldn't stop"]);
      // A round button: its name (and tooltip) in Urdu, so it fits beside a call's controls in Urdu too.
      const retry = screen.getByRole("button", { name: ur["Try again"] });
      expect(retry).toHaveClass("el-pill__retry");
      expect(retry).toHaveAttribute("data-tip", ur["Try again"]);
    } finally {
      resetLanguageForTests();
    }
  });

  it("the tooltip says the button's name now: Resume once Pause was pressed under the pointer", () => {
    const { rerender } = render(<RecordingPill model={NOTE} actions={actions()} />);
    open();
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    try {
      fireEvent.pointerEnter(screen.getByRole("button", { name: "Pause recording" }));
      act(() => {
        vi.advanceTimersByTime(500);
      });
    } finally {
      vi.useRealTimers();
    }
    expect(screen.getByRole("tooltip")).toHaveTextContent("Pause recording");
    rerender(<RecordingPill model={{ ...NOTE, paused: true }} actions={actions()} />);
    expect(screen.getByRole("tooltip")).toHaveTextContent("Resume recording");
  });

  it("right to left, the buttons' end is the pill's left", () => {
    const rect = laidOut({ left: 70, right: 250 });
    const html = document.documentElement;
    try {
      html.dir = "rtl";
      inWindow(<RecordingPill model={NOTE} actions={actions()} />);
      open();
      expect(pill().style.marginInlineEnd).toBe("66px");
    } finally {
      html.removeAttribute("dir");
      rect.mockRestore();
    }
  });

  it("the stack takes the window's width only while held, and only what it shows takes the pointer (leaving them is leaving the pill)", () => {
    const style = document.createElement("style");
    style.textContent = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "../styles/v2.css"), "utf8");
    document.head.appendChild(style);
    try {
      inWindow(<RecordingPill model={NOTE} actions={actions()} />);
      const stack = () => pill().parentElement!;
      expect(getComputedStyle(stack()).pointerEvents).not.toBe("none");
      open();
      expect(getComputedStyle(stack()).alignSelf).toBe("stretch");
      expect(getComputedStyle(stack()).pointerEvents).toBe("none");
      expect(getComputedStyle(pill()).pointerEvents).toBe("auto");
    } finally {
      style.remove();
    }
  });
});

describe("the Live Assist button on a call's pill", () => {
  // Owner report: on an auto-recorded WhatsApp call only the captions showed; nothing on the screen said how to get Live
  // Assist. Now the pill says it, in one click, for the whole call.
  beforeEach(() => resetTauriMock());
  const LIVE: PillModel = { ...CALL, assistButton: true };
  const assist = () => screen.getByRole("button", { name: "Live Assist" });
  const order = () => [...screen.getByTestId("recording-pill-v2").children].map((el) =>
    el.classList.contains("el-pill__summary") ? "face" : el.classList.contains("el-pill__assist") ? "assist" : el.id === "el-pill-controls" ? "controls" : null).filter(Boolean);

  it("shows its headset (never a sparkle) and its name on the closed pill; one click is Live Assist, with nothing to open first", () => {
    const a = { ...actions(), onAssist: vi.fn() };
    render(<RecordingPill model={LIVE} actions={a} />);
    expect(assist()).toHaveTextContent("Live Assist");
    expect(assist().querySelector('svg path[d^="M3 11h3a2 2"]'), "its headset, with either name").not.toBeNull();
    expect(assist()).toHaveAttribute("data-tip", "Get help on this call");
    fireEvent.click(assist());
    expect(a.onAssist).toHaveBeenCalledTimes(1);
    expect(document.getElementById("el-pill-controls"), "the controls did not have to open").toBeNull();
  });

  it("while it shows, a hover never opens the controls: a pointer crossing the face to reach it finds it, never Stop", () => {
    // Crossing the face for more than 300 ms opened the controls, and Stop came where Live Assist was.
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    try {
      const a = { ...actions(), onAssist: vi.fn() };
      render(<RecordingPill model={LIVE} actions={a} />);
      const stack = screen.getByTestId("recording-pill-v2").parentElement!;
      const face = document.querySelector<HTMLElement>(".el-pill__summary")!;
      fireEvent.pointerEnter(stack);
      fireEvent.pointerEnter(face);
      act(() => { vi.advanceTimersByTime(2_000); });
      expect(document.getElementById("el-pill-controls"), "crossing the face opens nothing").toBeNull();
      // Off the button onto the pill's padding and back: no timer either.
      fireEvent.pointerLeave(assist(), { relatedTarget: stack });
      fireEvent.pointerEnter(stack);
      act(() => { vi.advanceTimersByTime(2_000); });
      expect(document.getElementById("el-pill-controls")).toBeNull();
      fireEvent.click(assist());
      expect(a.onAssist).toHaveBeenCalledTimes(1);
      expect(a.onStop, "never Stop").not.toHaveBeenCalled();
    } finally {
      vi.useRealTimers();
    }
  });

  it("the controls open on a click of the face, in the button's place, the face where it was; More offers Live Assist meanwhile", async () => {
    const { rerender } = render(<RecordingPill model={{ ...LIVE, assistHelp: true }} actions={{ ...actions(), onAssistNow: vi.fn() }} />);
    expect(order()).toEqual(["face", "assist"]);
    open();
    expect(order(), "the controls in its place, the face where it was").toEqual(["face", "controls"]);
    expect(buttonNames(), "the controls are as they were").toEqual(["Pause recording", "Stop and save", "Turn captions on", "Turn screens off", "Capture screen now", "More"]);
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    expect(items(screen.getByRole("menu")), "Live Assist from More while the controls show").toContain("Get help on this call");
    // Closed again, a hover of the face still opens nothing while the button shows.
    fireEvent.keyDown(window, { key: "Escape" });
    rerender(<RecordingPill model={LIVE} actions={actions()} />);
    expect(order()).toEqual(["face", "assist"]);
    await act(async () => { await emitEvent("pill:pointer", true); });
    expect(document.getElementById("el-pill-controls")).toBeNull();
  });

  /** Each device line as the pill gets it (PillApp: the core's `device` → the kind), and what the face says for it. */
  const DEVICE_LINES = [
    { line: "Not hearing the other side", kind: "no_sound" as const, word: "No sound", icon: "sound" },
    { line: "No sound is coming in. Check the microphone.", kind: "mic" as const, word: "Check mic", icon: "mic" },
    { line: "No microphone: recording the other side only.", kind: "mic" as const, word: "Check mic", icon: "mic" },
    { line: "Your microphone gives no sound: your voice is not recorded. Choose your real microphone in Settings.", kind: "mic" as const, word: "Check mic", icon: "mic" },
    { line: "No computer sound: recording your voice only.", kind: "no_sound" as const, word: "No sound", icon: "sound" },
    { line: "No sound devices: nothing is recorded until one returns.", kind: "no_sound" as const, word: "No sound", icon: "sound" },
    { line: "No sound is coming in from this computer.", kind: "no_sound" as const, word: "No sound", icon: "sound" },
  ];
  /** The icon's first path: the speaker's, or the microphone's slash. */
  const iconOf = (el: Element) => (el.querySelector("svg path")?.getAttribute("d")?.startsWith("M11 4.702") ? "sound" : "mic");
  const shown = () => document.querySelector<HTMLElement>(".el-pill__summary .el-pill__status:not(.el-pill__sizer)");

  it("what the recording misses is a short status that fits whole with its icon: the microphone's lines say Check mic, every other No sound", () => {
    // "Not hearing the other side" cut to "Not hea…" in a face held at its width; then every device line said Check mic.
    const { rerender } = render(<RecordingPill model={LIVE} actions={actions()} />);
    const face = () => document.querySelector<HTMLElement>(".el-pill__summary")!;
    expect(shown(), "the name while nothing is missing").toBeNull();
    for (const { line, kind, word, icon } of DEVICE_LINES) {
      rerender(<RecordingPill model={{ ...LIVE, problem: { text: line, detail: line, retry: false, kind } }} actions={actions()} />);
      expect(shown()!.textContent, line).toBe(word);
      expect(iconOf(shown()!), line).toBe(icon);
      expect(face(), "the whole line is its tooltip").toHaveAttribute("data-tip", line);
      expect(face().getAttribute("aria-label"), "and its name").toContain(line);
      expect(face().textContent).not.toMatch(/…$/);
      expect(order()).toEqual(["face", "assist"]);
      expect(screen.queryByTestId("pill-problem")).toBeNull();
    }
  });

  it("in Urdu the storage says the phone's words, its tooltip too", async () => {
    const ur = UR as Record<string, string>;
    resetLanguageForTests(ur);
    try {
      await act(async () => { await setLanguage("ur", { root: false }); });
      render(<RecordingPill model={{ ...LIVE, storage: "urgent" }} actions={actions()} />);
      const storage = screen.getByTestId("pill-storage");
      expect(storage.textContent).toBe(ur["Storage almost full"]);
      expect(storage).toHaveAttribute("title", ur["Storage almost full"]);
    } finally {
      resetLanguageForTests();
    }
  });

  it("in Urdu each status is Urdu, whole, in the Urdu face", async () => {
    const ur = UR as Record<string, string>;
    resetLanguageForTests(ur);
    try {
      await act(async () => { await setLanguage("ur", { root: false }); });
      for (const { line, kind, word, icon } of DEVICE_LINES) {
        expect(ur[word], word).toMatch(/^[\u0600-\u06FF ]+$/);
        const { unmount } = render(<RecordingPill model={{ ...LIVE, problem: { text: line, retry: false, kind } }} actions={actions()} />);
        expect(shown()!.textContent, line).toBe(ur[word]);
        expect(iconOf(shown()!)).toBe(icon);
        expect(shown()!.querySelector("[lang=ur]")).not.toBeNull();
        unmount();
      }
    } finally {
      resetLanguageForTests();
    }
  });

  it("the name, a status, the storage, a kept screen and a word from the core share one place sized by the widest: the button never moves", async () => {
    // A kept screen's mark, the storage chip and "Voice note saved" each changed the face's width beside the button.
    const { rerender } = render(<RecordingPill model={LIVE} actions={actions()} />);
    const slot = () => document.querySelector(".el-pill__summary .el-pill__slot")!;
    const sizers = () => [...slot().querySelectorAll("[aria-hidden=true].el-pill__sizer")].map((el) => el.textContent);
    const all = sizers();
    expect(all).toEqual(["No sound", "Check mic", "Didn't work", "Storage almost full", "Storage full", "Voice note saved", "Recording saved"]);
    const before = () => [...document.querySelectorAll(".el-pill__summary > *")].map((el) => el.className);
    const parts = before();
    for (const [what, model] of [
      ["storage", { ...LIVE, storage: "urgent" as const }],
      ["notice", { ...LIVE, notice: "Voice note saved" }],
    ] as const) {
      rerender(<RecordingPill model={model} actions={actions()} />);
      expect(sizers(), what).toEqual(all);
      expect(before(), `${what}: the face's parts are as they were (dot, time, one place)`).toEqual(parts);
      expect(slot().querySelectorAll(".el-pill__status:not(.el-pill__sizer), .el-pill__name"), what).toHaveLength(1);
      expect(order()).toEqual(["face", "assist"]);
    }
    expect(screen.getByTestId("pill-notice")).toHaveTextContent("Voice note saved");
    rerender(<RecordingPill model={{ ...LIVE, storage: "full" }} actions={actions()} />);
    expect(screen.getByTestId("pill-storage")).toHaveTextContent("Storage full");
    expect(screen.getByTestId("pill-storage")).toHaveAttribute("title", "Storage full");
    // The storage words are the same on both apps (STO-C): "Storage almost full", never a word of the pill's own.
    rerender(<RecordingPill model={{ ...LIVE, storage: "urgent" }} actions={actions()} />);
    expect(screen.getByTestId("pill-storage").textContent).toBe("Storage almost full");
    // A kept screen: its camera and count in the same place for a moment.
    rerender(<RecordingPill model={LIVE} actions={actions()} />);
    await act(async () => { await emitEvent("screens:captured", { count: 3 }); });
    expect(slot().contains(screen.getByTestId("pill-shot")), "inside the one place").toBe(true);
    expect(sizers()).toEqual(all);
    expect(before()).toEqual(parts);
  });

  it("in Urdu the row's Try again says it at the message's size and weight, in the same Urdu face", async () => {
    const ur = UR as Record<string, string>;
    resetLanguageForTests(ur);
    try {
      await act(async () => { await setLanguage("ur", { root: false }); });
      render(<RecordingPill model={{ ...LIVE, problem: { text: "Live Assist didn't start", retry: true, click: true } }} actions={actions()} />);
      const again = within(screen.getByTestId("pill-problem")).getByRole("button", { name: ur["Try again"] });
      expect(again).toHaveAttribute("lang", "ur");
      const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "styles", "v2.css"), "utf8");
      expect(css).toMatch(/\n\.el-pill-problem > \.el-button \{ font-size: inherit; font-weight: inherit; \}/);
      expect(css).toMatch(/\n\.el-pill-problem \.el-pill-warning__text:lang\(ur\), \.el-pill-problem > \.el-button:lang\(ur\) \{ font-family: "EL Urdu Line", var\(--el-component-pill-text-urdu-font\); line-height: var\(--el-component-pill-text-urdu-line\); \}/);
    } finally {
      resetLanguageForTests();
    }
  });

  it("the row's Try again is the pill's action, not more of the sentence: its teal, its hover fill, a gap and a hairline before it; in Urdu never bold", () => {
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "styles", "v2.css"), "utf8");
    // A selector's last rule (the colours come after the warning row's own).
    const at = (selector: string) => {
      const i = css.lastIndexOf(`\n${selector} {`);
      expect(i, selector).toBeGreaterThan(-1);
      return { i, body: css.slice(i, css.indexOf("}", i)) };
    };
    // After the warning row's own button colour (the pill's text), so the teal is what it says.
    const plain = at(":is(.el-pill-warning, .el-pill-banner) .el-button");
    const action = at(".el-pill-problem > .el-button");
    expect(action.i).toBeGreaterThan(plain.i);
    expect(action.body).toMatch(/color: var\(--el-role-hud-accent\)/);
    expect(action.body).toMatch(/margin-inline-start: var\(--el-space-8\)/);
    expect(action.body).toMatch(/position: relative/);
    const line = at(".el-pill-problem > .el-button::before").body;
    expect(line).toMatch(/content: ""/);
    expect(line).toMatch(/border-inline-start: var\(--el-border-hairline\) solid var\(--el-role-hud-separator\)/);
    expect(at(".el-pill-problem > .el-button:hover:not(:disabled)").body).toMatch(/background: var\(--el-role-hud-hover\)/);
    expect(at(".el-pill-problem > .el-button:lang(ur)").body).toMatch(/font-weight: var\(--el-component-pill-text-urdu-weight\)/);
    // Its size stays the message's.
    expect(css).toMatch(/\n\.el-pill-problem > \.el-button \{ font-size: inherit; font-weight: inherit; \}/);
  });

  it("a failed control is one short row under the pill with Retry; with a warning there, the warning keeps the one row", () => {
    const a = { ...actions(), onRetry: vi.fn() };
    const failed = { text: "Live Assist didn't start", retry: true, click: true };
    const { rerender } = render(<RecordingPill model={{ ...LIVE, problem: failed }} actions={a} />);
    const face = () => document.querySelector<HTMLElement>(".el-pill__summary")!;
    const row = screen.getByTestId("pill-problem");
    expect(row).toHaveTextContent(failed.text);
    expect(row, "one line, not the stacked warning").not.toHaveClass("el-pill-warning--stacked");
    expect(screen.getByTestId("recording-pill-v2").contains(row), "outside the pill").toBe(false);
    expect(face(), "the face says the name").toHaveTextContent("Muneeb · WhatsApp");
    expect(screen.getByTestId("recording-pill-v2").querySelector(".el-pill__retry"), "no Retry before the face").toBeNull();
    fireEvent.click(within(row).getByRole("button", { name: "Try again" }));
    expect(a.onRetry).toHaveBeenCalledTimes(1);
    // A refusal a press again won't change (the plan's): the same row, no Retry.
    rerender(<RecordingPill model={{ ...LIVE, problem: { text: "Live Assist is in the Pro plan.", retry: false, click: true } }} actions={a} />);
    expect(screen.getByTestId("pill-problem")).toHaveTextContent("Live Assist is in the Pro plan.");
    expect(within(screen.getByTestId("pill-problem")).queryByRole("button", { name: "Try again" })).toBeNull();
    // Both: the other side not recorded (its two buttons) and a failed control. One row under the pill, the warning's.
    const warning = { text: "Other side not recorded", sentence: "The other side isn't being recorded.", notRecorded: true };
    rerender(<RecordingPill model={{ ...LIVE, problem: failed, warning }} actions={a} />);
    expect(screen.queryByTestId("pill-problem")).toBeNull();
    expect(screen.getAllByRole("alert")).toHaveLength(1);
    expect(within(screen.getByTestId("missing-permission")).getByRole("button", { name: "Open System Settings" })).toBeInTheDocument();
    expect(face().querySelector(".el-pill__status:not(.el-pill__sizer)"), "the failure in the face meanwhile, as a short status").toHaveTextContent("Didn't work");
    expect(face()).toHaveAttribute("data-tip", failed.text);
    // More's menu, the start banner or the reminder under the pill: the row gives way to them, the failure in the face.
    rerender(<RecordingPill model={{ ...LIVE, problem: failed, assistHelp: true }} actions={{ ...a, onAssistNow: vi.fn() }} />);
    expect(screen.getByTestId("pill-problem")).toBeInTheDocument();
    open();
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    expect(screen.getByRole("menu")).toBeInTheDocument();
    expect(screen.queryByTestId("pill-problem"), "the menu has the room under the pill").toBeNull();
    fireEvent.keyDown(window, { key: "Escape" });
    for (const under of [{ banner: true }, { reminder: true }]) {
      rerender(<RecordingPill model={{ ...LIVE, problem: failed, ...under }} actions={a} />);
      expect(screen.queryByTestId("pill-problem"), JSON.stringify(under)).toBeNull();
      expect(face().querySelector(".el-pill__status:not(.el-pill__sizer)")).toHaveTextContent("Didn't work");
    }
    // Without the button a problem is in the face, Retry before it, as before.
    rerender(<RecordingPill model={{ ...CALL, problem: { text: "Couldn't stop", retry: true } }} actions={a} />);
    expect(screen.queryByTestId("pill-problem")).toBeNull();
    expect(face()).toHaveTextContent("Couldn't stop");
    expect(screen.getByTestId("recording-pill-v2").querySelector(".el-pill__retry")).not.toBeNull();
  });

  it("starting: busy, the same words and width, and a click does nothing; its tip says Starting…, never a failure (CA-A9)", () => {
    const a = { ...actions(), onAssist: vi.fn() };
    render(<RecordingPill model={{ ...LIVE, assistBusy: true }} actions={a} />);
    expect(assist()).toHaveAttribute("aria-busy", "true");
    expect(assist()).toHaveTextContent("Live Assist");
    expect(assist()).toHaveAttribute("aria-description", "Starting…");
    expect(assist()).toHaveAttribute("data-tip", "Starting…");
    fireEvent.click(assist());
    expect(a.onAssist).not.toHaveBeenCalled();
  });

  it("a running session whose words of the call are still on their way says Starting…, and a click still shows its card (CA-A9)", () => {
    const a = { ...actions(), onAssist: vi.fn() };
    render(<RecordingPill model={{ ...LIVE, assistRunning: true, assistStreamStarting: true }} actions={a} />);
    expect(assist()).toHaveAttribute("aria-description", "Starting…");
    expect(assist()).not.toHaveAttribute("aria-busy");
    fireEvent.click(assist());
    expect(a.onAssist).toHaveBeenCalledTimes(1);
  });

  it("the same words whether Live Assist runs or not (its tip says what a click does), and a warning never comes beside it", () => {
    const { rerender } = render(<RecordingPill model={LIVE} actions={actions()} />);
    const width = assist().textContent;
    rerender(<RecordingPill model={{ ...LIVE, assistRunning: true }} actions={actions()} />);
    expect(assist().textContent).toBe(width);
    expect(assist()).toHaveAttribute("data-tip", "Show Live Assist card");
    rerender(<RecordingPill model={{ ...LIVE, problem: { text: "Not hearing the other side", retry: false }, warning: { text: "Other side not recorded", sentence: "x", notRecorded: false } }} actions={actions()} />);
    expect(order(), "a problem line stays inside the face; the warning goes under the pill").toEqual(["face", "assist"]);
  });

  it("its tooltip shows while the pill is closed (the controls' only while they show)", () => {
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    try {
      render(<RecordingPill model={LIVE} actions={actions()} />);
      fireEvent.pointerEnter(assist());
      act(() => { vi.advanceTimersByTime(600); });
      expect(screen.getByRole("tooltip")).toHaveTextContent("Get help on this call");
    } finally {
      vi.useRealTimers();
    }
  });

  it("is not on a voice note, nor when Live Assist isn't on for the person, nor while it saves", () => {
    const { rerender } = render(<RecordingPill model={{ ...NOTE, assistButton: true }} actions={actions()} />);
    expect(screen.queryByRole("button", { name: "Live Assist" })).toBeNull();
    rerender(<RecordingPill model={CALL} actions={actions()} />);
    expect(screen.queryByRole("button", { name: "Live Assist" })).toBeNull();
    rerender(<RecordingPill model={{ ...LIVE, saving: true }} actions={actions()} />);
    expect(screen.queryByRole("button", { name: "Live Assist" })).toBeNull();
  });

  it("says it in Urdu in the Urdu face, the pill keeping its left-to-right order", async () => {
    const ur = UR as Record<string, string>;
    resetLanguageForTests(ur);
    try {
      await act(async () => { await setLanguage("ur", { root: false }); });
      render(<RecordingPill model={LIVE} actions={actions()} />);
      const button = screen.getByRole("button", { name: ur["Live Assist"] });
      expect(button).toHaveTextContent("لائیو اسسٹ");
      expect(button.querySelector("[lang=ur]")).not.toBeNull();
      expect(button).toHaveAttribute("data-tip", ur["Get help on this call"]);
      expect(order()).toEqual(["face", "assist"]);
    } finally {
      resetLanguageForTests();
    }
  });
});

describe("their voice following the device the call app plays on (Windows 10)", () => {
  beforeEach(() => resetTauriMock());
  const NEWS = { text: "Now using Headset (Jabra Evolve2) for their voice", name: "Headset (Jabra Evolve2)" };
  const row = () => screen.getByTestId("pill-news");
  const line = () => row().querySelector(".el-pill-news__text")!;

  it("is one quiet row under the pill: the sentence round the name, nothing to press, nothing in the pointer's way", () => {
    render(<RecordingPill model={{ ...CALL, news: NEWS }} actions={actions()} />);
    expect(row()).toHaveAttribute("role", "status");
    expect(row()).toHaveTextContent(NEWS.text);
    expect(row().hasAttribute("data-hit"), "the pointer passes through it").toBe(false);
    expect(within(row()).queryByRole("button")).toBeNull();
    expect(screen.getByTestId("recording-pill-v2").contains(row()), "under the pill, not in it").toBe(false);
    expect(document.querySelector(".el-pill__summary"), "the face as it was").toHaveTextContent("1:40Muneeb · WhatsApp");
    // The name its own isolated piece, the words round it whole: a row too short cuts the name, never the sentence.
    expect(row().hasAttribute("dir"), "the row in the page's direction").toBe(false);
    expect(line()).toHaveAttribute("dir", "ltr");
    expect(line().querySelector("bdi")).toHaveTextContent(NEWS.name);
    expect([...line().querySelectorAll(".el-pill-news__words")].map((w) => w.textContent)).toEqual(["Now using ", " for their voice"]);
  });

  it("in Urdu reads right to left, its row too (the icon at its start), the name isolated by its own element in place of the core's marks", () => {
    const text = "ان کی آواز اب \u2068Headset (Jabra Evolve2)\u2069 سے";
    render(<RecordingPill model={{ ...CALL, news: { text, name: NEWS.name } }} actions={actions()} />);
    expect(row()).toHaveAttribute("dir", "rtl");
    expect(row()).toHaveAttribute("lang", "ur");
    expect(row().firstElementChild?.tagName.toLowerCase(), "the icon first, at the right").toBe("svg");
    expect(line()).toHaveAttribute("dir", "rtl");
    expect(line()).toHaveAttribute("lang", "ur");
    expect(line().textContent).toBe("ان کی آواز اب Headset (Jabra Evolve2) سے");
    expect(line().querySelector("bdi")).toHaveTextContent(NEWS.name);
  });

  it("a line that doesn't hold its name is shown whole, in its own direction", () => {
    render(<RecordingPill model={{ ...CALL, news: { text: "Now using it for their voice", name: "Headset" } }} actions={actions()} />);
    expect(line()).toHaveTextContent("Now using it for their voice");
    expect(line()).toHaveAttribute("dir", "auto");
    expect(line().querySelector("bdi")).toBeNull();
  });

  it("gives way to anything else under the pill: a warning, a failed control's row, the start banner, the reminder, More's menu", () => {
    const a = actions();
    const warning = { text: "Other side not recorded", sentence: "The other side isn't being recorded.", notRecorded: true };
    const { rerender } = render(<RecordingPill model={{ ...CALL, news: NEWS, warning }} actions={a} />);
    expect(screen.getByTestId("missing-permission")).toBeInTheDocument();
    expect(screen.queryByTestId("pill-news")).toBeNull();
    rerender(<RecordingPill model={{ ...CALL, assistButton: true, news: NEWS, problem: { text: "Live Assist didn't start", retry: true, click: true } }} actions={a} />);
    expect(screen.getByTestId("pill-problem")).toBeInTheDocument();
    expect(screen.queryByTestId("pill-news")).toBeNull();
    for (const under of [{ banner: true }, { reminder: true }]) {
      rerender(<RecordingPill model={{ ...CALL, news: NEWS, ...under }} actions={a} />);
      expect(screen.queryByTestId("pill-news"), JSON.stringify(under)).toBeNull();
    }
    rerender(<RecordingPill model={{ ...CALL, news: NEWS }} actions={a} />);
    expect(row()).toBeInTheDocument();
    open();
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    expect(screen.getByRole("menu")).toBeInTheDocument();
    expect(screen.queryByTestId("pill-news"), "the menu has the room under the pill").toBeNull();
  });

  it("its stylesheet: the pill's dark surface, the caption's size (Urdu's in Urdu), the words never cut, the name cut first", () => {
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "styles", "v2.css"), "utf8");
    expect(css).toMatch(/\n\.el-pill, \.el-pill-menu, \.el-pill-warning, \.el-pill-banner, \.el-pill-news \{/);
    expect(css).toMatch(/\n\.el-pill-news \{[^}]*min-block-size: calc\(var\(--el-space-24\) \+ var\(--el-space-8\)\);[^}]*pointer-events: none;/);
    expect(css).toMatch(/\n\.el-pill-news__text \{[^}]*font-size: var\(--el-text-caption-size\);/);
    expect(css).toMatch(/\n\.el-pill-news__text:lang\(ur\) \{[^}]*font-size: var\(--el-text-urdu-caption-size\);/);
    expect(css).toContain("\n.el-pill-news__words { flex: none; white-space: pre; }");
    expect(css).toMatch(/\n\.el-pill-news__name \{ flex: 0 1 auto; min-inline-size: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; \}/);
  });
});

// A line that ends in an ellipsis hides what stands outside of its box, and Urdu letters do: a first ک without its arm
// is a ل, another word ("کیپشنز" read "لیپشنز"). Measured in WebKit and Chromium, a Mac's view and a Windows PC's.
describe("the room of Urdu letters in the pill", () => {
  const read = (...path: string[]) => readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", ...path), "utf8");
  const css = read("styles", "v2.css").replace(/\/\*[\s\S]*?\*\//g, ""), tokens = read("..", "tokens.css");
  const px = (name: string) => Number(new RegExp(`${name}:\\s*([\\d.]+)px;`).exec(tokens)![1]);
  /** The one rule with this selector, its tokens as numbers, and where it stands. */
  const rule = (selector: string) => {
    const at = css.indexOf(`\n${selector} {`);
    expect(at, selector).toBeGreaterThan(-1);
    expect(css.indexOf(`\n${selector} {`, at + 1), `${selector} once`).toBe(-1);
    return { at, body: css.slice(css.indexOf("{", at) + 1, css.indexOf("}", at)).replace(/var\((--[\w-]+)\)/g, (whole, name: string) => (/font/.test(name) ? whole : String(px(name)))) };
  };
  /** The room on every side, which the margin gives back: the words stay where they were. */
  const room = (body: string) => {
    const [, inside] = /(?:^|\s)padding: ([\d.]+);/.exec(body) ?? [];
    expect(body).toContain(`margin: calc(-1 * ${inside});`);
    return Number(inside);
  };
  const ROW = 2 * px("--el-space-2") + 2 * px("--el-border-hairline"), LINE = px("--el-component-pill-text-urdu-line");
  const WORDS = ".el-pill-warning:not(.el-pill-warning--stacked) .el-pill-warning__text:lang(ur), .el-pill-news__text:lang(ur)";

  it("the row under the pill: its letters reach 6.5 px past the line at most", () => {
    expect(room(rule(WORDS).body)).toBeGreaterThanOrEqual(6.5);
  });

  it("a failed control's row stands on the pill's own Urdu line, and still fits the closed window", () => {
    const { body } = rule(".el-pill-problem .el-pill-warning__text:lang(ur), .el-pill-problem > .el-button:lang(ur)");
    expect(body).toContain('font-family: "EL Urdu Line", ');
    expect(body).toContain(`line-height: ${LINE};`);
    // The pill, 4 px of the window over it and under it, the row: 84 px (overlay/mod.rs).
    expect(px("--el-space-4") + px("--el-component-pill-height-urdu") + px("--el-space-4") + LINE + ROW).toBeLessThanOrEqual(84);
  });

  it("a warning of one line is as high as the pill in Urdu, a failed control's row is not", () => {
    expect(rule(".el-pill-warning:not(.el-pill-warning--stacked, .el-pill-problem):lang(ur)").body).toContain(`min-block-size: ${px("--el-component-pill-height-urdu")};`);
  });

  it("the name on the pill, in an English window too: 7 px, and as wide as before", () => {
    const base = rule(".el-pill__slot > .el-pill__name"), urdu = rule(".el-pill__name:is(:lang(ur), :dir(rtl))");
    const inside = room(urdu.body);
    expect(inside).toBeGreaterThanOrEqual(7);
    // As strong as the pill's own width for a name, so it must come after it; the box counts its room as its width.
    expect(urdu.at).toBeGreaterThan(base.at);
    const [, wide] = /max-inline-size: calc\((\d+) \* 2\);/.exec(base.body)!;
    const [, sixtyFour, more] = /max-inline-size: calc\((\d+) \* 2 \+ (\d+)\);/.exec(urdu.body)!;
    expect(sixtyFour).toBe(wide);
    expect(Number(more)).toBe(2 * inside);
  });
});
