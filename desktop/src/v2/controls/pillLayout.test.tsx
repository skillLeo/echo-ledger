import { beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, render, screen, within } from "@testing-library/react";
import { callsOf, resetTauriMock, respondAll } from "../../test/tauri";
import { RecordingPill, pillLabel, type PillActions, type PillModel } from "./RecordingPill";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const CALL: PillModel = {
  elapsed: "1:40", name: "Muneeb · WhatsApp", paused: false, captions: false, language: "Auto", screens: { on: true, count: 2 }, call: true,
  shortcuts: { stop: "⌘⌥⇧R", capture: "⌘⌥S", captions: "⌘⇧Space" },
};
const NOTE: PillModel = { ...CALL, name: "Voice note", call: false, screens: null };
const actions = (): PillActions => ({
  onCaptions: vi.fn(), onPause: vi.fn(), onStop: vi.fn(), onScreens: vi.fn(), onCapture: vi.fn(), onLanguage: vi.fn(), onChoice: vi.fn(),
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
    expect(summary).toHaveTextContent("1:40·Muneeb · WhatsApp");
    const time = summary.querySelector(".el-pill__time")!;
    expect(time).toHaveTextContent("1:40");
    expect(time.classList.contains("el-num"), "not the monospace number style").toBe(false);
    expect(document.getElementById("el-pill-controls")).toBeNull();
  });

  it("a call opens to Pause, Stop, Captions, Capture screen and More, each with its name and shortcut; no screens switch, grey dot or Auto", () => {
    render(<RecordingPill model={CALL} actions={actions()} />);
    open();
    expect(buttonNames()).toEqual(["Pause recording", "Stop and save", "Turn captions on", "Capture screen now", "More"]);
    expect(screen.getByRole("button", { name: "Stop and save" })).toHaveAttribute("title", "Stop and save (⌘⌥⇧R)");
    expect(screen.getByRole("button", { name: "Capture screen now" })).toHaveAttribute("title", "Capture screen now (⌘⌥S)");
    expect(screen.getByRole("button", { name: "Turn captions on" })).toHaveAttribute("title", "Turn captions on (⌘⇧Space)");
    expect(screen.getByRole("button", { name: "Pause recording" })).toHaveAttribute("title", "Pause recording");
    expect(screen.getByRole("button", { name: "More" })).toHaveAttribute("title", "More");
    expect(screen.queryByRole("button", { name: /^Language/ }), "no Auto chip").toBeNull();
    expect(screen.queryByRole("button", { name: /Screens on|Turn screens on/ }), "no screens switch").toBeNull();
    expect(document.querySelectorAll("#el-pill-controls button[disabled]"), "no greyed button").toHaveLength(0);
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
      "Show captions", "Capture screen now ⌘⌥S", "Capture slides automatically",
      "Hide from screen shares ›",
      "Stop and delete",
    ]);
    expect(within(menu).getByRole("menuitemradio", { name: "Transcribe this call" })).toHaveAttribute("aria-checked", "true");
    expect(within(menu).getByRole("menuitemcheckbox", { name: "Show captions" })).toHaveAttribute("aria-checked", "false");
    expect(within(menu).getByRole("menuitemcheckbox", { name: "Capture slides automatically" })).toHaveAttribute("aria-checked", "true");
    const last = [...menu.querySelectorAll("[role^=menuitem]")].at(-1)!;
    expect(last).toHaveTextContent("Stop and delete");
    expect(last).toHaveClass("el-pill-menu__item--danger");
    fireEvent.click(within(menu).getByRole("menuitemcheckbox", { name: "Capture slides automatically" }));
    expect(a.onScreens).toHaveBeenCalledTimes(1);
  });

  it("Hide from screen shares opens its own choices, each doing what it says", () => {
    respondAll({ privacy_hide_all: undefined, privacy_move_to_other_display: undefined, privacy_open_check: undefined });
    render(<RecordingPill model={CALL} actions={actions()} />);
    open();
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Hide from screen shares" }));
    const sub = screen.getByRole("menu", { name: "Hide from screen shares" });
    expect(items(sub)).toEqual(["Hide EchoLedger windows", "Move to the other display", "Check what a share shows…"]);
    fireEvent.click(within(sub).getByRole("menuitem", { name: "Hide EchoLedger windows" }));
    expect(callsOf("privacy_hide_all")).toHaveLength(1);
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
