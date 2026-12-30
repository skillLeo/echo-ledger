// SCR-01: the pill's screens button. Screens are off for a meeting started by hand and on during a call (the core
// decides, screens/mod.rs); the button turns them on or off for the recording, says what a press does in English and
// Urdu, and its tip keeps why screens wait and how many were kept.
import { readFileSync } from "node:fs";
import { join } from "node:path";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen } from "@testing-library/react";
import { resetTauriMock } from "../../test/tauri";
import { resetLanguageForTests, setLanguage } from "../../i18n";
import { Icons } from "../components";
import { RecordingPill, screensButton, type PillActions, type PillModel } from "./RecordingPill";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const UR = JSON.parse(readFileSync(join(__dirname, "../../i18n/ur.json"), "utf8")) as Record<string, string>;

const CALL: PillModel = { elapsed: "1:40", name: "Zoom", paused: false, captions: false, language: "Auto", screens: { on: true, count: 3, reason: null }, call: true };
const OFF: PillModel = { ...CALL, name: "Recording", screens: { on: false, count: 0, reason: "you" } };
const actions = (): PillActions => ({
  onCaptions: vi.fn(), onPause: vi.fn(), onStop: vi.fn(), onScreens: vi.fn(), onCapture: vi.fn(), onLanguage: vi.fn(), onChoice: vi.fn(),
});
const open = () => fireEvent.click(screen.getByRole("button", { name: /Show the controls$/ }));
const glyph = (el: Element) => el.querySelector("svg")?.innerHTML;
const drawn = (Icon: () => JSX.Element) => {
  const { container, unmount } = render(<Icon />);
  const inner = glyph(container);
  unmount();
  return inner;
};

describe("the pill's screens button (SCR-01)", () => {
  beforeEach(() => resetTauriMock());
  afterEach(async () => {
    resetLanguageForTests();
    await setLanguage("en", { root: false });
  });

  it("says what a press does, and its tip keeps the count, or why screens wait, on one line", () => {
    expect(screensButton({ on: true, count: 3, reason: null })).toEqual({ on: true, name: "Turn screens off", tip: "Turn screens off · 3 screens kept" });
    expect(screensButton({ on: false, count: 1, reason: "you" })).toEqual({ on: false, name: "Turn screens on", tip: "Turn screens on · 1 screen kept" });
    // On, but waiting: the existing reasons stay in the tip.
    expect(screensButton({ on: false, count: 2, reason: "excluded_app" }).tip).toBe("Turn screens off · Paused: an excluded app is showing");
    expect(screensButton({ on: false, count: 0, reason: "permission" }).tip).toBe("Turn screens off · Paused: allow Screen Recording");
    expect(screensButton({ on: false, count: 0, reason: "minimised" }).tip).toBe("Turn screens off · Paused: meeting window hidden");
    expect(screensButton({ on: false, count: 0, reason: "no_window" }).tip).toBe("Turn screens off · Waiting for the meeting window");
    expect(screensButton({ on: false, count: 0, reason: "recording_paused" }).tip).toBe("Turn screens off · Paused with the recording");
    expect(screensButton({ on: false, count: 0, reason: "starting" }).tip).toBe("Turn screens off · Starting…");
  });

  it("on during a call: the monitor with the accent dot; a click (or Enter, as a button) turns screens off", () => {
    const a = actions();
    render(<RecordingPill model={CALL} actions={a} />);
    open();
    const button = screen.getByRole("button", { name: "Turn screens off" });
    expect(button.tagName, "a real button: Tab reaches it, Enter and Space press it").toBe("BUTTON");
    expect(button).toHaveAttribute("type", "button");
    expect(button).toHaveClass("el-pill__screens", "el-pill__screens--on");
    expect(glyph(button)).toBe(drawn(Icons.ScreenIcon));
    expect(button).toHaveAttribute("data-tip", "Turn screens off · 3 screens kept");
    expect(button, "our own tooltip, never the system's").not.toHaveAttribute("title");
    button.focus();
    expect(document.activeElement).toBe(button);
    fireEvent.click(button);
    expect(a.onScreens).toHaveBeenCalledTimes(1);
  });

  it("off for a meeting started by hand: the monitor slashed and muted, and a click turns screens on", () => {
    const a = actions();
    render(<RecordingPill model={OFF} actions={a} />);
    open();
    const button = screen.getByRole("button", { name: "Turn screens on" });
    expect(button).toHaveClass("el-pill__screens");
    expect(button).not.toHaveClass("el-pill__screens--on");
    expect(glyph(button), "the slashed monitor").toBe(drawn(Icons.ScreenOffIcon));
    expect(drawn(Icons.ScreenOffIcon)).not.toBe(drawn(Icons.ScreenIcon));
    fireEvent.click(button);
    expect(a.onScreens).toHaveBeenCalledTimes(1);
  });

  it("sits between Captions and Capture screen now; a voice note has none", () => {
    const { unmount } = render(<RecordingPill model={CALL} actions={actions()} />);
    open();
    const names = [...document.querySelectorAll("#el-pill-controls button")].map((b) => b.getAttribute("aria-label"));
    expect(names).toEqual(["Pause recording", "Stop and save", "Turn captions on", "Turn screens off", "Capture screen now", "More"]);
    unmount();
    render(<RecordingPill model={{ ...CALL, name: "Voice note", call: false, screens: null }} actions={actions()} />);
    open();
    expect(screen.queryByRole("button", { name: /Turn screens/ })).toBeNull();
  });

  it("in Urdu: its name and tip from the catalogue, the tip right to left in the Urdu face", async () => {
    resetLanguageForTests(UR);
    await act(async () => { await setLanguage("ur", { root: false }); });
    expect(UR["Turn screens off"]).toBeTruthy();
    expect(UR["Turn screens on"]).toBeTruthy();
    const { rerender } = render(<RecordingPill model={CALL} actions={actions()} />);
    fireEvent.click(screen.getByRole("button", { name: new RegExp(`${UR["Show the controls"]}$`) }));
    const off = screen.getByRole("button", { name: UR["Turn screens off"] });
    const said = off.getAttribute("data-tip") ?? "";
    expect(said.startsWith(UR["Turn screens off"]), said).toBe(true);
    expect(said).toContain("3");
    expect(said).toContain("اسکرینز محفوظ ہوئیں");
    fireEvent.focus(off);
    const tip = screen.getByRole("tooltip");
    expect(tip).toHaveAttribute("dir", "auto");
    expect(tip).toHaveAttribute("lang", "ur");
    rerender(<RecordingPill model={OFF} actions={actions()} />);
    expect(screen.getByRole("button", { name: UR["Turn screens on"] })).toBeInTheDocument();
  });

  it("every word it says has its Urdu", () => {
    for (const key of [
      "Turn screens off", "Turn screens on", ":count screen kept|:count screens kept", "Paused with the recording",
      "Paused: meeting window hidden", "Waiting for the meeting window", "Paused: an excluded app is showing",
      "Paused: allow Screen Recording", "Starting…",
    ]) expect(UR[key], key).toMatch(/[؀-ۿ]/);
  });
});
