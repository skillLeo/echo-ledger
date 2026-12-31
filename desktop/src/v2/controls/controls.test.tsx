import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { readFileSync } from "node:fs";
import { join } from "node:path";
import { resetLanguageForTests } from "../../i18n";
import { KEPT_LANGUAGE_KEY } from "../../i18n/language";
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import type { AfterCallState, PendingItem, RecordingState } from "../../lib/ipc";
import { callsOf, emitEvent, fail, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { RecordingPill, type PillActions, type PillModel } from "./RecordingPill";
import { COLLAPSE_MS } from "../../views/pill/expansion";
import { AfterCallCard } from "./AfterCallCard";
import { AfterCallStack } from "./AfterCallStack";
import PillApp from "../../views/pill/PillApp";
import ReviewApp from "../../views/review/ReviewApp";
import { Icons } from "../components";
import { makeSettings, makeStatus } from "../../test/fixtures";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);
vi.mock("@tauri-apps/api/webviewWindow", async () => (await import("../../test/tauri")).windowModule);

/** The menu items' words, in order (menuitem and menuitemradio). */
const menuItems = (root: Element) => [...root.querySelectorAll("[role^=menuitem]")].map((i) => i.textContent);

beforeEach(() => resetTauriMock());

const MODEL: PillModel = { elapsed: "02:14", name: "Omar", paused: false, captions: false, language: "UR+EN", screens: { on: true, count: 3 } };
const actions = (): PillActions => ({
  onCaptions: vi.fn(), onPause: vi.fn(), onStop: vi.fn(), onScreens: vi.fn(), onCapture: vi.fn(), onLanguage: vi.fn(), onChoice: vi.fn(),
  onAutoSlides: vi.fn(),
  onAllowScreens: vi.fn(),
});

describe("a kept screen on the pill (screens:captured)", () => {
  it("marks the pill for a moment and says how many screens were kept", async () => {
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    try {
      render(<RecordingPill model={MODEL} actions={actions()} />);
      await act(async () => { await emitEvent("screens:captured", { count: 4 }); });
      const pill = screen.getByTestId("recording-pill-v2");
      expect(pill).toHaveClass("el-pill--captured");
      expect(within(pill).getByRole("status")).toHaveTextContent("Screen kept. 4 screens in this recording.");
      act(() => vi.advanceTimersByTime(1300));
      expect(pill).not.toHaveClass("el-pill--captured");
    } finally {
      vi.useRealTimers();
    }
  });

  it("shows a camera with the count of kept screens for a moment", async () => {
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    try {
      render(<RecordingPill model={MODEL} actions={actions()} />);
      expect(screen.queryByTestId("pill-shot")).toBeNull();
      await act(async () => { await emitEvent("screens:captured", { count: 4 }); });
      expect(screen.getByTestId("pill-shot")).toHaveTextContent("4");
      expect(screen.getByTestId("pill-shot")).toHaveAttribute("aria-hidden", "true");
      act(() => vi.advanceTimersByTime(1300));
      expect(screen.queryByTestId("pill-shot")).toBeNull();
    } finally {
      vi.useRealTimers();
    }
    // On the pill's dark HUD in either theme: the HUD's accent, as its other marks, never the page's.
    const { readFileSync } = await import("node:fs");
    const { dirname, join } = await import("node:path");
    const { fileURLToPath } = await import("node:url");
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "styles", "v2.css"), "utf8");
    expect(css).toMatch(/\n\.el-pill__shot \{ color: var\(--el-role-hud-accent\); \}/);
  });

  it("under Reduce motion the mark is a still ring, never a flash (the stylesheet says so)", async () => {
    const { readFileSync } = await import("node:fs");
    const { dirname, join } = await import("node:path");
    const { fileURLToPath } = await import("node:url");
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "styles", "v2.css"), "utf8");
    expect(css).toMatch(/@media \(prefers-reduced-motion: reduce\) \{ \.el-pill--captured \{ animation: none; \} \}/);
    expect(css).toMatch(/\.el-pill--captured \{ box-shadow: [^}]*var\(--el-role-accent-default\); animation: el-captured [^;]* 2; \}/);
  });
});

describe("the recording pill", () => {
  it("reads '● 02:14 Omar' and opens its controls on a press, the call's choice under More", () => {
    render(<RecordingPill model={MODEL} actions={actions()} />);
    const summary = screen.getByRole("button", { name: "Recording 02:14, Omar. Show the controls" });
    expect(summary).toHaveAttribute("aria-expanded", "false");
    expect(summary).toHaveTextContent("02:14Omar");
    expect(screen.queryByRole("button", { name: "Turn captions on" })).toBeNull();
    expect(screen.queryByRole("menu")).toBeNull();
    fireEvent.click(summary);
    expect(summary).toHaveAttribute("aria-expanded", "true");
    for (const name of ["Pause recording", "Stop and save", "Turn captions on", "Capture screen now", "More"]) {
      expect(screen.getByRole("button", { name })).toBeInTheDocument();
    }
    expect(screen.getByRole("button", { name: "Turn captions on" })).toHaveAttribute("aria-pressed", "false");
    expect(screen.queryByRole("menu"), "the choice waits under More").toBeNull();
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    const menu = screen.getByRole("menu", { name: "More" });
    expect(menuItems(menu)).toEqual(["Transcribe this call", "Save audio only", "Show captions", "Capture screen now", "Capture slides automatically", "Hide from screen shares ›", "Stop and delete"]);
    expect(menu.textContent).not.toMatch(/\b(Keep|Skip|Discard)\b/);
  });

  it("each control runs its action; the menu's choice goes to the core and closes the menu", () => {
    const a = actions();
    render(<RecordingPill model={MODEL} actions={a} defaultOpen />);
    fireEvent.click(screen.getByRole("button", { name: "Turn captions on" }));
    fireEvent.click(screen.getByRole("button", { name: "Pause recording" }));
    fireEvent.click(screen.getByRole("button", { name: "Stop and save" }));
    fireEvent.click(screen.getByRole("button", { name: "Capture screen now" }));
    expect([a.onCaptions, a.onPause, a.onStop, a.onCapture].map((f) => (f as ReturnType<typeof vi.fn>).mock.calls.length)).toEqual([1, 1, 1, 1]);
    fireEvent.click(screen.getByRole("menuitemcheckbox", { name: "Capture slides automatically" }));
    expect(a.onAutoSlides, "for this meeting's app (MOM-01b)").toHaveBeenCalledWith(false);
    const more = () => {
      fireEvent.click(screen.getByRole("button", { name: /Show the controls$/ }));
      fireEvent.click(screen.getByRole("button", { name: "More" }));
    };
    more();
    fireEvent.click(screen.getByRole("menuitemradio", { name: "Transcribe this call" }));
    expect(screen.queryByRole("menu")).toBeNull();
    more();
    fireEvent.click(screen.getByRole("menuitemradio", { name: "Save audio only" }));
    more();
    fireEvent.click(screen.getByRole("menuitem", { name: "Stop and delete" }));
    expect((a.onChoice as ReturnType<typeof vi.fn>).mock.calls).toEqual([["transcribe"], ["audio"], ["delete"]]);
  });

  it("ticks nothing before a choice is made", () => {
    render(<RecordingPill model={{ ...MODEL, choice: null }} actions={actions()} defaultOpen />);
    for (const name of ["Transcribe this call", "Save audio only"]) expect(screen.getByRole("menuitemradio", { name })).toHaveAttribute("aria-checked", "false");
    expect(document.querySelector(".el-pill-menu [role=menuitemradio][aria-checked=true]"), "neither choice is ticked").toBeNull();
  });

  it("marks the choice made during the call; Escape closes the menu; a voice note offers only Stop and delete", () => {
    const { unmount } = render(<RecordingPill model={{ ...MODEL, choice: "audio" }} actions={actions()} defaultOpen />);
    expect(screen.getByRole("menuitemradio", { name: "Save audio only" })).toHaveAttribute("aria-checked", "true");
    expect(screen.getByRole("menuitemradio", { name: "Transcribe this call" })).toHaveAttribute("aria-checked", "false");
    fireEvent.keyDown(window, { key: "Escape" });
    expect(screen.queryByRole("menu")).toBeNull();
    unmount();
    render(<RecordingPill model={{ ...MODEL, call: false }} actions={actions()} defaultOpen />);
    expect(menuItems(document.body), "a note: its own choice, then Stop and delete").toEqual(["Transcribe", "Save audio only", "Stop and delete"]);
  });

  it("says when its menu opens and closes, so the window grows only while it shows (and shrinks after the menu has left)", () => {
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    try {
      const onMenu = vi.fn();
      render(<RecordingPill model={MODEL} actions={actions()} onMenu={onMenu} />);
      expect(onMenu.mock.calls).toEqual([[false]]);
      fireEvent.click(screen.getByRole("button", { name: /Show the controls$/ }));
      expect(onMenu.mock.calls, "the controls need no more room").toEqual([[false]]);
      fireEvent.click(screen.getByRole("button", { name: "More" }));
      fireEvent.click(screen.getByRole("menuitemradio", { name: "Save audio only" }));
      expect(screen.queryByRole("menu"), "closed at once: nothing on its way out can be clicked").toBeNull();
      expect(onMenu.mock.calls, "the room stays for the collapse animation").toEqual([[false], [true]]);
      act(() => vi.advanceTimersByTime(COLLAPSE_MS));
      expect(onMenu.mock.calls).toEqual([[false], [true], [false]]);
    } finally {
      vi.useRealTimers();
    }
  });

  it("carries the not-recorded warning and the menu together, the warning right under the pill", () => {
    const a = { ...actions(), onOpenSettings: vi.fn(), onRetrySystem: vi.fn(), onDismissWarning: vi.fn() };
    const warning = { text: "The other side isn't being recorded", sentence: "Allow System Audio Recording for EchoLedger.", notRecorded: true };
    const { rerender } = render(<RecordingPill model={{ ...MODEL, warning }} actions={a} defaultOpen />);
    const row = screen.getByTestId("missing-permission");
    const menu = screen.getByRole("menu");
    expect(row.compareDocumentPosition(menu) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(row).toHaveAttribute("data-hit");
    fireEvent.click(within(row).getByRole("button", { name: "Open System Settings" }));
    fireEvent.click(within(row).getByRole("button", { name: "Try again" }));
    expect([a.onOpenSettings.mock.calls.length, a.onRetrySystem.mock.calls.length]).toEqual([1, 1]);
    expect(within(row).queryByRole("button", { name: "Dismiss warning" }), "not recorded: never dismissed").toBeNull();
    rerender(<RecordingPill model={{ ...MODEL, warning: { ...warning, text: "No microphone: recording the other side", sentence: "The microphone is off for EchoLedger.", notRecorded: false } }} actions={a} />);
    fireEvent.click(within(screen.getByTestId("missing-permission")).getByRole("button", { name: "Dismiss warning" }));
    expect(a.onDismissWarning).toHaveBeenCalledTimes(1);
    expect(screen.queryByRole("button", { name: "Open System Settings" })).toBeNull();
  });

  it("a side that joins by itself has its whole sentence and no button", () => {
    const warning = { text: "Only your microphone is recorded. The other person is not recorded yet.", sentence: "", notRecorded: true, waits: true };
    render(<RecordingPill model={{ ...MODEL, warning }} actions={actions()} />);
    const row = screen.getByTestId("missing-permission");
    expect(row).toHaveClass("el-pill-warning--stacked");
    expect(row).toHaveTextContent(warning.text);
    expect(within(row).queryByRole("button")).toBeNull();
  });

  it("the warning row's tips are the pill's own (after a rest, never the system's title)", () => {
    const warning = { text: "The other side isn't being recorded", sentence: "Allow System Audio Recording for EchoLedger.", notRecorded: true };
    const { rerender } = render(<RecordingPill model={{ ...MODEL, warning }} actions={actions()} />);
    const row = screen.getByTestId("missing-permission");
    expect(row.querySelectorAll("[title]"), "no system tooltips").toHaveLength(0);
    expect(row).not.toHaveAttribute("title");
    expect(row.querySelector(".el-pill-warning__text")).toHaveAttribute("data-tip", "Allow System Audio Recording for EchoLedger.");
    expect(within(row).getByRole("button", { name: "Open System Settings" })).toHaveAttribute("data-tip", "Allow System Audio Recording for EchoLedger.");
    rerender(<RecordingPill model={{ ...MODEL, warning: { ...warning, notRecorded: false } }} actions={actions()} />);
    const dismiss = within(screen.getByTestId("missing-permission")).getByRole("button", { name: "Dismiss warning" });
    expect(dismiss).toHaveAttribute("data-tip", "Dismiss");
    expect(screen.getByTestId("missing-permission").querySelectorAll("[title]")).toHaveLength(0);
  });

  it("puts the not-recorded sentence on a line of its own, whole (no ellipsis), with its two buttons under it", async () => {
    const warning = { text: "The other side isn't being recorded", sentence: "Allow System Audio Recording for EchoLedger.", notRecorded: true };
    render(<RecordingPill model={{ ...MODEL, warning }} actions={actions()} />);
    const row = screen.getByTestId("missing-permission");
    const text = row.querySelector(".el-pill-warning__text")!;
    expect(text).toHaveTextContent("The other side isn't being recorded");
    const buttons = row.querySelector(".el-pill-warning__buttons")!;
    expect(text.compareDocumentPosition(buttons) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(within(buttons as HTMLElement).getAllByRole("button").map((b) => b.textContent)).toEqual(["Open System Settings", "Try again"]);
    expect(row).toHaveClass("el-pill-warning--stacked");
    const { readFileSync } = await import("node:fs");
    const { dirname, join } = await import("node:path");
    const { fileURLToPath } = await import("node:url");
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "styles", "v2.css"), "utf8");
    expect(css).toMatch(/\.el-pill-warning--stacked \{ flex-direction: column;/);
    expect(css).toMatch(/\.el-pill-warning--stacked \.el-pill-warning__text \{ overflow: visible; text-overflow: clip; white-space: normal;/);
    expect(css).toMatch(/\.el-pill-stack > \* \{ flex-shrink: 0; \}/);
  });

  it("At the start of the call: Recording this call · Don't record beside the pill; doing nothing records", () => {
    const a = actions();
    render(<RecordingPill model={{ ...MODEL, banner: true }} actions={a} />);
    const banner = screen.getByTestId("start-banner");
    expect(banner).toHaveTextContent("Recording this call");
    expect(banner).toHaveAttribute("data-hit");
    fireEvent.click(within(banner).getByRole("button", { name: "Don't record" }));
    expect((a.onChoice as ReturnType<typeof vi.fn>).mock.calls).toEqual([["delete"]]);
  });

  it("Capture screen now answers while screens wait for the meeting window, and asks for the permission when macOS needs it", () => {
    const a = actions();
    const { rerender } = render(<RecordingPill model={{ ...MODEL, screens: { on: false, count: 0, reason: "no_window" } }} actions={a} defaultOpen />);
    const capture = screen.getByRole("button", { name: "Capture screen now" });
    expect(capture).toBeEnabled();
    fireEvent.click(capture);
    expect(a.onCapture).toHaveBeenCalledTimes(1);
    rerender(<RecordingPill model={{ ...MODEL, screens: { on: false, count: 0, reason: "you" } }} actions={a} defaultOpen />);
    expect(screen.getByRole("button", { name: "Capture screen now" }), "a press says why it can't, never nothing").toBeEnabled();
    rerender(<RecordingPill model={{ ...MODEL, screens: { on: false, count: 0, reason: "permission" } }} actions={a} defaultOpen />);
    expect(screen.queryByRole("button", { name: "Capture screen now" })).toBeNull();
    const allow = screen.getByRole("button", { name: "Allow screen capture" });
    // As small as the button it stands for, so the open pill stays inside its window; its tip says it.
    expect(allow).toHaveAttribute("data-tip", "Allow screen capture");
    expect(allow).toHaveTextContent(/^$/);
    fireEvent.click(allow);
    expect(a.onAllowScreens).toHaveBeenCalledTimes(1);
  });

  it("Capture screen now is a camera whose tip gives its keys; Allow screen capture a camera with a warning mark", () => {
    // The glyph a button draws, to tell icons apart.
    const glyph = (el: Element) => el.querySelector("svg")?.innerHTML;
    const drawn = (Icon: typeof Icons.CameraIcon) => {
      const { container, unmount } = render(<Icon />);
      const inner = glyph(container);
      unmount();
      return inner;
    };
    const [camera, warned, lock] = [drawn(Icons.CameraIcon), drawn(Icons.CameraWarningIcon), drawn(Icons.LockIcon)];
    expect(new Set([camera, warned, lock]).size, "three different glyphs").toBe(3);
    const a = actions();
    const { rerender } = render(<RecordingPill model={{ ...MODEL, shortcuts: { capture: "⌃⌥⌘M" } }} actions={a} defaultOpen />);
    const capture = screen.getByRole("button", { name: "Capture screen now" });
    expect(glyph(capture), "a camera, not the record dot").toBe(camera);
    expect(capture).toHaveAttribute("data-tip", "Capture screen now (⌃⌥⌘M)");
    rerender(<RecordingPill model={{ ...MODEL, shortcuts: { capture: "⌃⌥⌘M" }, screens: { on: false, count: 0, reason: "permission" } }} actions={a} defaultOpen />);
    const allow = screen.getByRole("button", { name: "Allow screen capture" });
    expect(glyph(allow), "a camera with a warning mark, not a padlock").toBe(warned);
  });

  it("Capture slides automatically is a tick under More, on unless turned off for this app, and a click switches it", () => {
    const a = actions();
    const more = () => {
      fireEvent.click(screen.getByRole("button", { name: /Show the controls$/ }));
      fireEvent.click(screen.getByRole("button", { name: "More" }));
    };
    const { rerender } = render(<RecordingPill model={MODEL} actions={a} />);
    more();
    const auto = screen.getByRole("menuitemcheckbox", { name: "Capture slides automatically" });
    expect(auto).toHaveAttribute("aria-checked", "true");
    fireEvent.click(auto);
    expect(a.onAutoSlides).toHaveBeenCalledWith(false);
    expect(a.onScreens, "not the recording's pause of screens").not.toHaveBeenCalled();
    expect(screen.queryByRole("menu"), "the menu closes, as after any choice").toBeNull();
    rerender(<RecordingPill model={{ ...MODEL, screensAuto: false }} actions={a} />);
    more();
    expect(screen.getByRole("menuitemcheckbox", { name: "Capture slides automatically" })).toHaveAttribute("aria-checked", "false");
    fireEvent.click(screen.getByRole("menuitemcheckbox", { name: "Capture slides automatically" }));
    expect(a.onAutoSlides).toHaveBeenLastCalledWith(true);
  });

  it("Capture slides automatically is set apart from the call's choices, and only a tick says it is on", async () => {
    render(<RecordingPill model={MODEL} actions={actions()} />);
    fireEvent.click(screen.getByRole("button", { name: /Show the controls$/ }));
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    const menu = screen.getByRole("menu", { name: "More" });
    const rows = [...menu.children];
    const auto = within(menu).getByRole("menuitemcheckbox", { name: "Capture slides automatically" });
    const lastChoice = rows.findLastIndex((r) => r.getAttribute("role") === "menuitemradio");
    // A separator between the call's choices and it: not one of them.
    expect(rows.slice(lastChoice + 1, rows.indexOf(auto)).some((r) => r.getAttribute("role") === "separator")).toBe(true);
    // Ticked, it keeps the menu's text colour and weight: the accent and bold mark the chosen radio only.
    const { readFileSync } = await import("node:fs");
    const { dirname, join } = await import("node:path");
    const { fileURLToPath } = await import("node:url");
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "styles", "v2.css"), "utf8");
    expect(css).toMatch(/\n\.el-pill-menu__item\[role="menuitemradio"\]\[aria-checked="true"\] \{ color: var\(--el-role-accent-text\); font-weight: var\(--el-text-body-strong-weight\); \}/);
    // The HUD look (PILL-07) restates the menu's own text colour for any ticked item: never the accent, never bold.
    const ticked = [...css.matchAll(/\n\.el-pill-menu__item\[aria-checked="true"\] \{([^}]*)\}/g)].map((m) => m[1]);
    for (const rule of ticked) {
      expect(rule).not.toMatch(/accent|strong-weight|font-weight: *(bold|[6-9]00)/);
    }
  });

  it("paused says so; without screens there is no automatic slide capture; a problem replaces the name, with Retry", () => {
    const a = { ...actions(), onRetry: vi.fn() };
    render(<RecordingPill model={{ ...MODEL, paused: true, screens: null, problem: { text: "Couldn't resume", retry: true } }} actions={a} defaultOpen />);
    expect(screen.getByRole("button", { name: /^Paused 02:14/ })).toHaveTextContent("Couldn't resume");
    expect(screen.getByRole("button", { name: "Resume recording" })).toBeInTheDocument();
    expect(screen.queryByRole("menuitemcheckbox", { name: "Capture slides automatically" })).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(a.onRetry).toHaveBeenCalledTimes(1);
  });
});

const ITEM: PendingItem = {
  id: "p1", sourceApp: "whatsapp", auto: true, mode: "call", title: null, clientId: null, clientName: null,
  startedAt: "2026-11-17T10:00:00Z", endedAt: "2026-11-17T10:00:44Z", durationMs: 44_000, firstLine: null,
  deadlineAt: new Date(Date.parse("2026-11-17T10:04:20Z") + 8_000).toISOString(), callerName: "Omar Farooq",
};

describe("the after-call card (the call choice)", () => {
  const cardActions = () => ({ onTranscribe: vi.fn(), onClose: vi.fn(), onDelete: vi.fn(), onOpen: vi.fn() });

  it("the logo, the name and 0:44 · just now; Delete quiet, Transcribe the one filled button; the × closes", () => {
    const a = cardActions();
    render(<AfterCallCard item={ITEM} screens={3} actions={a} now={Date.parse("2026-11-17T10:04:20Z")} />);
    const card = screen.getByRole("region", { name: "Omar Farooq" });
    expect(card).toHaveTextContent("0:44 · just now · 3 screens");
    expect(card).toHaveTextContent("Close to keep audio only");
    expect(card).toHaveAccessibleDescription("Close to keep audio only");
    expect(card.querySelector(".el-aftercall__logo .source-logo"), "WhatsApp's own logo, as in the Library").not.toBeNull();
    const buttons = within(card).getAllByRole("button").map((b) => b.getAttribute("aria-label") ?? b.textContent);
    expect(buttons).toEqual(["Omar Farooq, 0:44 · just now, 3 screens. Rename or choose a project", "Close", "Delete", "Transcribe"]);
    // The name button's words on screen are a run of its name (WCAG 2.5.3): the name and the line under it apart.
    expect(card.querySelector(".el-aftercall__name")!.textContent).toBe("Omar Farooq 0:44 · just now · 3 screens");
    expect(within(card).getByRole("button", { name: "Transcribe" })).toHaveClass("el-button--primary");
    expect(within(card).getByRole("button", { name: "Delete" })).toHaveClass("el-button--quiet");
    expect(card.querySelectorAll(".el-button--primary")).toHaveLength(1);
    fireEvent.click(within(card).getByRole("button", { name: /Rename or choose a project$/ }));
    fireEvent.click(within(card).getByRole("button", { name: "Transcribe" }));
    fireEvent.click(within(card).getByRole("button", { name: "Delete" }));
    fireEvent.click(within(card).getByRole("button", { name: "Close" }));
    expect([a.onOpen, a.onTranscribe, a.onDelete, a.onClose].map((f) => f.mock.calls.length)).toEqual([1, 1, 1, 1]);
    expect(card.textContent).not.toMatch(/\b(Keep|Skip|Discard)\b/);
  });

  it("Esc closes; a mouse press that moves never slides or closes the card (it drags the window)", () => {
    respond("pill_drag", null);
    const a = cardActions();
    render(<AfterCallCard item={ITEM} actions={a} />);
    fireEvent.keyDown(window, { key: "Escape" });
    expect(a.onClose).toHaveBeenCalledTimes(1);
    const card = screen.getByTestId("after-call-card");
    fireEvent.pointerDown(card, { button: 0, clientX: 300, pointerId: 1, pointerType: "mouse" });
    fireEvent.mouseDown(card, { button: 0, screenX: 300, screenY: 40 });
    fireEvent.pointerMove(card, { clientX: 100, pointerId: 1, pointerType: "mouse" });
    fireEvent.mouseMove(window, { buttons: 1, screenX: 100, screenY: 40 });
    expect(card.style.transform).toBe("");
    fireEvent.pointerUp(card, { clientX: 100, pointerId: 1, pointerType: "mouse" });
    fireEvent.mouseUp(window);
    expect(a.onClose).toHaveBeenCalledTimes(1);
    expect(callsOf("pill_drag")).toHaveLength(1);
  });

  it("the 8 s line starts from the time left; the first card says where to change it; the name or Call", () => {
    const { container, rerender } = render(<AfterCallCard item={ITEM} hint actions={cardActions()} now={Date.parse("2026-11-17T10:04:24Z")} />);
    const line = container.querySelector<HTMLElement>(".el-aftercall__line > span")!;
    expect(line.style.animationDuration).toBe("4s");
    expect(line.style.getPropertyValue("--from")).toBe("0.5");
    expect(screen.getByTestId("call-hint")).toHaveTextContent("You can change this in Settings › After each call.");
    rerender(<AfterCallCard item={{ ...ITEM, callerName: null }} actions={cardActions()} />);
    expect(screen.getByRole("region", { name: "Call" })).toBeInTheDocument();
    expect(screen.queryByTestId("call-hint")).toBeNull();
  });

  it("held by the core (its menu open), the line stands still where it was, then runs on from there", () => {
    const now = Date.parse("2026-11-17T10:04:24Z");
    const card = (left: number, at: number) => <AfterCallCard item={{ ...ITEM, deadlineAt: new Date(at + left).toISOString() }} actions={cardActions()} now={at} />;
    const { container, rerender } = render(card(4_000, now));
    const line = () => container.querySelector<HTMLElement>(".el-aftercall__line > span")!;
    const before = line();
    rerender(card(60_000, now));
    expect(line(), "the same line, not a new one from full").toBe(before);
    expect(line().style.animationDuration).toBe("4s");
    expect(line().style.getPropertyValue("--from")).toBe("0.5");
    expect(line().style.animationPlayState).toBe("paused");
    rerender(card(4_000, now + 20_000));
    expect(line()).not.toBe(before);
    expect(line().style.animationDuration).toBe("4s");
    expect(line().style.getPropertyValue("--from")).toBe("0.5");
    expect(line().style.animationPlayState).toBe("");
  });
});

describe("the after-call stack", () => {
  const STATE: AfterCallState = { ask: ITEM, hint: false, held: [], done: null, group: null };
  const done = (kind: "transcribe" | "audio" | "delete", offerAlways: "always_audio" | null = null) => ({
    kind, id: "p1", title: null, callerName: "Omar Farooq", sourceApp: "whatsapp", mode: "call" as const, durationMs: 44_000, until: "2026-11-17T10:05:00Z", offerAlways,
  });

  it("each answer goes to the core as the card's choice: Transcribe and Delete; the × answers nothing", async () => {
    respond("call_card_answer", null);
    respond("call_card_hide", null);
    render(<AfterCallStack state={STATE} onGone={() => undefined} />);
    for (const name of ["Transcribe", "Close", "Delete"]) {
      fireEvent.click(screen.getByRole("button", { name }));
      await act(flushAsync);
    }
    expect(callsOf("call_card_answer")).toEqual([{ id: "p1", choice: "transcribe" }, { id: "p1", choice: "delete" }]);
    expect(callsOf("call_card_hide")).toEqual([{ ids: ["p1"] }]);
    expect(callsOf("pending_keep")).toEqual([]);
  });

  it("the mouse over a confirmation or the grouped card holds its Undo time, and leaving lets it count on", async () => {
    respond("call_undo_hover", null);
    const { unmount } = render(<AfterCallStack state={{ ...STATE, ask: null, done: done("delete") }} onGone={() => undefined} />);
    fireEvent.pointerEnter(screen.getByTestId("call-done"));
    fireEvent.pointerLeave(screen.getByTestId("call-done"));
    await act(flushAsync);
    expect(callsOf("call_undo_hover")).toEqual([{ over: true }, { over: false }]);
    unmount();
    render(<AfterCallStack state={{ ...STATE, ask: null, group: { count: 2, until: "2026-11-17T10:05:00Z", calls: [done("audio"), { ...done("delete"), id: "p2" }] } }} onGone={() => undefined} />);
    fireEvent.pointerEnter(screen.getByTestId("call-group"));
    await act(flushAsync);
    expect(callsOf("call_undo_hover").at(-1)).toEqual({ over: true });
  });

  it("says why when an answer fails, and the card stays", async () => {
    fail("call_card_answer", "This recording is no longer waiting.");
    render(<AfterCallStack state={STATE} onGone={() => undefined} />);
    fireEvent.click(screen.getByRole("button", { name: "Transcribe" }));
    await act(flushAsync);
    expect(screen.getByRole("alert")).toHaveTextContent("This recording is no longer waiting.");
    expect(screen.getByTestId("after-call-card")).toBeInTheDocument();
  });

  it.each([["transcribe", "Transcribing…"], ["audio", "Saved as audio"], ["delete", "Deleted"]] as const)("after %s: %s with Undo, which goes to the core", async (kind, words) => {
    respond("call_undo", null);
    respond("call_done_transcribe", null);
    render(<AfterCallStack state={{ ...STATE, ask: null, done: done(kind) }} onGone={() => undefined} />);
    const line = screen.getByTestId("call-done");
    expect(line).toHaveTextContent(words);
    expect(line).toHaveTextContent("Omar Farooq");
    expect(within(line).queryByRole("button", { name: "Transcribe" }) !== null).toBe(kind === "audio");
    if (kind === "audio") {
      fireEvent.click(within(line).getByRole("button", { name: "Transcribe" }));
      await act(flushAsync);
      expect(callsOf("call_done_transcribe")).toEqual([{ id: "p1" }]);
    }
    fireEvent.click(within(line).getByRole("button", { name: "Undo" }));
    await act(flushAsync);
    expect(callsOf("call_undo")).toEqual([{ id: "p1" }]);
  });

  it("Always do this? [Yes] once, under the confirmation, naming the setting it sets", async () => {
    respond("call_always", null);
    const { rerender } = render(<AfterCallStack state={{ ...STATE, ask: null, done: { ...done("transcribe"), offerAlways: "always_transcribe" } }} onGone={() => undefined} />);
    expect(screen.getByTestId("call-always")).toHaveTextContent("Always do this? Transcribe every call");
    rerender(<AfterCallStack state={{ ...STATE, ask: null, done: done("delete") }} onGone={() => undefined} />);
    expect(screen.queryByTestId("call-always")).toBeNull();
    rerender(<AfterCallStack state={{ ...STATE, ask: null, done: done("audio", "always_audio") }} onGone={() => undefined} />);
    expect(screen.getByTestId("call-always")).toHaveTextContent("Always do this? Save audio only");
    fireEvent.click(screen.getByRole("button", { name: "Yes" }));
    await act(flushAsync);
    expect(callsOf("call_always")).toEqual([{ id: "p1", value: "always_audio" }]);
  });

  it("offers a rule for the contact or the app once (2.0.0-x): Yes makes it, No turns it down, each through the core", async () => {
    respond("call_rule_offer", null);
    const offer = { kind: "contact" as const, name: "Omar Farooq", action: "always_transcribe" as const };
    const { rerender } = render(<AfterCallStack state={{ ...STATE, ask: null, done: { ...done("transcribe"), offerRule: offer } }} onGone={() => undefined} />);
    const line = screen.getByTestId("call-rule-offer");
    expect(line).toHaveTextContent("Always transcribe calls with Omar Farooq?");
    fireEvent.click(within(line).getByRole("button", { name: "Yes" }));
    await act(flushAsync);
    rerender(<AfterCallStack state={{ ...STATE, ask: null, done: { ...done("audio"), offerRule: { kind: "source", sourceApp: "zoom", action: "always_audio" } } }} onGone={() => undefined} />);
    expect(screen.getByTestId("call-rule-offer")).toHaveTextContent("Always save audio only for Zoom calls?");
    fireEvent.click(within(screen.getByTestId("call-rule-offer")).getByRole("button", { name: "No" }));
    await act(flushAsync);
    expect(callsOf("call_rule_offer")).toEqual([{ id: "p1", yes: true }, { id: "p1", yes: false }]);
    // Never beside "Always do this?", and nothing without an offer (an older core sends none).
    rerender(<AfterCallStack state={{ ...STATE, ask: null, done: { ...done("audio", "always_audio"), offerRule: offer } }} onGone={() => undefined} />);
    expect(screen.getByTestId("call-always")).toBeInTheDocument();
    expect(screen.queryByTestId("call-rule-offer")).toBeNull();
    rerender(<AfterCallStack state={{ ...STATE, ask: null, done: done("audio") }} onGone={() => undefined} />);
    expect(screen.queryByTestId("call-rule-offer")).toBeNull();
  });

  it("an offer's Yes that can't be saved now says why (offline: nothing is saved or turned down)", async () => {
    fail("call_rule_offer", "Your call rules can't be changed now. Try again when you're online.");
    render(<AfterCallStack state={{ ...STATE, ask: null, done: { ...done("audio"), offerRule: { kind: "contact", name: "Omar Farooq", action: "always_audio" } } }} onGone={() => undefined} />);
    expect(screen.getByTestId("call-rule-offer")).toHaveTextContent("Always save audio only for calls with Omar Farooq?");
    fireEvent.click(within(screen.getByTestId("call-rule-offer")).getByRole("button", { name: "Yes" }));
    await act(flushAsync);
    expect(screen.getByRole("alert")).toHaveTextContent("Try again when you're online.");
  });

  it("a new call inside the 5 s keeps the earlier Undo: each call in the grouped card has its own, and Stop and delete's too", async () => {
    respond("call_undo", null);
    respond("call_done_transcribe", null);
    const calls = [{ ...done("audio"), id: "a", callerName: "Omar Khan" }, { ...done("delete"), id: "b", callerName: "A very long name that would not fit beside its buttons at all" }];
    render(<AfterCallStack state={{ ask: null, hint: false, held: [], done: null, group: { count: 2, until: "2026-11-17T10:05:00Z", calls } }} onGone={() => undefined} />);
    const rows = screen.getAllByTestId("call-group-row");
    expect(rows.map((r) => r.textContent)).toEqual(["Saved as audioOmar KhanTranscribeUndo", "DeletedA very long name that would not fit beside its buttons at allUndo"]);
    expect(screen.getByTestId("call-group")).not.toHaveTextContent("calls saved as audio");
    fireEvent.click(within(rows[1]).getByRole("button", { name: "Undo: A very long name that would not fit beside its buttons at all" }));
    await act(flushAsync);
    fireEvent.click(within(rows[0]).getByRole("button", { name: "Transcribe" }));
    await act(flushAsync);
    expect(callsOf("call_undo")).toEqual([{ id: "b" }]);
    expect(callsOf("call_done_transcribe")).toEqual([{ id: "a" }]);
    // The name has a line of its own under what was done, never squeezed beside the buttons.
    expect(rows[1].querySelector(".el-aftercall__done-text")!.children).toHaveLength(2);
  });

  it("the reopened card keeps the rest of the group under it, every Delete with its Undo; 5 calls show the oldest Delete", async () => {
    respond("call_undo", null);
    const del = { ...done("delete"), id: "del", callerName: "Muneeb" };
    render(<AfterCallStack state={{ ask: ITEM, hint: false, held: [del], done: null, group: null }} onGone={() => undefined} />);
    expect(screen.getByTestId("call-held")).toHaveTextContent("DeletedMuneeb");
    fireEvent.click(screen.getByRole("button", { name: "Undo: Muneeb" }));
    await act(flushAsync);
    expect(callsOf("call_undo")).toEqual([{ id: "del" }]);
  });

  it("every Delete row shows; only kept rows fold into +N more; a mixed group says how many calls", () => {
    const calls = [{ ...done("delete"), id: "d1", callerName: "Oldest" }, ...["a1", "a2", "a3", "a4"].map((id) => ({ ...done("audio"), id, callerName: id }))];
    render(<AfterCallStack state={{ ask: null, hint: false, held: [], done: null, group: { count: 5, until: "2026-11-17T10:05:00Z", calls } }} onGone={() => undefined} />);
    expect(screen.getAllByTestId("call-group-row").map((r) => r.querySelector(".el-aftercall__done-name")!.textContent)).toEqual(["Oldest", "a3", "a4"]);
    expect(screen.getByTestId("call-more")).toHaveTextContent("+2 more");
    expect(screen.getByTestId("call-group").querySelector(".el-aftercall__headline")).toHaveTextContent(/^5 calls$/);
  });

  it("back to back: one grouped card, never a stack; Review opens the Library", async () => {
    respond("call_group_close", null);
    const onGone = vi.fn();
    const all = ["g1", "g2", "g3"].map((id) => ({ ...done("audio"), id }));
    render(<AfterCallStack state={{ ask: null, hint: false, held: [], done: done("audio"), group: { count: 3, until: "2026-11-17T10:05:00Z", calls: all } }} onGone={onGone} />);
    expect(screen.getByTestId("call-group")).toHaveTextContent("3 calls saved as audio");
    expect(screen.getAllByTestId("call-group-row")).toHaveLength(3);
    expect(screen.queryByTestId("call-done")).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: "Review" }));
    await act(flushAsync);
    expect(callsOf("call_group_close")).toEqual([{ review: true }]);
    expect(onGone).toHaveBeenCalledWith("group");
  });
});

describe("the windows with the flags", () => {
  const REC: RecordingState = {
    active: true, paused: false, elapsedMs: 134_000, sourceApp: "whatsapp", mode: "call", captions: false, levels: [0, 0],
    auto: true, hidden: false, language: null, bluetoothMic: false, screens: null,
  };

  it("ui_v2.recording_controls draws the new pill in the pill window", async () => {
    respond("ui_flags", { ui_flags: { "ui_v2.recording_controls": true } });
    respond("recording_state", REC);
    respond("set_hit_regions", null);
    respond("window_ready", null);
    render(<PillApp />);
    await act(flushAsync);
    await act(() => emitEvent("pill:visibility", true));
    await act(flushAsync);
    expect(await screen.findByTestId("recording-pill-v2")).toBeInTheDocument();
    expect(screen.queryByTestId("recording-pill")).toBeNull();
  });

  it("ui_v2.recording_controls: Capture screen now's tip gives this computer's keys for it, as Settings writes them", async () => {
    respond("ui_flags", { ui_flags: { "ui_v2.recording_controls": true } });
    respond("recording_state", { ...REC, screens: { on: true, reason: null, count: 0 } });
    respond("set_hit_regions", null);
    respond("window_ready", null);
    respond("pill_expanded", null);
    respond("get_settings", makeSettings({ shortcuts: { ...makeSettings().shortcuts, capture_screen: "CommandOrControl+Control+Alt+M" } }));
    respond("window_appearance", { material: "none", accent: null, platform: "macos" });
    render(<PillApp />);
    await act(flushAsync);
    await act(() => emitEvent("pill:visibility", true));
    await act(flushAsync);
    fireEvent.click(await screen.findByRole("button", { name: /Show the controls$/ }));
    await act(flushAsync);
    await waitFor(() => expect(screen.getByRole("button", { name: "Capture screen now" })).toHaveAttribute("data-tip", "Capture screen now (⌃⌥⌘M)"));
  });

  it("ui_v2.recording_controls: the new pill shows the core's not-recorded warning and grows for it with the menu", async () => {
    respond("ui_flags", { ui_flags: { "ui_v2.recording_controls": true } });
    const missing = [{ kind: "system_audio" as const, sentence: "The other side isn't being recorded. Allow System Audio Recording for EchoLedger.", otherSide: "permission" as const }];
    respond("recording_state", { ...REC, missing });
    respond("set_hit_regions", null);
    respond("window_ready", null);
    respond("pill_expanded", null);
    render(<PillApp />);
    await act(flushAsync);
    await act(() => emitEvent("pill:visibility", true));
    await act(flushAsync);
    expect(await screen.findByTestId("missing-permission")).toHaveTextContent("The other side isn't being recorded");
    fireEvent.click(screen.getByRole("button", { name: /Show the controls$/ }));
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    await act(flushAsync);
    expect(screen.getByRole("menu")).toBeInTheDocument();
    expect(screen.getByTestId("missing-permission")).toBeInTheDocument();
    expect(callsOf("pill_expanded").at(-1)).toEqual({ expanded: true, warning: true });
  });

  it("ui_v2.recording_controls: a press that can't keep a screen, or came to nothing, says why in the pill", async () => {
    respond("ui_flags", { ui_flags: { "ui_v2.recording_controls": true } });
    respond("recording_state", { ...REC, screens: { on: false, reason: "you", count: 1 } });
    respond("set_hit_regions", null);
    respond("window_ready", null);
    respond("pill_expanded", null);
    fail("screens_capture_now", "Screens are paused. Turn them on to capture this screen.");
    render(<PillApp />);
    await act(flushAsync);
    await act(() => emitEvent("pill:visibility", true));
    await act(flushAsync);
    fireEvent.click(await screen.findByRole("button", { name: /Show the controls$/ }));
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "Capture screen now" }));
    // The command module is loaded on first use (a dynamic import, slow on a busy machine), then the core is asked.
    await waitFor(() => expect(callsOf("screens_capture_now")).toHaveLength(1), { timeout: 10_000 });
    await waitFor(() => expect(screen.getByRole("button", { name: /controls$/ })).toHaveTextContent("Screens are paused. Turn them on to capture this screen."));
    expect(screen.queryByRole("button", { name: /Try again$/ }), "the line says what to do: a press again won't help").toBeNull();
    await act(() => emitEvent("screens:missed", { text: "Couldn't capture the screen. Try again." }));
    expect(screen.getByRole("button", { name: /controls$/ })).toHaveTextContent("Couldn't capture the screen. Try again.");
    respond("screens_capture_now", { ...REC, screens: { on: true, reason: null, count: 2 } });
    fireEvent.click(screen.getByRole("button", { name: /Try again$/ }));
    await waitFor(() => expect(callsOf("screens_capture_now")).toHaveLength(2));
  });

  it("ui_v2.recording_controls: a failed press in other words than the core's own says the calm line, never them", async () => {
    respond("ui_flags", { ui_flags: { "ui_v2.recording_controls": true } });
    respond("recording_state", { ...REC, screens: { on: true, reason: null, count: 1 } });
    respond("set_hit_regions", null);
    respond("window_ready", null);
    respond("pill_expanded", null);
    fail("screens_capture_now", "IO error: broken pipe (os error 32)");
    render(<PillApp />);
    await act(flushAsync);
    await act(() => emitEvent("pill:visibility", true));
    await act(flushAsync);
    fireEvent.click(await screen.findByRole("button", { name: /Show the controls$/ }));
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "Capture screen now" }));
    await waitFor(() => expect(screen.getByRole("button", { name: /controls$/ })).toHaveTextContent("Couldn't capture the screen"), { timeout: 10_000 });
    expect(screen.getByRole("button", { name: /controls$/ })).not.toHaveTextContent("IO error");
    expect(screen.getByRole("button", { name: /Try again$/ })).toBeInTheDocument();
  });

  it("ui_v2.recording_controls: Capture slides automatically switches it for this app in the core", async () => {
    respond("ui_flags", { ui_flags: { "ui_v2.recording_controls": true } });
    respond("recording_state", { ...REC, screens: { on: true, reason: null, count: 2 }, screensAuto: true });
    respond("set_hit_regions", null);
    respond("window_ready", null);
    respond("pill_expanded", null);
    respond("screens_set_automatic", { ...REC, screens: { on: true, reason: null, count: 2 }, screensAuto: false });
    render(<PillApp />);
    await act(flushAsync);
    await act(() => emitEvent("pill:visibility", true));
    await act(flushAsync);
    fireEvent.click(await screen.findByRole("button", { name: /Show the controls$/ }));
    await act(flushAsync);
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    await act(flushAsync);
    fireEvent.click(screen.getByRole("menuitemcheckbox", { name: "Capture slides automatically" }));
    await act(flushAsync);
    await waitFor(() => expect(callsOf("screens_set_automatic")).toEqual([{ on: false }]));
    expect(callsOf("screens_pause"), "never the recording's pause of screens").toEqual([]);
  });

  it("ui_v2.recording_controls: the new pill's menu is drawn only once the window has grown for it", async () => {
    respond("ui_flags", { ui_flags: { "ui_v2.recording_controls": true } });
    respond("recording_state", REC);
    respond("set_hit_regions", null);
    respond("window_ready", null);
    let grown: () => void = () => undefined;
    respondWith("pill_expanded", () => new Promise<void>((r) => { grown = r; }));
    render(<PillApp />);
    await act(flushAsync);
    await act(() => emitEvent("pill:visibility", true));
    await act(flushAsync);
    fireEvent.click(await screen.findByRole("button", { name: /Show the controls$/ }));
    await act(flushAsync);
    expect(callsOf("pill_expanded"), "the controls fit the pill's row").toEqual([]);
    fireEvent.click(screen.getByRole("button", { name: "More" }));
    await act(flushAsync);
    expect(callsOf("pill_expanded")).toEqual([{ expanded: true, warning: false }]);
    expect(screen.queryByRole("menu"), "not drawn before the window has room").toBeNull();
    await act(async () => grown());
    expect(await screen.findByRole("menu")).toBeInTheDocument();
    expect(callsOf("pill_expanded"), "asked once, before; never again after the draw").toHaveLength(1);
  });

  it("ui_v2.after_call draws the new card in the after-call window", async () => {
    respond("ui_flags", { ui_flags: { "ui_v2.after_call": true } });
    respond("after_call_state", { ask: ITEM, hint: false, held: [], done: null, group: null });
    respond("set_hit_regions", null);
    respond("window_ready", null);
    render(<ReviewApp />);
    await act(flushAsync);
    await act(flushAsync);
    expect(await screen.findByTestId("after-call-card")).toBeInTheDocument();
  });
});

describe("the new after-call card in the main window's language (STO-C)", () => {
  afterEach(() => {
    localStorage.clear();
    resetLanguageForTests();
  });

  it("speaks Urdu right to left: the card, its confirmation and its buttons", async () => {
    resetLanguageForTests(JSON.parse(readFileSync(join(__dirname, "../../i18n/ur.json"), "utf8")) as Record<string, string>);
    localStorage.setItem(KEPT_LANGUAGE_KEY, JSON.stringify({ on: true, account: "ur" }));
    respond("ui_flags", { ui_flags: { "ui_v2.after_call": true } });
    respond("after_call_state", { ask: ITEM, hint: false, held: [], done: null, group: null });
    respond("set_hit_regions", null);
    respond("window_ready", null);
    render(<ReviewApp />);
    await act(flushAsync);
    await act(flushAsync);
    const card = await screen.findByTestId("after-call-card");
    expect(document.documentElement).toHaveAttribute("dir", "rtl");
    expect(card).not.toHaveAttribute("lang", "en");
    expect(within(card).getByRole("button", { name: "ٹرانسکرائب کریں" })).toBeInTheDocument();
    expect(card.querySelector(".el-aftercall__name")!.getAttribute("title")).not.toMatch(/Rename/);
    await act(() => emitEvent("aftercall:state", { ask: null, hint: false, held: [], done: { kind: "audio", id: "p1", title: null, callerName: "Omar", sourceApp: "zoom", mode: "call", durationMs: 1000, until: new Date(Date.now() + 8000).toISOString(), offerAlways: null }, group: null }));
    await act(flushAsync);
    const done = screen.getByTestId("call-done");
    expect(done).not.toHaveAttribute("lang", "en");
    expect(done).toHaveTextContent("آڈیو محفوظ ہو گئی");
  });
});

describe("flags reach the overlay windows on their next show", () => {
  const REC_ON: RecordingState = {
    active: true, paused: false, elapsedMs: 10_000, sourceApp: "zoom", mode: "call", captions: false, levels: [0, 0],
    auto: true, hidden: false, language: null, bluetoothMic: false, screens: null,
  };

  it("the pill: a flag turned on between two recordings shows the new pill on the next one, never mid-recording", async () => {
    respond("ui_flags", { ui_flags: {} });
    respond("recording_state", { ...REC_ON, active: false });
    respond("set_hit_regions", null);
    respond("window_ready", null);
    render(<PillApp />);
    await act(flushAsync);
    await act(() => emitEvent("recording:state", REC_ON));
    await act(flushAsync);
    expect(screen.getByTestId("recording-pill")).toBeInTheDocument();
    respond("ui_flags", { ui_flags: { "ui_v2.recording_controls": true } });
    await act(() => emitEvent("recording:state", { ...REC_ON, elapsedMs: 11_000 }));
    await act(flushAsync);
    expect(screen.getByTestId("recording-pill")).toBeInTheDocument();
    await act(() => emitEvent("recording:state", { ...REC_ON, active: false }));
    await act(flushAsync);
    await act(() => emitEvent("recording:state", REC_ON));
    await act(flushAsync);
    expect(await screen.findByTestId("recording-pill-v2")).toBeInTheDocument();
    expect(callsOf("ui_flags")).toHaveLength(3);
  });

  it("the after-call window: switching back to classic between two shows draws the classic card next time", async () => {
    respond("ui_flags", { ui_flags: { "ui_v2.after_call": true } });
    respond("after_call_state", { ask: null, hint: false, held: [], done: null, group: null });
    respond("set_hit_regions", null);
    respond("window_ready", null);
    render(<ReviewApp />);
    await act(flushAsync);
    await act(() => emitEvent("aftercall:state", { ask: ITEM, hint: false, held: [], done: null, group: null }));
    await act(flushAsync);
    expect(await screen.findByTestId("after-call-card")).toBeInTheDocument();
    respond("ui_flags", { ui_flags: {}, ui_classic: true });
    await act(() => emitEvent("aftercall:state", { ask: null, hint: false, held: [], done: null, group: null }));
    await act(flushAsync);
    await act(() => emitEvent("aftercall:state", { ask: { ...ITEM, id: "p9" }, hint: false, held: [], done: null, group: null }));
    await act(flushAsync);
    expect(screen.queryByTestId("after-call-card")).toBeNull();
    expect(document.querySelector(".review-root .call-card")!.textContent).toMatch(/Omar Farooq/);
  });
});

describe("the account's storage on the pill (STO-C)", () => {
  it("says Storage almost full or Storage full beside the call while recording", () => {
    const { rerender } = render(<RecordingPill model={{ ...MODEL, storage: "urgent" }} actions={actions()} />);
    expect(screen.getByTestId("pill-storage")).toHaveTextContent("Storage almost full");
    expect(screen.getByText("Omar")).toBeInTheDocument();
    rerender(<RecordingPill model={{ ...MODEL, storage: "full" }} actions={actions()} />);
    expect(screen.getByTestId("pill-storage")).toHaveTextContent("Storage full");
    rerender(<RecordingPill model={{ ...MODEL, storage: null }} actions={actions()} />);
    expect(screen.queryByTestId("pill-storage")).toBeNull();
  });
});

describe("the pill in an Urdu window (BA-07, the call menu's words)", () => {
  afterEach(() => resetLanguageForTests());

  it("its controls and its call menu, the share times included, speak Urdu and nothing on the menu says it is English", async () => {
    const { setLanguage, t } = await import("../../i18n");
    await setLanguage("ur", { root: false });
    render(<RecordingPill model={{ ...MODEL, assistHidden: true }} actions={{ ...actions(), onShowAssist: vi.fn(), onHideFromShares: vi.fn() }} />);
    fireEvent.click(screen.getByRole("button", { name: /^ریکارڈنگ \u2068?02:14/ }));
    for (const name of ["ریکارڈنگ روکیں", "بند کریں اور محفوظ کریں", "کیپشنز آن کریں", "ابھی اسکرین کیپچر کریں", "مزید"]) {
      expect(screen.getByRole("button", { name })).toBeInTheDocument();
    }
    fireEvent.click(screen.getByRole("button", { name: "مزید" }));
    const menu = screen.getByRole("menu", { name: "مزید" });
    expect(menu).not.toHaveAttribute("lang");
    // The card's line in the name the app says now (with ca_names, "Show the assistant card").
    expect(menuItems(menu)).toEqual([
      "اس کال کو ٹرانسکرائب کریں", "صرف آڈیو محفوظ کریں", "کیپشنز دکھائیں", t("Show Live Assist card"), "ابھی اسکرین کیپچر کریں",
      "سلائیڈز خود بخود کیپچر کریں", "اسکرین شیئرز سے چھپائیں ›", "بند کریں اور حذف کریں",
    ]);
    fireEvent.click(within(menu).getByRole("menuitem", { name: /اسکرین شیئرز سے چھپائیں/ }));
    const shares = screen.getByRole("menu", { name: "اسکرین شیئرز سے چھپائیں" });
    // The sub-menu's name sits in its own direction inside the sentence (the catalogue isolates a value).
    expect(within(shares).getByRole("menuitem", { name: /^\u2068?اسکرین شیئرز سے چھپائیں\u2069?: مزید پر واپس$/ })).toBeInTheDocument();
    expect(shares).toHaveTextContent("مرکزی ونڈو۔ یہ کنٹرولز ہمیشہ نظر آتے ہیں۔");
    expect(menuItems(shares)).toEqual(expect.arrayContaining(["15 منٹ کے لیے", "1 گھنٹے کے لیے", "جب تک میں ایپ بند نہ کروں", "جب تک میں بند نہ کروں", "دیکھیں کہ شیئر میں کیا نظر آتا ہے…"]));
    expect(shares.textContent).not.toMatch(/[A-Za-z]{3,}/);
  });
});
