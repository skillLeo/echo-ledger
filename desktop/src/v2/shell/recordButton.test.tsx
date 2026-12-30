// REC-01 (PLAN_BUGS_PILL 3, the owner's decision): Record at the top of the rail is one button. A press anywhere on it
// opens its menu with the first item highlighted (Enter starts it); right-click opens the same menu. A small ⌄ badge at
// its corner, part of the button and hidden from screen readers, shows it has a menu, as the web's Record does.
// Not recording: Record now ⌘N, New voice note ⇧⌘N, Import audio files… ⌘O, a line, ✓ Auto-record calls & meetings.
// While recording: Stop recording ⌘., Pause recording ⌥⌘., Capture screen now (calls and meetings), Stop and delete;
// Record now greyed. The button: an idle red dot; recording, a red square with the time under it; paused, two amber
// bars with "Paused" under them. The keys act at once without the menu; the tooltip says what a press leads to:
// "Record (⌘N)", "Stop (⌘.) or pause…", "Paused. Resume or stop…". On a Mac the menu is the system's own. Every item
// is an action of actions.json (UX-21). Home records nothing and is not in it (⌘K has Go to Home).
import { afterEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import { NavShell } from "./NavShell";
import type { Place } from "./NavRail";
import { checkMenu } from "../actions/registry";
import { listenToMenuPicks } from "../actions/menuState";
import { CORE_RUNS } from "../actions/menuBar";
import { TIP_DELAY_MS } from "../components/Tip";
import { callsOf, emitEvent, respond, resetTauriMock } from "../../test/tauri";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const props = (over: Partial<Parameters<typeof NavShell>[0]> = {}) => ({
  place: "library" as Place | null, onPlace: vi.fn(), onHome: vi.fn(), status: { kind: "ready" as const, text: "Ready to record" }, onSetupHealth: () => undefined,
  onRecord: vi.fn(), onVoiceNote: vi.fn(), onUpload: vi.fn(), callRecording: { on: true, toggle: vi.fn() }, searchKeys: "⌘K", panels: {},
  children: <p>The page</p>, ...over,
});
/** A call recording 1:40 in, capturing screens, with the pill's controls. */
const recording = (over: Partial<Parameters<typeof NavShell>[0]> = {}) => props({
  recording: true, status: { kind: "recording", text: "Recording", time: "1:40" }, onPause: vi.fn(), screensOn: true, onCapture: vi.fn(), onDiscard: vi.fn(), ...over,
});
const rail = () => within(screen.getByRole("navigation", { name: "Main" }));
const record = () => rail().getByRole("button", { name: /^Record$|^Recording/ });
const menu = () => screen.getByRole("menu", { name: "Record" });
const items = () => [...menu().querySelectorAll<HTMLElement>('[role^="menuitem"]')];
const words = () => items().map((m) => m.textContent);

describe("Record, one button and one menu (REC-01)", () => {
  afterEach(() => {
    delete document.documentElement.dataset.platform;
    resetTauriMock();
    vi.useRealTimers();
  });

  it("one button: a press anywhere opens the menu with its first item highlighted, and Enter starts it", () => {
    const p = props();
    render(<NavShell {...p} />);
    const button = rail().getByRole("button", { name: "Record" });
    expect(rail().queryByRole("button", { name: "More ways to record" })).toBeNull();
    expect(button.closest(".el-rail__record")!.querySelectorAll("button")).toHaveLength(1);
    expect(button).toHaveAttribute("aria-haspopup", "menu");
    // It opens a menu: ⌘N records without it, so the button names no keys of its own (each item says its own).
    expect(button).not.toHaveAttribute("aria-keyshortcuts");
    expect(button.closest(".el-rail__record")!.querySelector(".el-rail__label")!.textContent).toBe("Record");
    fireEvent.click(button);
    expect(p.onRecord).not.toHaveBeenCalled();
    expect(button).toHaveAttribute("aria-expanded", "true");
    expect(items()[0]).toHaveFocus();
    fireEvent.keyDown(items()[0], { key: "Enter" });
    expect(p.onRecord).toHaveBeenCalledTimes(1);
    expect(screen.queryByRole("menu")).toBeNull();
  });

  it("not recording: Record now ⌘N, New voice note ⇧⌘N, Import audio files… ⌘O, a line, the Auto-record tick; no Home", () => {
    const p = props();
    render(<NavShell {...p} />);
    fireEvent.click(record());
    expect(words()).toEqual(["Record Now⌘N", "New Voice Note⇧⌘N", "Import Audio Files…⌘O", "Auto-record Calls & Meetings"]);
    expect(menu().querySelectorAll('[role="separator"]')).toHaveLength(1);
    expect(menu().querySelector('[data-action="go.recordPage"]')).toBeNull();
    const tick = screen.getByRole("menuitemcheckbox", { name: "Auto-record Calls & Meetings" });
    expect(tick).toHaveAttribute("aria-checked", "true");
    fireEvent.click(tick);
    expect(p.callRecording.toggle).toHaveBeenCalled();
    fireEvent.click(record());
    fireEvent.click(screen.getByRole("menuitem", { name: "New Voice Note" }));
    expect(p.onVoiceNote).toHaveBeenCalled();
    fireEvent.click(record());
    fireEvent.click(screen.getByRole("menuitem", { name: "Import Audio Files…" }));
    expect(p.onUpload).toHaveBeenCalled();
  });

  it("Windows: sentence case and Ctrl keys", () => {
    render(<NavShell {...props({ searchKeys: "Ctrl+K" })} />);
    fireEvent.click(record());
    expect(words()).toEqual(["Record nowCtrl+N", "New voice noteCtrl+Shift+N", "Import audio files…Ctrl+O", "Auto-record calls & meetings"]);
    // Wide enough for "Capture screen now  Ctrl+Alt+Shift+M" on one line.
    expect(menu()).toHaveClass("el-menu--wide");
  });

  it("while recording: Stop recording first, Pause, Capture screen now, Stop and delete; Record now greyed", () => {
    const p = recording();
    render(<NavShell {...p} />);
    fireEvent.click(record());
    expect(words()).toEqual([
      "Stop Recording⌘.", "Pause Recording⌥⌘.", "Capture Screen Now⌃⌥⌘M", "Stop and Delete", "Record Now⌘N", "Import Audio Files…⌘O", "Auto-record Calls & Meetings",
    ]);
    expect(items()[0]).toHaveFocus();
    expect(screen.getByRole("menuitem", { name: "Record Now" })).toHaveAttribute("aria-disabled", "true");
    expect(screen.getByRole("menuitem", { name: "Stop and Delete" })).toHaveClass("el-menu__option--danger");
    fireEvent.keyDown(items()[0], { key: "Enter" });
    expect(p.onRecord).toHaveBeenCalledTimes(1);
    for (const [name, call] of [["Pause Recording", p.onPause], ["Capture Screen Now", p.onCapture], ["Stop and Delete", p.onDiscard]] as const) {
      fireEvent.click(record());
      fireEvent.click(screen.getByRole("menuitem", { name }));
      expect(call, name).toHaveBeenCalledTimes(1);
    }
  });

  it("Capture screen now shows the keys the person set for it (Settings › Shortcuts), as the menu bar does", () => {
    render(<NavShell {...recording({ captureKeys: "Control+Alt+Super+P" })} />);
    fireEvent.click(record());
    expect(screen.getByRole("menuitem", { name: /^Capture Screen Now/ })).toHaveTextContent("Capture Screen Now⌃⌥⌘P");
  });

  it("Capture screen now is greyed while paused, there and focusable, as Record now is while recording", () => {
    const p = recording({ paused: true });
    render(<NavShell {...p} />);
    fireEvent.click(record());
    const capture = screen.getByRole("menuitem", { name: /^Capture Screen Now/ });
    expect(capture).toHaveAttribute("aria-disabled", "true");
    fireEvent.click(capture);
    expect(p.onCapture).not.toHaveBeenCalled();
  });

  it("Capture screen now only while the recording captures screens (screensOn): a voice note, or screens off, has none", () => {
    render(<NavShell {...recording({ screensOn: false })} />);
    fireEvent.click(record());
    expect(words()).toEqual(["Stop Recording⌘.", "Pause Recording⌥⌘.", "Stop and Delete", "Record Now⌘N", "Import Audio Files…⌘O", "Auto-record Calls & Meetings"]);
  });

  it("the button: a red dot; recording, a red square with the time under it; paused, the word \"Paused\" with Resume in its menu", () => {
    const { rerender } = render(<NavShell {...props()} />);
    const group = () => rail().getByRole("button", { name: /^Record/ }).closest(".el-rail__record")!;
    expect(group().querySelector(".el-record__dot")).not.toBeNull();
    expect(group()).toHaveClass("el-rail__record--idle");
    rerender(<NavShell {...recording()} />);
    expect(rail().getByRole("button", { name: "Recording, 1:40" })).toBeInTheDocument();
    expect(group()).toHaveClass("el-rail__record--recording");
    expect(group().querySelector(".el-record__stop")).not.toBeNull();
    expect(group().querySelector(".el-rail__label")!.textContent).toBe("1:40");
    rerender(<NavShell {...recording({ paused: true })} />);
    expect(rail().getByRole("button", { name: "Recording paused, 1:40" })).toBeInTheDocument();
    expect(group()).toHaveClass("el-rail__record--paused");
    // A time that stands still looked like a running one: the word says it (the button's name keeps the time).
    expect(group().querySelector(".el-rail__label")!.textContent).toBe("Paused");
    fireEvent.click(record());
    expect(words()[1]).toBe("Resume Recording⌥⌘.");
  });

  it("its tooltip is Record (⌘N); on Windows Record (Ctrl+N)", () => {
    vi.useFakeTimers();
    const { unmount } = render(<NavShell {...props()} />);
    fireEvent.pointerEnter(record());
    act(() => vi.advanceTimersByTime(TIP_DELAY_MS));
    expect(screen.getByRole("tooltip")).toHaveTextContent("Record (⌘N)");
    unmount();
    render(<NavShell {...props({ searchKeys: "Ctrl+K" })} />);
    fireEvent.pointerEnter(record());
    act(() => vi.advanceTimersByTime(TIP_DELAY_MS));
    expect(screen.getByRole("tooltip")).toHaveTextContent("Record (Ctrl+N)");
  });

  it("while a call records its tooltip says what a press can do now, never \"Record\"; paused, how to go on", () => {
    vi.useFakeTimers();
    const tip = () => {
      fireEvent.pointerEnter(record());
      act(() => vi.advanceTimersByTime(TIP_DELAY_MS));
      return screen.getByRole("tooltip").textContent;
    };
    const mac = render(<NavShell {...recording()} />);
    expect(tip()).toBe("Stop (⌘.) or pause…");
    mac.unmount();
    const paused = render(<NavShell {...recording({ paused: true })} />);
    expect(tip()).toBe("Paused. Resume or stop…");
    paused.unmount();
    render(<NavShell {...recording({ searchKeys: "Ctrl+K" })} />);
    expect(tip()).toBe("Stop (Ctrl+.) or pause…");
  });

  it("the keys act at once, without the menu: ⌘N, ⇧⌘N, ⌘O; while recording ⌘. stops and ⌥⌘. pauses", () => {
    const p = recording({ recording: false, status: { kind: "ready", text: "Ready to record" } });
    const { rerender } = render(<NavShell {...p} />);
    fireEvent.keyDown(window, { key: "n", metaKey: true });
    expect(p.onRecord).toHaveBeenCalledTimes(1);
    fireEvent.keyDown(window, { key: "N", metaKey: true, shiftKey: true });
    expect(p.onVoiceNote).toHaveBeenCalledTimes(1);
    fireEvent.keyDown(window, { key: "o", metaKey: true });
    expect(p.onUpload).toHaveBeenCalledTimes(1);
    rerender(<NavShell {...p} recording status={{ kind: "recording", text: "Recording", time: "0:03" }} />);
    fireEvent.keyDown(window, { key: "≥", code: "Period", metaKey: true, altKey: true });
    expect(p.onPause).toHaveBeenCalledTimes(1);
    fireEvent.keyDown(window, { key: ".", metaKey: true });
    expect(p.onRecord).toHaveBeenCalledTimes(2);
    expect(screen.queryByRole("menu")).toBeNull();
  });

  it("Windows: Ctrl+Shift+. pauses though the key says '>' (its place, Period, counts); Ctrl+. stops", () => {
    const p = recording({ searchKeys: "Ctrl+K" });
    render(<NavShell {...p} />);
    fireEvent.keyDown(window, { key: ">", code: "Period", ctrlKey: true, shiftKey: true });
    expect(p.onPause).toHaveBeenCalledTimes(1);
    expect(p.onRecord).not.toHaveBeenCalled();
    fireEvent.keyDown(window, { key: ".", code: "Period", ctrlKey: true });
    expect(p.onRecord).toHaveBeenCalledTimes(1);
  });

  it("the keys do nothing behind a dialog asking something (an alertdialog)", () => {
    const p = recording({ recording: false, status: { kind: "ready", text: "Ready to record" } });
    const { rerender } = render(<NavShell {...p} />);
    const dialog = document.createElement("div");
    dialog.setAttribute("role", "alertdialog");
    document.body.append(dialog);
    fireEvent.keyDown(window, { key: "n", metaKey: true });
    fireEvent.keyDown(window, { key: "N", metaKey: true, shiftKey: true });
    fireEvent.keyDown(window, { key: "o", metaKey: true });
    rerender(<NavShell {...p} recording status={{ kind: "recording", text: "Recording", time: "0:03" }} />);
    fireEvent.keyDown(window, { key: ".", metaKey: true });
    fireEvent.keyDown(window, { key: "≥", code: "Period", metaKey: true, altKey: true });
    expect([p.onRecord, p.onVoiceNote, p.onUpload, p.onPause].map((f) => (f as ReturnType<typeof vi.fn>).mock.calls.length)).toEqual([0, 0, 0, 0]);
    dialog.remove();
    fireEvent.keyDown(window, { key: ".", metaKey: true });
    expect(p.onRecord).toHaveBeenCalledTimes(1);
  });

  it("a second ⌘. does nothing while the core still answers the first", () => {
    let answer: () => void = () => undefined;
    const p = recording({ onRecord: vi.fn(() => new Promise<void>((done) => { answer = done; })) });
    render(<NavShell {...p} />);
    fireEvent.keyDown(window, { key: ".", metaKey: true });
    fireEvent.keyDown(window, { key: ".", metaKey: true });
    fireEvent.click(record());
    fireEvent.click(screen.getByRole("menuitem", { name: "Stop Recording" }));
    expect(p.onRecord).toHaveBeenCalledTimes(1);
    act(() => answer());
  });

  it("a second press closes the menu; right-click opens the same menu; Esc closes it", () => {
    render(<NavShell {...props()} />);
    fireEvent.pointerDown(record());
    fireEvent.click(record(), { detail: 1 });
    expect(menu()).toBeInTheDocument();
    fireEvent.pointerDown(record());
    fireEvent.click(record(), { detail: 1 });
    expect(screen.queryByRole("menu")).toBeNull();
    fireEvent.contextMenu(record(), { clientX: 30, clientY: 80 });
    expect(words()[0]).toBe("Record Now⌘N");
    fireEvent.keyDown(menu(), { key: "Escape" });
    expect(screen.queryByRole("menu")).toBeNull();
  });

  it("its ⌄ badge is part of the button, hidden from screen readers, there in every state; a press or right-click on it opens the menu", () => {
    const { rerender } = render(<NavShell {...props()} />);
    const badge = () => rail().getByTestId("record-more");
    expect(record()).toContainElement(badge());
    expect(badge()).toHaveAttribute("aria-hidden", "true");
    expect(badge()).toHaveClass("el-record__more");
    // The screen reader hears only the button's name and that it opens a menu.
    expect(record()).toHaveAccessibleName("Record");
    expect(record()).toHaveAttribute("aria-haspopup", "menu");
    fireEvent.pointerDown(badge());
    fireEvent.click(badge(), { detail: 1 });
    expect(words()[0]).toBe("Record Now⌘N");
    fireEvent.keyDown(menu(), { key: "Escape" });
    fireEvent.contextMenu(badge(), { clientX: 52, clientY: 76 });
    expect(menu()).toBeInTheDocument();
    fireEvent.keyDown(menu(), { key: "Escape" });
    rerender(<NavShell {...recording()} />);
    expect(record()).toContainElement(badge());
    rerender(<NavShell {...recording({ paused: true })} />);
    expect(record()).toContainElement(badge());
  });

  it("a viewer's computer records nothing: no menu, a press opens Home as before", () => {
    const p = props({ onRecord: undefined, onVoiceNote: undefined, onUpload: undefined, callRecording: undefined });
    render(<NavShell {...p} />);
    fireEvent.click(record());
    expect(screen.queryByRole("menu")).toBeNull();
    expect(p.onHome).toHaveBeenCalledTimes(1);
  });

  it("every item it shows, with its words and keys, is in actions.json, recording or not", () => {
    for (const p of [props(), recording(), recording({ paused: true })]) {
      const { unmount } = render(<NavShell {...p} />);
      fireEvent.click(record());
      const shown = items().map((m) => ({
        label: m.querySelector(".el-menu__label")!.textContent!, shortcut: m.querySelector("kbd")?.textContent ?? undefined, action: m.getAttribute("data-action") ?? undefined,
      }));
      expect(checkMenu(shown, "macos")).toEqual([]);
      unmount();
    }
  });

  it("on a Mac the menu is the system's own, opened with its first item highlighted; a pick runs the action", async () => {
    document.documentElement.dataset.platform = "macos";
    respond("native_menu_popup", null);
    const p = recording();
    render(<NavShell {...p} />);
    await act(async () => undefined);
    fireEvent.click(record());
    await act(async () => undefined);
    expect(screen.queryByRole("menu")).toBeNull();
    const [call] = callsOf("native_menu_popup");
    expect(call.first).toBe(true);
    // The page's size goes with the point, so the core puts it in the window's points at any zoom (native_menu.rs).
    expect(call.page).toEqual({ width: window.innerWidth, height: window.innerHeight });
    expect(call.items).toEqual([
      { action: "live.stopRecording", label: "Stop Recording", accelerator: "CmdOrCtrl+.", enabled: true, checked: null },
      { action: "live.pauseRecording", label: "Pause Recording", accelerator: "Alt+CmdOrCtrl+.", enabled: true, checked: null },
      { action: "live.captureScreen", label: "Capture Screen Now", accelerator: "Ctrl+Alt+CmdOrCtrl+M", enabled: true, checked: null },
      { action: "live.stopAndDelete", label: "Stop and Delete", accelerator: null, enabled: true, checked: null },
      { action: null },
      { action: "file.newRecording", label: "Record Now", accelerator: "CmdOrCtrl+N", enabled: false, checked: null },
      { action: "file.importAudio", label: "Import Audio Files…", accelerator: "CmdOrCtrl+O", enabled: true, checked: null },
      { action: null },
      // "&&" for the core, which draws it as one "&".
      { action: "live.autoRecord", label: "Auto-record Calls && Meetings", accelerator: null, enabled: true, checked: true },
    ]);
    // The pick comes back through the window's one listener (MainApp's, menuState.ts) to the action the shell registered.
    const stop = listenToMenuPicks("macos");
    await emitEvent("menu:action", "live.stopAndDelete");
    stop();
    expect(p.onDiscard).toHaveBeenCalledTimes(1);
    // Stop, Pause and Capture screen now are the core's own (native_menu.rs core_step): it runs them, the page never does.
    expect(["live.stopRecording", "live.pauseRecording", "live.captureScreen"].every((id) => CORE_RUNS.includes(id))).toBe(true);
  });

  it("on a Mac a press or right-click on the ⌄ badge opens the system's menu, beside the button as from the button", async () => {
    document.documentElement.dataset.platform = "macos";
    respond("native_menu_popup", null);
    render(<NavShell {...props()} />);
    await act(async () => undefined);
    const button = record();
    button.getBoundingClientRect = () => ({ left: 8, right: 64, top: 48, bottom: 88, width: 56, height: 40, x: 8, y: 48, toJSON: () => ({}) });
    const badge = rail().getByTestId("record-more");
    fireEvent.click(badge);
    fireEvent.contextMenu(badge, { clientX: 60, clientY: 82 });
    await act(async () => undefined);
    expect(screen.queryByRole("menu")).toBeNull();
    const calls = callsOf("native_menu_popup");
    expect(calls.map((c) => [c.x, c.y, c.end])).toEqual([[64, 48, false], [60, 82, false]]);
    expect(calls[0].first).toBe(true);
    expect(calls[0].items[0]).toMatchObject({ action: "file.newRecording", label: "Record Now", enabled: true });
  });

  it("the menu opens beside the button, not over it, so the time under it stays in sight", async () => {
    document.documentElement.dataset.platform = "macos";
    respond("native_menu_popup", null);
    render(<NavShell {...recording()} />);
    await act(async () => undefined);
    const button = record();
    button.getBoundingClientRect = () => ({ left: 4, right: 60, top: 48, bottom: 88, width: 56, height: 40, x: 4, y: 48, toJSON: () => ({}) });
    fireEvent.click(button);
    await act(async () => undefined);
    const [call] = callsOf("native_menu_popup");
    expect([call.x, call.y, call.end]).toEqual([60, 48, false]);
  });

  it("the menu opens past the ⌄ badge where it stands out of the button, so it never covers it, either way round", async () => {
    document.documentElement.dataset.platform = "macos";
    respond("native_menu_popup", null);
    render(<NavShell {...props()} />);
    await act(async () => undefined);
    const button = record();
    const badge = rail().getByTestId("record-more");
    const at = (el: HTMLElement, left: number, top: number, width: number, height: number) => {
      el.getBoundingClientRect = () => ({ left, right: left + width, top, bottom: top + height, width, height, x: left, y: top, toJSON: () => ({}) });
    };
    at(button, 8, 48, 56, 40);
    at(badge, 48, 72, 20, 20);
    fireEvent.click(button);
    button.style.direction = "rtl";
    at(button, 1380, 48, 56, 40);
    at(badge, 1376, 72, 20, 20);
    fireEvent.click(button, { detail: 0 });
    await act(async () => undefined);
    expect(callsOf("native_menu_popup").map((c) => [c.x, c.y, c.end])).toEqual([[68, 48, false], [1376, 48, true]]);
  });

  it("right to left (Urdu) the system's menu ends at the button's left, so it covers neither the button nor the time", async () => {
    document.documentElement.dataset.platform = "macos";
    respond("native_menu_popup", null);
    render(<NavShell {...recording()} />);
    await act(async () => undefined);
    const button = record();
    button.style.direction = "rtl";
    button.getBoundingClientRect = () => ({ left: 1380, right: 1436, top: 48, bottom: 88, width: 56, height: 40, x: 1380, y: 48, toJSON: () => ({}) });
    fireEvent.click(button);
    fireEvent.contextMenu(button, { clientX: 1400, clientY: 70 });
    await act(async () => undefined);
    expect(callsOf("native_menu_popup").map((c) => [c.x, c.y, c.end])).toEqual([[1380, 48, true], [1400, 70, true]]);
  });

  it("a held Enter opens the menu and stops there: its repeats never pick the first item", () => {
    const p = props({ searchKeys: "Ctrl+K" });
    render(<NavShell {...p} />);
    fireEvent.click(record(), { detail: 0 });
    fireEvent.keyDown(items()[0], { key: "Enter", repeat: true });
    fireEvent.keyDown(items()[0], { key: " ", repeat: true });
    expect(p.onRecord).not.toHaveBeenCalled();
    expect(menu()).toBeInTheDocument();
    fireEvent.keyDown(items()[0], { key: "Enter" });
    expect(p.onRecord).toHaveBeenCalledTimes(1);
  });
});
