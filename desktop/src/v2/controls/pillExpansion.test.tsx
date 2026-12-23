import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen } from "@testing-library/react";
import { callsOf, emitEvent, resetTauriMock, respond } from "../../test/tauri";
import { RecordingPill, type PillActions, type PillModel } from "./RecordingPill";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const MODEL: PillModel = { elapsed: "1:40", name: "Muneeb", paused: false, captions: false, language: "Auto", screens: null, call: true };
const actions = (): PillActions => ({
  onCaptions: vi.fn(), onPause: vi.fn(), onStop: vi.fn(), onScreens: vi.fn(), onCapture: vi.fn(), onLanguage: vi.fn(), onChoice: vi.fn(),
});
const controls = () => document.getElementById("el-pill-controls");
const stack = () => document.querySelector(".el-pill-stack")!;
const later = async (ms: number) => act(async () => { await vi.advanceTimersByTimeAsync(ms); });

describe("the pill opens and closes calmly", () => {
  beforeEach(() => {
    resetTauriMock();
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
  });
  afterEach(() => vi.useRealTimers());

  it("a hover opens its controls after 300 ms (never its menu), and a pointer only passing by does nothing", async () => {
    render(<RecordingPill model={MODEL} actions={actions()} />);
    const pill = screen.getByTestId("recording-pill-v2");
    fireEvent.pointerEnter(pill);
    await later(250);
    expect(controls(), "not before 300 ms").toBeNull();
    await later(100);
    expect(controls()).not.toBeNull();
    expect(screen.queryByRole("menu"), "a hover shows the controls, the menu waits for a click").toBeNull();
    fireEvent.pointerLeave(pill);
    fireEvent.pointerEnter(pill);
    fireEvent.pointerLeave(pill);
    await later(100);
    expect(controls(), "still open: it closes 1.5 s after the pointer left").not.toBeNull();
  });

  it("closes 1.5 s after the pointer leaves, not before, and stays when the pointer comes back", async () => {
    render(<RecordingPill model={MODEL} actions={actions()} />);
    const pill = screen.getByTestId("recording-pill-v2");
    fireEvent.pointerEnter(pill);
    await later(300);
    fireEvent.pointerLeave(pill);
    await later(1400);
    expect(controls()).not.toBeNull();
    fireEvent.pointerEnter(pill);
    await later(2000);
    expect(controls(), "back in time").not.toBeNull();
    fireEvent.pointerLeave(pill);
    await later(1500);
    expect(controls()).toBeNull();
  });

  it("follows the core when the page cannot see the pointer: in, out, and a press outside closes it at once", async () => {
    render(<RecordingPill model={MODEL} actions={actions()} />);
    await emitEvent("pill:pointer", true);
    await later(300);
    expect(controls()).not.toBeNull();
    await emitEvent("pill:pointer", false);
    await later(1500);
    expect(controls()).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: /Show the controls$/ }));
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    await later(0);
    expect(screen.getByRole("menu")).toBeInTheDocument();
    await emitEvent("pill:outside", null);
    expect(screen.queryByRole("menu"), "the menu closes on a click outside").toBeNull();
    expect(controls()).toBeNull();
  });

  it("stays open while its menu is open, whatever the pointer does; Esc closes both at once", async () => {
    render(<RecordingPill model={MODEL} actions={actions()} />);
    const pill = screen.getByTestId("recording-pill-v2");
    fireEvent.click(screen.getByRole("button", { name: /Show the controls$/ }));
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    await later(0);
    fireEvent.pointerLeave(pill);
    await later(5000);
    expect(screen.getByRole("menu")).toBeInTheDocument();
    fireEvent.keyDown(window, { key: "Escape" });
    expect(screen.queryByRole("menu")).toBeNull();
    expect(controls()).toBeNull();
  });

  it("Esc reaches it from the core while it is open (its window never has the keyboard): the menu and the controls close", async () => {
    render(<RecordingPill model={MODEL} actions={actions()} />);
    fireEvent.click(screen.getByRole("button", { name: /Show the controls$/ }));
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    await later(0);
    expect(screen.getByRole("menu")).toBeInTheDocument();
    await emitEvent("pill:escape", null);
    expect(screen.queryByRole("menu")).toBeNull();
    expect(controls()).toBeNull();
  });

  it("tells the core when its controls show, however they opened, so Esc is read then (and only then) and closes them", async () => {
    respond("pill_controls", undefined);
    render(<RecordingPill model={MODEL} actions={actions()} />);
    const said = () => callsOf("pill_controls").map((c) => c.open);
    expect(said(), "its state on mount: closed, so the core never keeps an earlier page's open controls").toEqual([false]);
    expect(said().filter(Boolean), "closed: no keyboard read").toEqual([]);
    // Opened by a hover: no menu, yet Esc reaches it.
    await emitEvent("pill:pointer", true);
    await later(300);
    expect(controls()).not.toBeNull();
    expect(said().at(-1)).toBe(true);
    await emitEvent("pill:escape", null);
    expect(controls(), "the hover's controls close on Esc").toBeNull();
    expect(said().at(-1), "closed again: the core stops reading Esc").toBe(false);
    // Opened by a click.
    fireEvent.click(screen.getByRole("button", { name: /Show the controls$/ }));
    expect(said().at(-1)).toBe(true);
    await emitEvent("pill:escape", null);
    expect(controls()).toBeNull();
    expect(said().at(-1)).toBe(false);
  });

  it("its face says what a click does: show the controls, keep them open when a hover opened them, or hide them", async () => {
    render(<RecordingPill model={MODEL} actions={actions()} />);
    const pill = screen.getByTestId("recording-pill-v2");
    expect(screen.getByRole("button", { name: /Show the controls$/ })).toHaveAttribute("aria-expanded", "false");
    fireEvent.pointerEnter(pill);
    await later(300);
    const kept = screen.getByRole("button", { name: /Keep the controls open$/ });
    expect(kept, "opened by a hover").toHaveAttribute("aria-expanded", "true");
    fireEvent.click(kept);
    expect(controls(), "a click keeps them").not.toBeNull();
    fireEvent.click(screen.getByRole("button", { name: /Hide the controls$/ }));
    expect(controls()).toBeNull();
  });

  it("stays open while the keyboard is inside it", async () => {
    render(<RecordingPill model={MODEL} actions={actions()} />);
    const pill = screen.getByTestId("recording-pill-v2");
    fireEvent.pointerEnter(pill);
    await later(300);
    fireEvent.focus(screen.getByRole("button", { name: "Pause recording" }));
    fireEvent.pointerLeave(pill);
    await later(3000);
    expect(controls()).not.toBeNull();
  });

  it("opens its menu towards the middle of the screen and grows towards it", async () => {
    const { rerender } = render(<RecordingPill model={MODEL} actions={actions()} anchor={{ up: true, side: "right" }} />);
    expect(stack(), "low on the screen: the menu over the pill").toHaveClass("el-pill-stack--up");
    expect(stack(), "at the right edge: it grows to the left").toHaveClass("el-pill-stack--right");
    rerender(<RecordingPill model={MODEL} actions={actions()} anchor={{ up: false, side: "left" }} />);
    expect(stack()).not.toHaveClass("el-pill-stack--up");
    expect(stack()).toHaveClass("el-pill-stack--left");
    rerender(<RecordingPill model={MODEL} actions={actions()} anchor={{ up: false, side: "centre" }} />);
    expect(stack().className).toBe("el-pill-stack");
  });

  it("asks where to open before it opens, so the window is ready first", async () => {
    const prepare = vi.fn(async () => undefined);
    render(<RecordingPill model={MODEL} actions={actions()} onPrepare={prepare} />);
    fireEvent.pointerEnter(screen.getByTestId("recording-pill-v2"));
    expect(prepare).toHaveBeenCalledTimes(1);
  });
});

describe("the pill's motion", () => {
  it("on a Mac, opens its menu and banner at once, the material under them from the start; the menu still fades out", async () => {
    const { readFileSync } = await import("node:fs");
    const { dirname, join } = await import("node:path");
    const { fileURLToPath } = await import("node:url");
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "styles", "v2.css"), "utf8");
    expect(css).toMatch(/:root\[data-platform="macos"\] :is\(\.el-pill-menu:not\(\.el-pill-menu--closing\), \.el-pill-banner\) \{ animation: none; \}/);
    expect(css).toMatch(/\.el-pill-menu--closing \{ animation: el-pill-close /);
  });

  it("on Windows 11 tints the system's blur under each shape and opens at once while it's on; solid otherwise", async () => {
    const { readFileSync } = await import("node:fs");
    const { dirname, join } = await import("node:path");
    const { fileURLToPath } = await import("node:url");
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "styles", "v2.css"), "utf8");
    const shapes = ":is\\(\\.el-pill, \\.el-pill-menu, \\.el-pill-warning, \\.el-pill-banner, \\.el-pill-news\\)\\[data-material-on\\]";
    // The surface at 85 % over the backdrop, never the Mac's light veil (the blur has no tint of its own).
    expect(css).toMatch(new RegExp(`:root\\[data-platform="windows"\\]\\[data-material="hud"\\] ${shapes} \\{ background: color-mix\\(in srgb, var\\(--el-role-hud-surface\\) 85%, transparent\\); \\}`));
    expect(css).toMatch(/:root\[data-platform="windows"\]\[data-material="hud"\] :is\(\.el-pill-menu:not\(\.el-pill-menu--closing\), \.el-pill-banner\) \{ animation: none; \}/);
    // Without the core's "hud" (Windows 10, Transparency effects off, no answer) the shapes keep the solid surface.
    expect(css).toMatch(/\.el-pill, \.el-pill-menu, \.el-pill-warning, \.el-pill-banner, \.el-pill-news \{\s*background: var\(--el-role-hud-surface\);/);
  });

  it("opens its controls with a short animation, none under Reduce motion (the stylesheet says so)", async () => {
    const { readFileSync } = await import("node:fs");
    const { dirname, join } = await import("node:path");
    const { fileURLToPath } = await import("node:url");
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "styles", "v2.css"), "utf8");
    expect(css).toMatch(/\.el-pill__controls \{[^}]*animation: el-pill-open /);
    expect(css).toMatch(/@media \(prefers-reduced-motion: reduce\) \{ \.el-pill__controls, \.el-pill-menu \{ animation: none; \} \}/);
    expect(css).toMatch(/\.el-pill-stack--up \{ flex-direction: column-reverse; \}/);
    // The sides are the screen's: in a right-to-left window the alignment that means "right" is the start.
    expect(css).toMatch(/:root\[dir="rtl"\] \.el-pill-stack--right \{ align-items: flex-start; \}/);
  });
});
