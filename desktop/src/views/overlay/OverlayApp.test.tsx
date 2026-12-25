import { afterAll, afterEach, beforeAll, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { readFileSync } from "node:fs";
import OverlayApp, { captionFontPx, captionStyleVars, isIdle } from "./OverlayApp";
import { callsOf, currentWindow, emitEvent, fail, listen, listenerCount, pushChannelMessage, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeSettings } from "../../test/fixtures";
import { language, resetLanguageForTests } from "../../i18n";
import { KEPT_LANGUAGE_KEY } from "../../i18n/language";
import { oldNameNow, runHas } from "../../test/caFlags";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);
vi.mock("@tauri-apps/api/webviewWindow", async () => (await import("../../test/tauri")).windowModule);

class NoopResizeObserver {
  observe() {}
  unobserve() {}
  disconnect() {}
}

async function renderOverlay() {
  const view = render(<OverlayApp />);
  await waitFor(() => expect(callsOf("subscribe_captions")).toHaveLength(1));
  return view;
}

const final = (channel: number, speaker: string, text: string) => ({ kind: "final", channel, speaker, text, startMs: 0, endMs: 1_000 });
const root = (container: HTMLElement) => container.querySelector(".overlay-root") as HTMLElement;
const body = () => screen.getByTestId("caption-body");
const longLine = (n: number) =>
  `Turn ${n}: we went through the second quarter invoice line by line and agreed to send the corrected copy by Friday, ` +
  `see https://files.example.test/shared/invoices/2026/q2/corrected-copy-with-a-very-long-unbroken-path-${n}.pdf`;

/** jsdom has no layout: give the caption body the scroll metrics a real window would have. */
function setScrollMetrics(el: HTMLElement, metrics: { scrollHeight: number; clientHeight: number }) {
  Object.defineProperty(el, "scrollHeight", { configurable: true, get: () => metrics.scrollHeight });
  Object.defineProperty(el, "clientHeight", { configurable: true, get: () => metrics.clientHeight });
}

function userScroll(el: HTMLElement, top: number) {
  el.scrollTop = top;
  fireEvent.scroll(el);
}

function baseResponses() {
  respond("subscribe_captions", undefined);
  respond("overlay_set_hit_regions", undefined);
  respond("get_settings", makeSettings());
  respond("hide_captions", {});
  respond("copy_last_minutes", "text");
  respond("overlay_drag", undefined);
  respond("overlay_resize", undefined);
  respond("overlay_reset_place", undefined);
}

describe("caption overlay", () => {
  beforeEach(() => {
    resetTauriMock();
    vi.stubGlobal("ResizeObserver", NoopResizeObserver);
    baseResponses();
  });

  afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
  });

  it("subscribes to caption events, overlay visibility and settings changes on mount", async () => {
    await renderOverlay();
    expect(Object.keys(callsOf("subscribe_captions")[0])).toEqual(["onEvent"]);
    expect(listen).toHaveBeenCalledWith("overlay:visibility", expect.any(Function));
    expect(listen).toHaveBeenCalledWith("settings:changed", expect.any(Function));
    expect(callsOf("get_settings")).toHaveLength(1);
  });

  it("starts hidden with a listening placeholder", async () => {
    const { container } = await renderOverlay();
    expect(root(container)).toHaveClass("overlay-hidden");
    expect(screen.getByText("Listening…")).toBeInTheDocument();
    expect(screen.getByText("Captions")).toBeInTheDocument();
  });

  it("shows and hides in response to the visibility event", async () => {
    const { container } = await renderOverlay();
    await emitEvent("overlay:visibility", true);
    expect(root(container)).not.toHaveClass("overlay-hidden");
    await emitEvent("overlay:visibility", false);
    expect(root(container)).toHaveClass("overlay-hidden");
  });

  it("becomes visible and shows the live indicator when a live status arrives", async () => {
    const { container } = await renderOverlay();
    await pushChannelMessage({ kind: "status", live: true, recording: true, provider: "assemblyai", message: null });
    expect(root(container)).not.toHaveClass("overlay-hidden");
    expect(screen.getByText("Live")).toBeInTheDocument();
    expect(container.querySelector(".overlay-head .status-dot")).toHaveClass("live");
  });

  it("does not become visible on a non-live status", async () => {
    const { container } = await renderOverlay();
    await pushChannelMessage({ kind: "status", live: false, recording: false, provider: null, message: null });
    expect(root(container)).toHaveClass("overlay-hidden");
    expect(screen.getByText("Captions")).toBeInTheDocument();
  });

  it("renders partial text per channel, labelled Me and Client", async () => {
    const { container } = await renderOverlay();
    await pushChannelMessage({ kind: "partial", channel: 1, speaker: "Me", text: "hello th" });
    await pushChannelMessage({ kind: "partial", channel: 2, speaker: "Client", text: "good mor" });
    const lines = [...container.querySelectorAll(".caption-line.partial")];
    expect(lines.map((l) => l.textContent)).toEqual(["Mehello th", "Clientgood mor"]);
    expect(screen.queryByText("Listening…")).not.toBeInTheDocument();
  });

  it("promotes a final turn, clears that channel's partial and styles speakers by channel", async () => {
    const { container } = await renderOverlay();
    await pushChannelMessage({ kind: "partial", channel: 2, speaker: "Client", text: "good mor" });
    await pushChannelMessage(final(2, "Client", "Good morning."));
    expect(container.querySelectorAll(".caption-line.partial")).toHaveLength(0);
    const words = screen.getByText("Good morning.");
    // The words in their own direction: in an Urdu window an English line keeps its "." and "?" at its own end.
    expect(words).toHaveAttribute("dir", "auto");
    const line = words.closest(".caption-line")!;
    expect(line.querySelector(".who")).toHaveClass("spk-2");
    expect(line.querySelector(".who")).toHaveTextContent("Client");
    // The room after the name is on its end side, so an Urdu window keeps it between the name and the words.
    const { readFileSync } = await import("node:fs");
    const { dirname, join } = await import("node:path");
    const { fileURLToPath } = await import("node:url");
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "..", "styles.css"), "utf8");
    expect(css).toContain(".caption-line .who { font-size: var(--text-xs); font-weight: 600; margin-inline-end: var(--space-2); }");
    await pushChannelMessage(final(1, "Me", "Hi there."));
    expect(screen.getByText("Hi there.").closest(".caption-line")!.querySelector(".who")).toHaveClass("spk-1");
  });

  it("keeps earlier final lines in the scrolling body instead of dropping them after three", async () => {
    await renderOverlay();
    for (const n of [1, 2, 3, 4, 5]) await pushChannelMessage(final(1, "Me", `line ${n}`));
    const texts = [...body().querySelectorAll(".caption-line")].map((l) => l.textContent);
    expect(texts).toEqual(["Meline 1", "Meline 2", "Meline 3", "Meline 4", "Meline 5"]);
  });

  it("shows a status message instead of the placeholder", async () => {
    await renderOverlay();
    await pushChannelMessage({ kind: "status", live: false, recording: true, provider: null, message: "Live captions unavailable: no provider key." });
    expect(screen.getByText("Live captions unavailable: no provider key.")).toBeInTheDocument();
    expect(screen.queryByText("Listening…")).not.toBeInTheDocument();
  });

  it("clears every line, partial and message on a clear event", async () => {
    const { container } = await renderOverlay();
    await pushChannelMessage(final(1, "Me", "something said"));
    await pushChannelMessage({ kind: "partial", channel: 2, speaker: "Client", text: "and more" });
    await pushChannelMessage({ kind: "status", live: true, recording: true, provider: "assemblyai", message: "note" });
    await pushChannelMessage({ kind: "clear" });
    expect(screen.getByText("Listening…")).toBeInTheDocument();
    expect(container.querySelectorAll(".caption-line")).toHaveLength(1);
    expect(screen.getByText("Captions")).toBeInTheDocument();
  });

  it("offers Retry while captions reconnect or aren't available, and never shows it while live", async () => {
    respond("retry_captions", {});
    await renderOverlay();
    await pushChannelMessage({ kind: "status", live: false, recording: true, provider: null, message: "Connecting…" });
    expect(screen.getByText("Connecting…")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Try again" })).not.toBeInTheDocument();
    await pushChannelMessage({ kind: "status", live: false, recording: true, provider: null, message: "Captions paused · reconnecting", retry: true });
    expect(screen.getByText("Captions paused · reconnecting")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    await waitFor(() => expect(callsOf("retry_captions")).toHaveLength(1));
    await pushChannelMessage({ kind: "status", live: true, recording: true, provider: "assemblyai", message: null });
    expect(screen.queryByText("Captions paused · reconnecting")).not.toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Try again" })).not.toBeInTheDocument();
  });

  it("names the plan that has live captions when the plan refused them, and opens the plans only on See plans", async () => {
    respond("see_plans", undefined);
    await renderOverlay();
    await pushChannelMessage({ kind: "status", live: false, recording: true, provider: null, message: "Captions aren't available right now. Your recording is safe.", retry: true, plan: { plan: "pro", name: "Pro" } });
    expect(screen.getByTestId("caption-stream")).toHaveTextContent("Live captions are in the Pro plan.");
    // In place of Try again, which would only be refused again; nothing opens by itself over the call.
    expect(screen.queryByRole("button", { name: "Try again" })).not.toBeInTheDocument();
    expect(callsOf("see_plans")).toEqual([]);
    fireEvent.click(screen.getByRole("button", { name: "See plans" }));
    await waitFor(() => expect(callsOf("see_plans")).toEqual([{ plan: "pro" }]));
    // Any other status says its own line again.
    await pushChannelMessage({ kind: "status", live: false, recording: true, provider: null, message: "Connecting…" });
    expect(screen.queryByRole("button", { name: "See plans" })).not.toBeInTheDocument();
    expect(screen.getByText("Connecting…")).toBeInTheDocument();
  });

  it("connecting, reconnecting and unavailable are all calm lines, never the error red", async () => {
    await renderOverlay();
    for (const [message, retry] of [["Connecting…", false], ["Captions paused · reconnecting", true], ["Captions aren't available right now. Your recording is safe.", true]] as const) {
      await pushChannelMessage({ kind: "status", live: false, recording: true, provider: null, message, retry });
      const line = screen.getByTestId("caption-stream");
      expect(line).toHaveTextContent(message);
      expect(line).toHaveClass("caption-calm");
    }
    const css = readFileSync(`${(import.meta as ImportMeta & { dirname: string }).dirname}/../../styles.css`, "utf8");
    // The caption window is dark glass in both themes: its own muted text, not the page's.
    expect(css).toMatch(/\.caption-message\.caption-calm \{ color: var\(--glass-muted\);/);
  });

  it("says where the stream stands in the main window's language (Urdu), and keeps the captions' own layout", async () => {
    localStorage.setItem(KEPT_LANGUAGE_KEY, JSON.stringify({ on: true, account: "ur" }));
    try {
      await renderOverlay();
      await waitFor(() => expect(language()).toBe("ur"));
      // The phone's words for the same lines.
      for (const [message, urdu] of [
        ["Connecting…", "رابطہ ہو رہا ہے…"],
        ["Captions paused · reconnecting", "کیپشنز رکے ہوئے ہیں · دوبارہ رابطہ ہو رہا ہے"],
        ["Captions aren't available right now. Your recording is safe.", "کیپشنز ابھی دستیاب نہیں۔ آپ کی ریکارڈنگ محفوظ ہے۔"],
      ] as const) {
        await pushChannelMessage({ kind: "status", live: false, recording: true, provider: null, message, retry: true });
        const line = screen.getByTestId("caption-stream");
        expect(line).toHaveTextContent(urdu);
        expect(line).toHaveAttribute("dir", "auto");
        expect(screen.getByRole("button", { name: "دوبارہ کوشش کریں" })).toBeInTheDocument();
      }
      // A sentence of the server's own is shown as it came.
      await pushChannelMessage({ kind: "status", live: false, recording: true, provider: null, message: "Monthly limit reached", retry: false });
      expect(screen.getByTestId("caption-stream")).toHaveTextContent("Monthly limit reached");
      // The window keeps its own direction: the captions are laid out as before.
      expect(document.documentElement).not.toHaveAttribute("dir", "rtl");
    } finally {
      localStorage.removeItem(KEPT_LANGUAGE_KEY);
      resetLanguageForTests();
    }
  });

  it("says who speaks in the main window's language (Urdu: میں, کلائنٹ), for the words still coming too", async () => {
    localStorage.setItem(KEPT_LANGUAGE_KEY, JSON.stringify({ on: true, account: "ur" }));
    try {
      const { container } = await renderOverlay();
      await waitFor(() => expect(language()).toBe("ur"));
      // The core names the channels in English (audio/types.rs): the captions say them in the window's words.
      await pushChannelMessage(final(2, "Client", "Can you send the estimate?"));
      await pushChannelMessage(final(1, "Me", "Yes, on Monday."));
      await pushChannelMessage({ kind: "partial", channel: 2, speaker: "Client", text: "One change" });
      const who = [...container.querySelectorAll(".caption-line .who")].map((w) => w.textContent);
      expect(who).toEqual(["کلائنٹ", "میں", "کلائنٹ"]);
    } finally {
      localStorage.removeItem(KEPT_LANGUAGE_KEY);
      resetLanguageForTests();
    }
  });

  it("the words still coming read in the glass's muted colour, never faded with opacity (about 5:1 in both themes)", () => {
    const css = readFileSync(`${(import.meta as ImportMeta & { dirname: string }).dirname}/../../styles.css`, "utf8");
    const rule = /\n\.caption-line\.partial \{([^}]*)\}/.exec(css)?.[1] ?? "";
    expect(rule).toMatch(/color: var\(--glass-muted\)/);
    expect(rule).not.toMatch(/opacity: 0\.[0-7]/);
  });

  it("swallows a failing retry_captions call", async () => {
    fail("retry_captions", "window is gone");
    await renderOverlay();
    await pushChannelMessage({ kind: "status", live: false, recording: true, provider: null, message: "Captions aren't available right now. Your recording is safe.", retry: true });
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    await waitFor(() => expect(callsOf("retry_captions")).toHaveLength(1));
    await new Promise((resolve) => setTimeout(resolve, 20));
    expect(screen.getByText("Captions aren't available right now. Your recording is safe.")).toBeInTheDocument();
  });

  it("Esc over the captions hides them, as their × does: the core reads the key for a window that never takes it (PILL-06)", async () => {
    await renderOverlay();
    await emitEvent("overlay:visibility", true);
    await emitEvent("window:escape", null);
    await waitFor(() => expect(callsOf("hide_captions")).toHaveLength(1));
  });

  it("close button calls hide_captions", async () => {
    await renderOverlay();
    fireEvent.click(screen.getByRole("button", { name: "Hide captions" }));
    await waitFor(() => expect(callsOf("hide_captions")).toHaveLength(1));
  });

  it("copy button asks for the last two minutes", async () => {
    await renderOverlay();
    fireEvent.click(screen.getByTitle("Copy last 2 minutes"));
    await waitFor(() => expect(callsOf("copy_last_minutes")).toEqual([{ minutes: 2 }]));
  });

  it("swallows a failing hide_captions call (the runner fails on any unhandled rejection)", async () => {
    fail("hide_captions", "window is gone");
    await renderOverlay();
    fireEvent.click(screen.getByRole("button", { name: "Hide captions" }));
    await waitFor(() => expect(callsOf("hide_captions")).toHaveLength(1));
    await new Promise((resolve) => setTimeout(resolve, 20));
    expect(screen.getByRole("button", { name: "Hide captions" })).toBeInTheDocument();
  });

  it("a press on the grip or the header asks the core for the system's drag, and nothing snaps it anywhere afterwards", async () => {
    // Owner report: dragged, the captions went back to a corner 400 ms later. The core keeps them where they are dropped.
    const { container } = await renderOverlay();
    await act(async () => emitEvent("overlay:visibility", true));
    vi.useFakeTimers({ toFake: ["setTimeout"] });
    await act(async () => {
      fireEvent.pointerDown(screen.getByTitle("Drag"), { button: 0 });
    });
    expect(callsOf("overlay_drag")).toHaveLength(1);
    await act(async () => {
      fireEvent.pointerDown(screen.getByTestId("caption-header"), { button: 0 });
    });
    expect(callsOf("overlay_drag")).toHaveLength(2);
    // A press on one of the header's buttons stays a press on that button.
    await act(async () => {
      fireEvent.pointerDown(screen.getByRole("button", { name: "Hide captions" }), { button: 0 });
    });
    expect(callsOf("overlay_drag")).toHaveLength(2);
    await act(async () => {
      await vi.advanceTimersByTimeAsync(2_000);
    });
    expect(callsOf("overlay_snap")).toHaveLength(0);
    expect(currentWindow.startDragging).not.toHaveBeenCalled();
    // The header takes the press (a hit region), so the drag can start anywhere on it.
    expect(screen.getByTestId("caption-header")).toHaveAttribute("data-hit");
    expect(root(container).querySelectorAll("[data-tauri-drag-region]")).toHaveLength(0);
  });

  it("fills its window while the core resizes it from a press the page never heard (a Mac's panel)", async () => {
    const { container } = await renderOverlay();
    await act(async () => emitEvent("overlay:visibility", true));
    expect(root(container)).not.toHaveClass("sized");
    // The core saw the press over the bottom edge itself and follows the pointer: no pointerdown reached the page.
    await act(async () => emitEvent("overlay:resize", "s"));
    expect(root(container), "filled at once").toHaveClass("sized");
    expect(callsOf("overlay_resize"), "the page asks for nothing").toHaveLength(0);
    vi.useFakeTimers({ toFake: ["setTimeout"] });
    // Let go, as the core saw it (no pointerup reaches a panel that never took the press).
    await act(async () => {
      emitEvent("overlay:resize", null);
      await vi.advanceTimersByTimeAsync(400);
    });
    expect(root(container)).not.toHaveClass("sized");
    vi.useRealTimers();
  });

  it("resizes from any edge or corner, and the captions fill the size the person gave them", async () => {
    const { container } = await renderOverlay();
    await act(async () => emitEvent("overlay:visibility", true));
    const handles = container.querySelectorAll<HTMLElement>(".resize-handle[data-hit]");
    expect([...handles].map((h) => h.dataset.edge)).toEqual(["n", "s", "e", "w", "ne", "nw", "se", "sw"]);
    expect(root(container)).not.toHaveClass("sized");
    await act(async () => {
      fireEvent.pointerDown(container.querySelector(".resize-handle[data-edge='sw']")!, { button: 0 });
    });
    expect(callsOf("overlay_resize")).toEqual([{ edge: "sw" }]);
    expect(callsOf("overlay_drag"), "an edge never starts a drag").toHaveLength(0);
    expect(root(container), "filled at once, before the size is kept").toHaveClass("sized");
    expect(body().style.maxHeight, "as many lines as fit").toBe("");
    // Let go: no longer resizing (a press on an edge that moved nothing keeps no size, so nothing else would clear it).
    vi.useFakeTimers({ toFake: ["setTimeout"] });
    await act(async () => {
      fireEvent.pointerUp(window);
      await vi.advanceTimersByTimeAsync(400);
    });
    expect(root(container)).not.toHaveClass("sized");
    await act(async () => {
      fireEvent.pointerDown(container.querySelector(".resize-handle[data-edge='e']")!, { button: 0 });
    });
    expect(root(container)).toHaveClass("sized");
    await act(async () => {
      fireEvent.pointerCancel(window);
      await vi.advanceTimersByTimeAsync(400);
    });
    expect(root(container), "a cancelled press too").not.toHaveClass("sized");
    vi.useRealTimers();
    // Kept by the core: the next window opens at that size and fills it as well.
    await act(async () => emitEvent("settings:changed", makeSettings({ captionPlace: { x: 40, y: 600, w: 300, h: 80 } })));
    expect(root(container)).toHaveClass("sized");
    // Hidden captions offer no edges (their window lets every click through).
    await act(async () => emitEvent("overlay:visibility", false));
    expect(container.querySelectorAll(".resize-handle[data-hit]")).toHaveLength(0);
  });

  it("Reset position in its menu puts the captions back in their own place and size", async () => {
    respond("get_settings", makeSettings({ captionPlace: { x: 40, y: 600, w: 300, h: 80 } }));
    const { container } = await renderOverlay();
    await act(async () => emitEvent("overlay:visibility", true));
    await waitFor(() => expect(root(container)).toHaveClass("sized"));
    const more = screen.getByRole("button", { name: "More" });
    expect(more).toHaveAttribute("aria-expanded", "false");
    fireEvent.click(more);
    expect(more).toHaveAttribute("aria-expanded", "true");
    const menu = screen.getByRole("menu", { name: "Captions" });
    expect(menu).toHaveAttribute("data-hit");
    fireEvent.click(within(menu).getByRole("menuitem", { name: "Reset position" }));
    await waitFor(() => expect(callsOf("overlay_reset_place")).toHaveLength(1));
    expect(screen.queryByRole("menu", { name: "Captions" }), "the menu closes").toBeNull();
    await act(async () => emitEvent("settings:changed", makeSettings({ captionPlace: null })));
    expect(root(container)).not.toHaveClass("sized");
  });

  it("draws nothing while EchoLedger's windows are off the screen, and shows its privacy toggle otherwise", async () => {
    respond("privacy_status", { badge: "private", badgeLabel: "Private", platform: "windows" });
    respond("privacy_window_share", { which: "captions", shown: false, inCall: true, chosen: false, toggle: true, v2: true, state: "hidden", line: "private", lineWords: "Private · only you can see this", badge: "Hidden from screen shares", switchLabel: "Show captions in screen shares" });
    const { container } = await renderOverlay();
    await act(async () => emitEvent("overlay:visibility", true));
    expect(root(container)).not.toHaveClass("overlay-hidden");
    // CA-A4: a real switch, on while the captions are private, with the line at their foot and a dashed frame.
    const badge = await screen.findByRole("switch", { name: "Hide this window from screen shares" });
    expect(badge).toHaveAttribute("aria-checked", "true");
    expect(screen.getByTestId("share-line")).toHaveTextContent("Private · only you can see this");
    expect(screen.getByTestId("caption-card")).toHaveClass("el-share-frame--hidden");
    expect(badge.closest(".overlay-tools"), "next to Live at full strength, not among the faded tools").toBeNull();
    await act(async () => emitEvent("privacy:conceal", true));
    expect(root(container)).toHaveClass("overlay-hidden");
    await act(async () => emitEvent("privacy:conceal", false));
    expect(root(container)).not.toHaveClass("overlay-hidden");
  });

  it("unsubscribes the visibility and settings listeners on unmount", async () => {
    const { unmount } = await renderOverlay();
    await waitFor(() => expect(listenerCount("overlay:visibility")).toBe(1));
    await waitFor(() => expect(listenerCount("settings:changed")).toBe(1));
    unmount();
    await waitFor(() => expect(listenerCount("overlay:visibility")).toBe(0));
    await waitFor(() => expect(listenerCount("settings:changed")).toBe(0));
  });

  it("still renders with the default three lines when the settings cannot be read", async () => {
    fail("get_settings", "Settings are unavailable.");
    await renderOverlay();
    await waitFor(() => expect(callsOf("get_settings")).toHaveLength(1));
    expect(body().style.maxHeight).toBe("calc(3 * var(--caption-line-height))");
  });
});

// A3.1 / A3.5: jsdom cannot measure layout, so these tests pin the DOM structure and the CSS contract that keeps the
// header inside the window (the real-window check is a manual QA step).
describe("caption overlay layout", () => {
  let style: HTMLStyleElement;

  beforeAll(() => {
    // Vitest replaces CSS imports (even `?raw`) with empty strings, so read the real stylesheet from disk.
    const dir = (import.meta as ImportMeta & { dirname: string }).dirname;
    style = document.createElement("style");
    style.textContent = readFileSync(`${dir}/../../styles.css`, "utf8");
    document.head.appendChild(style);
  });

  afterAll(() => {
    style.remove();
  });

  beforeEach(() => {
    resetTauriMock();
    vi.stubGlobal("ResizeObserver", NoopResizeObserver);
    baseResponses();
  });

  afterEach(() => {
    vi.unstubAllGlobals();
  });

  async function renderWithLongLines(count: number) {
    const view = await renderOverlay();
    await emitEvent("overlay:visibility", true);
    for (let n = 1; n <= count; n++) await pushChannelMessage(final(n % 2 ? 1 : 2, n % 2 ? "Me" : "Client", longLine(n)));
    await pushChannelMessage({ kind: "partial", channel: 1, speaker: "Me", text: longLine(51) });
    return view;
  }

  it("with 50 long lines the header comes before the scrolling body and holds the toolbar, outside the scroll area", async () => {
    await renderWithLongLines(50);
    const card = screen.getByTestId("caption-card");
    const header = screen.getByTestId("caption-header");
    const scroller = body();

    expect(header.parentElement).toBe(card);
    expect(scroller.parentElement).toBe(card);
    expect(card.firstElementChild).toBe(header);
    expect(header.compareDocumentPosition(scroller) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(scroller.contains(header)).toBe(false);
    expect(scroller.querySelectorAll(".caption-line")).toHaveLength(51);
    for (const name of ["Drag", "Copy last 2 minutes", "Hide captions"]) expect(header.contains(screen.getByTitle(name))).toBe(true);
  });

  it("keeps the card inside the window: flex column capped at 100%, fixed header, scrolling body", async () => {
    const { container } = await renderWithLongLines(50);
    const rootStyle = getComputedStyle(root(container));
    expect(rootStyle.display).toBe("flex");
    expect(rootStyle.flexDirection).toBe("column");
    expect(rootStyle.justifyContent).toBe("flex-end");
    expect(rootStyle.height).toBe("100%");
    expect(rootStyle.boxSizing).toBe("border-box");

    const card = getComputedStyle(screen.getByTestId("caption-card"));
    expect(card.display).toBe("flex");
    expect(card.flexDirection).toBe("column");
    expect(card.maxHeight).toBe("100%");
    expect(card.minHeight).toMatch(/^0(px)?$/);
    expect(card.overflow).toBe("hidden");

    const header = getComputedStyle(screen.getByTestId("caption-header"));
    expect(header.flexGrow).toBe("0");
    expect(header.flexShrink).toBe("0");

    const scroller = getComputedStyle(body());
    expect(scroller.overflowY).toBe("auto");
    expect(scroller.flexGrow).toBe("1");
    expect(scroller.flexShrink).toBe("1");
    expect(scroller.minHeight).toMatch(/^0(px)?$/);
    expect(scroller.overflowWrap).toBe("anywhere");
  });

  it("at 2 lines the language choices fit the window: as tall as the lines at most, then they shrink and scroll", async () => {
    respond("get_settings", makeSettings({ captionLines: 2 }));
    await renderOverlay();
    await emitEvent("overlay:visibility", true);
    await emitEvent("recording:state", { active: true, mode: "call", language: null });
    await waitFor(() => expect(body().style.maxHeight).toBe("calc(2 * var(--caption-line-height))"));
    fireEvent.click(screen.getByRole("button", { name: "Captions language: Auto" }));
    const menu = screen.getByRole("menu", { name: "Captions language" });
    expect(menu.style.maxHeight, "the lines' height, never 3 lines in a 2-line window").toBe("calc(2 * var(--caption-line-height))");
    const css = getComputedStyle(menu);
    expect([css.flexGrow, css.flexShrink, css.flexBasis]).toEqual(["0", "1", "auto"]);
    expect(css.minHeight).toMatch(/^0(px)?$/);
    expect(css.overflowY).toBe("auto");
  });

  it("sizes one caption row from the caption font so N rows show N lines", async () => {
    const { container } = await renderOverlay();
    const rowHeight = getComputedStyle(root(container)).getPropertyValue("--caption-line-height");
    expect(rowHeight.replace(/\s+/g, "")).toBe("calc(var(--caption-font)*1.38+4px)");
    expect(root(container).style.getPropertyValue("--caption-font")).toBe("15px");
    await pushChannelMessage(final(1, "Me", "one row"));
    const line = body().querySelector(".caption-line") as HTMLElement;
    const lineStyle = getComputedStyle(line);
    expect(lineStyle.fontSize.replace(/\s+/g, "")).toMatch(/^(15px|var\(--caption-font\))$/);
    expect(lineStyle.lineHeight).toBe("1.38");
    expect(lineStyle.marginTop).toBe("0px");
    expect(lineStyle.paddingTop).toBe("2px");
    expect(lineStyle.paddingBottom).toBe("2px");
  });

  it("in Urdu the first row has room for its high letters, in every setting of the window the core makes", () => {
    const css = readFileSync(`${(import.meta as ImportMeta & { dirname: string }).dirname}/../../styles.css`, "utf8");
    const size = (rule: RegExp) => Number(css.match(rule)?.[1]);
    const row = size(/:lang\(ur\) \.overlay-body \.caption-line \{ line-height: ([\d.]+); \}/);
    expect(size(/:lang\(ur\) \.overlay-root \{ --caption-line-height: calc\(var\(--caption-font\) \* ([\d.]+) \+ 4px\); \}/), "the box counts its rows as they are").toBe(row);
    expect(row).toBeGreaterThan(1.38);
    // The Nastaliq's high letters stand up to 0.48 of the text size over their row (measured in WebKit and Chromium).
    const room = size(/:lang\(ur\) \.overlay-body \{ box-sizing: content-box; padding-top: calc\(var\(--caption-font\) \* ([\d.]+) \+ 2px\);/);
    expect(room).toBeGreaterThanOrEqual(0.48);
    const edge = size(/:lang\(ur\) \.overlay-card \{ padding-block: (\d+)px; \}/);
    // Around the rows: the window's 6 px and the card's edge and line, above and below, and the header.
    const around = 2 * (6 + edge + 1) + 24;
    expect(css).toMatch(/:lang\(ur\) \.overlay-head \{ margin-bottom: 0; \}/);
    // The height in geometry.rs: 62 px, and 28 px a line, times 0.85 or 1.25 for the small and the large size.
    for (const [name, scale] of [["small", 0.85], ["medium", 1], ["large", 1.25]] as const) {
      const font = captionFontPx(name);
      for (const lines of [2, 3, 5]) expect(lines * (font * row + 4) + font * room + 2, `${name}, ${lines} lines`).toBeLessThanOrEqual(Math.round(62 + lines * 28 * scale) - around);
    }
  });

  it("knows how many lines stand there while it follows the newest one, so no older one shows its feet above them", async () => {
    await renderWithLongLines(50);
    setScrollMetrics(body(), { scrollHeight: 1_500, clientHeight: 74 });
    await pushChannelMessage(final(1, "Me", "at the end"));
    expect(body().dataset.follows).toBe("3");
    userScroll(body(), 600);
    await screen.findByRole("button", { name: "Jump to live" });
    expect(body().dataset.follows, "who reads back sees every line").toBeUndefined();
    const css = readFileSync(`${(import.meta as ImportMeta & { dirname: string }).dirname}/../../styles.css`, "utf8");
    for (const lines of [2, 3, 5]) expect(css).toContain(`:lang(ur) .overlay-body[data-follows="${lines}"] > :nth-last-child(n + ${lines + 1})`);
  });

  it("centres the dictation capsule, which shares the overlay styles, in its small window: one 40 px row", () => {
    document.documentElement.dataset.window = "dictation";
    const dictationRoot = document.createElement("div");
    dictationRoot.className = "overlay-root dictation-root";
    dictationRoot.innerHTML = '<div class="dictation-capsule"></div>';
    document.body.appendChild(dictationRoot);
    try {
      expect(getComputedStyle(dictationRoot).justifyContent).toBe("center");
      const capsule = getComputedStyle(dictationRoot.firstElementChild as HTMLElement);
      expect(capsule.display).toBe("flex");
      expect(capsule.height).toBe("40px");
      expect(capsule.minWidth).toBe("260px");
    } finally {
      dictationRoot.remove();
      delete document.documentElement.dataset.window;
    }
  });

  it("shows 2, 3 or 5 lines from the Caption lines setting and follows changes", async () => {
    respond("get_settings", makeSettings({ captionLines: 2 }));
    await renderOverlay();
    await waitFor(() => expect(body().style.maxHeight).toBe("calc(2 * var(--caption-line-height))"));

    await emitEvent("settings:changed", makeSettings({ captionLines: 5 }));
    expect(body().style.maxHeight).toBe("calc(5 * var(--caption-line-height))");

    await emitEvent("settings:changed", makeSettings({ captionLines: 3 }));
    expect(body().style.maxHeight).toBe("calc(3 * var(--caption-line-height))");

    await emitEvent("settings:changed", makeSettings({ captionLines: 9 }));
    expect(body().style.maxHeight).toBe("calc(3 * var(--caption-line-height))");
  });

  it("does not let a late answer to the first settings read undo a newer settings change", async () => {
    let answer: (value: unknown) => void = () => undefined;
    respondWith("get_settings", () => new Promise((resolve) => (answer = resolve)));
    await renderOverlay();
    await emitEvent("settings:changed", makeSettings({ captionLines: 5 }));
    await act(async () => answer(makeSettings({ captionLines: 2 })));
    expect(body().style.maxHeight).toBe("calc(5 * var(--caption-line-height))");
  });

  it("follows the live end as lines arrive while the user is at the bottom", async () => {
    await renderWithLongLines(50);
    const scroller = body();
    setScrollMetrics(scroller, { scrollHeight: 1_500, clientHeight: 74 });
    await pushChannelMessage(final(1, "Me", "newest"));
    expect(scroller.scrollTop).toBe(1_500);
    expect(screen.queryByRole("button", { name: "Jump to live" })).not.toBeInTheDocument();
  });

  it("stops following after the user scrolls up and offers Jump to live, which returns to the end", async () => {
    await renderWithLongLines(50);
    const scroller = body();
    const metrics = { scrollHeight: 1_500, clientHeight: 74 };
    setScrollMetrics(scroller, metrics);
    await pushChannelMessage(final(1, "Me", "at the end"));
    expect(screen.queryByRole("button", { name: "Jump to live" })).not.toBeInTheDocument();

    userScroll(scroller, 600);
    const jump = await screen.findByRole("button", { name: "Jump to live" });
    expect(jump).toHaveAttribute("data-hit");

    metrics.scrollHeight = 1_600;
    await pushChannelMessage(final(2, "Client", "said while reading back"));
    expect(scroller.scrollTop).toBe(600);

    fireEvent.click(jump);
    expect(scroller.scrollTop).toBe(1_600);
    expect(screen.queryByRole("button", { name: "Jump to live" })).not.toBeInTheDocument();

    metrics.scrollHeight = 1_700;
    await pushChannelMessage(final(1, "Me", "following again"));
    expect(scroller.scrollTop).toBe(1_700);
  });

  it("resumes following without the button when the user scrolls back to within 8 px of the end", async () => {
    await renderWithLongLines(50);
    const scroller = body();
    setScrollMetrics(scroller, { scrollHeight: 1_500, clientHeight: 74 });
    userScroll(scroller, 300);
    expect(await screen.findByRole("button", { name: "Jump to live" })).toBeInTheDocument();
    userScroll(scroller, 1_500 - 74 - 6);
    await waitFor(() => expect(screen.queryByRole("button", { name: "Jump to live" })).not.toBeInTheDocument());
  });

  it("starts at the live end again when the captions are shown again", async () => {
    await renderWithLongLines(50);
    const scroller = body();
    setScrollMetrics(scroller, { scrollHeight: 1_500, clientHeight: 74 });
    userScroll(scroller, 300);
    expect(await screen.findByRole("button", { name: "Jump to live" })).toBeInTheDocument();
    await emitEvent("overlay:visibility", false);
    await emitEvent("overlay:visibility", true);
    expect(screen.queryByRole("button", { name: "Jump to live" })).not.toBeInTheDocument();
    expect(scroller.scrollTop).toBe(1_500);
  });
});

describe("overlay hit regions", () => {
  const rect = (x: number, y: number, w: number, h: number) => ({ left: x, top: y, width: w, height: h, right: x + w, bottom: y + h, x, y, toJSON: () => ({}) }) as DOMRect;
  // padding 6 css px on every side, scaled by the device pixel ratio of 2
  const region = (r: DOMRect) => ({ x: (r.left - 6) * 2, y: (r.top - 6) * 2, w: (r.width + 12) * 2, h: (r.height + 12) * 2 });
  let headRect = rect(12, 8, 436, 28);
  let toolsRect = rect(300, 8, 90, 28);
  let bodyRect = rect(12, 44, 436, 74);
  let jumpRect = rect(190, 96, 80, 22);
  let shareRect = rect(70, 10, 84, 24);
  const edgeRect = rect(6, 6, 448, 6);
  // The header drags the window, so it takes clicks too; shown, the captions' eight edges resize it. They are sent as
  // they are, unpadded and named, so the core shows a Mac's resize arrows exactly over them.
  const edges = () => ["n", "s", "e", "w", "ne", "nw", "se", "sw"].map((edge) => ({ x: 12, y: 12, w: 896, h: 12, edge }));
  // With ca_privacy_v2 the captions' own screen-share switch is in the header: its box and its button take clicks too, or
  // a press on it would go through to the app under the captions.
  const share = () => (runHas("ca_privacy_v2") ? [region(shareRect), region(shareRect)] : []);
  const header = () => [region(headRect), ...share(), region(toolsRect)];
  // Reports until the header is whole: the window's own, and with the switch one more as the core's answer draws it.
  const whole = () => (runHas("ca_privacy_v2") ? 2 : 1);

  beforeEach(() => {
    resetTauriMock();
    vi.stubGlobal("ResizeObserver", NoopResizeObserver);
    vi.stubGlobal("devicePixelRatio", 2);
    headRect = rect(12, 8, 436, 28);
    toolsRect = rect(300, 8, 90, 28);
    bodyRect = rect(12, 44, 436, 74);
    jumpRect = rect(190, 96, 80, 22);
    shareRect = rect(70, 10, 84, 24);
    vi.spyOn(HTMLElement.prototype, "getBoundingClientRect").mockImplementation(function (this: HTMLElement) {
      if (!this.hasAttribute("data-hit")) return rect(0, 0, 0, 0);
      if (this.classList.contains("overlay-body")) return bodyRect;
      if (this.classList.contains("overlay-jump")) return jumpRect;
      if (this.classList.contains("overlay-head")) return headRect;
      if (this.classList.contains("window-share") || this.classList.contains("share-toggle")) return shareRect;
      if (this.classList.contains("resize-handle")) return edgeRect;
      return toolsRect;
    });
    respond("subscribe_captions", undefined);
    respond("overlay_set_hit_regions", undefined);
    respond("get_settings", makeSettings());
  });

  afterEach(() => {
    vi.useRealTimers();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
  });

  const lastRegions = () => callsOf("overlay_set_hit_regions").at(-1)?.regions;

  it("reports the header and toolbar rectangles in physical pixels with padding on mount", async () => {
    await renderOverlay();
    await waitFor(() => expect(callsOf("overlay_set_hit_regions").length).toBeGreaterThan(0));
    expect(callsOf("overlay_set_hit_regions")[0]).toEqual({ regions: [region(headRect), { x: (300 - 6) * 2, y: (8 - 6) * 2, w: (90 + 12) * 2, h: (28 + 12) * 2 }], scale: 2 });
  });

  it("re-reports when the toolbar moves after the captions grow", async () => {
    await renderOverlay();
    await waitFor(() => expect(callsOf("overlay_set_hit_regions").length).toBe(whole()));
    toolsRect = rect(300, 40, 90, 28);
    await pushChannelMessage(final(1, "Me", "A long sentence that wraps onto a second line and pushes the toolbar upward."));
    await waitFor(() => expect(callsOf("overlay_set_hit_regions").length).toBe(whole() + 1));
    expect(callsOf("overlay_set_hit_regions")[whole()]).toEqual({ regions: [region(headRect), ...share(), { x: (300 - 6) * 2, y: (40 - 6) * 2, w: (90 + 12) * 2, h: (28 + 12) * 2 }], scale: 2 });
  });

  it("does not resend an unchanged region when other content changes", async () => {
    await renderOverlay();
    await waitFor(() => expect(callsOf("overlay_set_hit_regions").length).toBe(whole()));
    await pushChannelMessage({ kind: "partial", channel: 2, speaker: "Client", text: "typing" });
    await new Promise((resolve) => setTimeout(resolve, 60));
    expect(callsOf("overlay_set_hit_regions")).toHaveLength(whole());
  });

  it("reports no regions when the header and the toolbar have no size", async () => {
    headRect = rect(0, 0, 0, 0);
    toolsRect = rect(0, 0, 0, 0);
    shareRect = rect(0, 0, 0, 0);
    await renderOverlay();
    await waitFor(() => expect(callsOf("overlay_set_hit_regions").length).toBe(1));
    expect(callsOf("overlay_set_hit_regions")[0]).toEqual({ regions: [], scale: 2 });
  });

  it("stops reporting after unmount", async () => {
    const { unmount } = await renderOverlay();
    await waitFor(() => expect(callsOf("overlay_set_hit_regions").length).toBe(whole()));
    unmount();
    toolsRect = rect(10, 10, 20, 20);
    await new Promise((resolve) => setTimeout(resolve, 100));
    expect(callsOf("overlay_set_hit_regions")).toHaveLength(whole());
  });

  it("adds the scroll area and the edges while the captions are visible, so the wheel scrolls them; nothing else is clickable", async () => {
    await renderOverlay();
    await emitEvent("overlay:visibility", true);
    await waitFor(() => expect(lastRegions()).toEqual([...header(), region(bodyRect), ...edges()]));
    await emitEvent("overlay:visibility", false);
    await waitFor(() => expect(lastRegions()).toEqual(header()));
  });

  it.each([
    ["its switch, nor its line's Change", { v2: true, line: "private", lineWords: "Private · only you can see this", reason: "account", reasonWords: "Set for your account" }],
    ["its switch, nor its line's Run Share Check", { v2: true, line: "not_checked", lineWords: "Not checked on this Mac yet" }],
    ["its badge with its menu open", { v2: false, line: "private", lineWords: "" }],
  ])("faded out after the quiet time, it takes no click: not on %s", async (_what, share) => {
    respond("get_settings", makeSettings({ captionStyle: { ...makeSettings().captionStyle, autoHideSeconds: 5 } }));
    respond("privacy_window_share", { which: "captions", shown: false, inCall: true, chosen: false, toggle: true, state: "hidden", badge: "Hidden from screen shares", switchLabel: "Show captions in screen shares", ...share });
    const { container } = await renderOverlay();
    const badge = await screen.findByTestId("window-share-badge");
    if (!share.v2) fireEvent.click(badge);
    vi.useFakeTimers();
    await act(async () => {
      await pushChannelMessage({ kind: "status", live: true, recording: true, provider: null, message: null });
    });
    expect(lastRegions()).toContainEqual(region(toolsRect));
    await act(async () => {
      vi.advanceTimersByTime(5_100);
    });
    expect(root(container)).toHaveClass("overlay-idle");
    expect(lastRegions(), "nobody sees them: a click there is for the app under them").toEqual([]);
    await act(async () => {
      await pushChannelMessage(final(1, "Me", "back"));
    });
    expect(lastRegions(), "back with the next words, its buttons too").toContainEqual(region(toolsRect));
  });

  it("re-reports on a scroll of the caption body within a frame (no waiting for the safety timer)", async () => {
    await renderOverlay();
    await emitEvent("overlay:visibility", true);
    await waitFor(() => expect(lastRegions()).toEqual([...header(), region(bodyRect), ...edges()]));
    const before = callsOf("overlay_set_hit_regions").length;

    toolsRect = rect(300, 20, 90, 28);
    await new Promise((resolve) => setTimeout(resolve, 80));
    expect(callsOf("overlay_set_hit_regions")).toHaveLength(before);

    fireEvent.scroll(body());
    await new Promise((resolve) => setTimeout(resolve, 80));
    expect(callsOf("overlay_set_hit_regions").length).toBeGreaterThan(before);
    expect(lastRegions()).toEqual([...header(), region(bodyRect), ...edges()]);
  });

  it("re-reports when the window is resized", async () => {
    await renderOverlay();
    await waitFor(() => expect(callsOf("overlay_set_hit_regions").length).toBe(whole()));
    toolsRect = rect(260, 8, 90, 28);
    window.dispatchEvent(new Event("resize"));
    await new Promise((resolve) => setTimeout(resolve, 80));
    expect(lastRegions()).toEqual(header());
  });

  it("re-reports when the Caption lines setting resizes the body", async () => {
    await renderOverlay();
    await emitEvent("overlay:visibility", true);
    await waitFor(() => expect(lastRegions()).toEqual([...header(), region(bodyRect), ...edges()]));
    bodyRect = rect(12, 44, 436, 124);
    await emitEvent("settings:changed", makeSettings({ captionLines: 5 }));
    await waitFor(() => expect(lastRegions()).toEqual([...header(), region(bodyRect), ...edges()]));
  });

  it("makes Jump to live clickable while it is shown", async () => {
    await renderOverlay();
    await emitEvent("overlay:visibility", true);
    for (let n = 1; n <= 50; n++) await pushChannelMessage(final(1, "Me", longLine(n)));
    setScrollMetrics(body(), { scrollHeight: 1_500, clientHeight: 74 });
    userScroll(body(), 200);
    await screen.findByRole("button", { name: "Jump to live" });
    await waitFor(() => expect(lastRegions()).toEqual([...header(), region(bodyRect), region(jumpRect), ...edges()]));
    fireEvent.click(screen.getByRole("button", { name: "Jump to live" }));
    await waitFor(() => expect(lastRegions()).toEqual([...header(), region(bodyRect), ...edges()]));
  });
});

describe("caption style (B4)", () => {
  const style = makeSettings().captionStyle;

  beforeEach(() => {
    resetTauriMock();
    vi.stubGlobal("ResizeObserver", class { observe() {} unobserve() {} disconnect() {} });
    respond("subscribe_captions", undefined);
    respond("overlay_set_hit_regions", undefined);
  });

  afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
  });

  it("maps text sizes to pixels", () => {
    expect([captionFontPx("small"), captionFontPx("medium"), captionFontPx("large"), captionFontPx(undefined)]).toEqual([13, 15, 19, 15]);
  });

  it("turns the style into overlay variables, keeping theme colours when none are chosen", () => {
    expect(captionStyleVars(null)).toEqual({ "--caption-font": "15px", "--caption-alpha": "0.85" });
    expect(captionStyleVars({ ...style, size: "large", opacity: 60, meColor: "#22c55e" })).toEqual({
      "--caption-font": "19px",
      "--caption-alpha": "0.6",
      "--caption-me": "#22c55e",
    });
    expect(captionStyleVars({ ...style, opacity: 10 })).toMatchObject({ "--caption-alpha": "0.4" });
  });

  it("is idle only with auto-hide on and the quiet time passed", () => {
    expect(isIdle(0, 0, 999_999)).toBe(false);
    expect(isIdle(5, 1_000, 5_999)).toBe(false);
    expect(isIdle(5, 1_000, 6_000)).toBe(true);
  });

  it("applies the stored style and restyles on settings:changed", async () => {
    respond("get_settings", makeSettings({ captionStyle: { ...style, compact: true, clientColor: "#f59e0b" } }));
    const { container } = await renderOverlay();
    await waitFor(() => expect(root(container)).toHaveClass("compact"));
    expect(root(container).style.getPropertyValue("--caption-client")).toBe("#f59e0b");
    await emitEvent("settings:changed", makeSettings({ captionStyle: { ...style, size: "small" } }));
    expect(root(container)).not.toHaveClass("compact");
    expect(root(container).style.getPropertyValue("--caption-font")).toBe("13px");
  });

  it("colours lines by speaker so compact mode can drop the labels", async () => {
    respond("get_settings", makeSettings());
    await renderOverlay();
    await pushChannelMessage(final(2, "Client", "hello"));
    expect(body().querySelector(".caption-line.ch-2")).toHaveTextContent("hello");
  });

  it("hides after the quiet time and comes back with the next caption", async () => {
    respond("get_settings", makeSettings({ captionStyle: { ...style, autoHideSeconds: 5 } }));
    const { container } = await renderOverlay();
    await waitFor(() => expect(callsOf("get_settings").length).toBeGreaterThan(0));
    vi.useFakeTimers();
    await act(async () => {
      await pushChannelMessage({ kind: "status", live: true, recording: true, provider: null, message: null });
    });
    expect(root(container)).not.toHaveClass("overlay-idle");
    await act(async () => {
      vi.advanceTimersByTime(5_100);
    });
    expect(root(container)).toHaveClass("overlay-idle");
    await act(async () => {
      await pushChannelMessage(final(1, "Me", "back"));
    });
    expect(root(container)).not.toHaveClass("overlay-idle");
  });

  it("says what a recording without a permission holds, and not once it ended", async () => {
    await renderOverlay();
    await emitEvent("overlay:visibility", true);
    expect(screen.queryByTestId("caption-missing")).not.toBeInTheDocument();
    await emitEvent("recording:state", { active: true, missing: [{ kind: "microphone", sentence: "x" }] });
    expect(screen.getByTestId("caption-missing")).toHaveTextContent("No microphone: recording the other side");
    await emitEvent("recording:state", { active: true, mode: "mic_note", missing: [{ kind: "microphone", sentence: "x" }] });
    expect(screen.getByTestId("caption-missing")).toHaveTextContent("Nothing is being recorded: no permission");
    await emitEvent("recording:state", { active: false, missing: [] });
    expect(screen.queryByTestId("caption-missing")).not.toBeInTheDocument();
  });

  it("says the recording's language and changes it: Captions language: Auto ›, then its choices", async () => {
    respond("set_recording_language", undefined);
    await renderOverlay();
    await emitEvent("overlay:visibility", true);
    await emitEvent("recording:state", { active: true, mode: "call", language: null });
    const chip = screen.getByRole("button", { name: "Captions language: Auto" });
    expect(chip).toHaveTextContent("Captions language: Auto ›");
    fireEvent.click(chip);
    const menu = screen.getByRole("menu", { name: "Captions language" });
    fireEvent.click(within(menu).getByRole("menuitemradio", { name: "Urdu (with English words)" }));
    await waitFor(() => expect(callsOf("set_recording_language")).toEqual([{ language: "ur" }]));
    expect(screen.queryByRole("menu", { name: "Captions language" }), "closes once chosen").toBeNull();
    await emitEvent("recording:state", { active: true, mode: "call", language: "ur" });
    expect(screen.getByRole("button", { name: "Captions language: Urdu" })).toBeInTheDocument();
  });

  it("the language choices show outside the scrolling captions, all of them, and the captions wait while choosing (12 lines flowing)", async () => {
    respond("set_recording_language", undefined);
    await renderOverlay();
    await emitEvent("overlay:visibility", true);
    await emitEvent("recording:state", { active: true, mode: "call", language: null });
    for (let n = 1; n <= 12; n++) {
      await act(async () => {
        await pushChannelMessage(final(n % 2 ? 1 : 2, n % 2 ? "Me" : "Client", `line ${n}`));
      });
    }
    const lines = body();
    setScrollMetrics(lines, { scrollHeight: 1_200, clientHeight: 90 });
    await act(async () => {
      await pushChannelMessage(final(1, "Me", "line 13"));
    });
    expect(lines.scrollTop, "following the live end").toBe(1_200);
    fireEvent.click(screen.getByRole("button", { name: "Captions language: Auto" }));
    const menu = screen.getByRole("menu", { name: "Captions language" });
    expect(lines.contains(menu), "not inside the scrolling captions").toBe(false);
    expect(menu.closest("[data-hit]"), "it takes the pointer").not.toBeNull();
    expect(within(menu).getAllByRole("menuitemradio").length, "every choice").toBeGreaterThanOrEqual(12);
    expect(lines, "the captions wait while choosing").not.toBeVisible();
    // Lines keep coming meanwhile: the captions do not move under the person.
    lines.scrollTop = 300;
    await act(async () => {
      await pushChannelMessage(final(2, "Client", "line 14"));
    });
    expect(lines.scrollTop, "following paused while choosing").toBe(300);
    expect(screen.getByRole("menu", { name: "Captions language" }), "still open as lines flow").toBeInTheDocument();
    fireEvent.click(within(menu).getByRole("menuitemradio", { name: "English only" }));
    await waitFor(() => expect(callsOf("set_recording_language")).toEqual([{ language: "en" }]));
    expect(lines).toBeVisible();
    expect(lines.scrollTop, "back at the live end once chosen").toBe(1_200);
  });

  it("a language that could not be set is said in the captions window", async () => {
    fail("set_recording_language", "Nothing is recording.");
    await renderOverlay();
    await emitEvent("overlay:visibility", true);
    await emitEvent("recording:state", { active: true, mode: "call", language: null });
    fireEvent.click(screen.getByRole("button", { name: "Captions language: Auto" }));
    fireEvent.click(within(screen.getByRole("menu", { name: "Captions language" })).getByRole("menuitemradio", { name: "English only" }));
    expect(await screen.findByText("Nothing is recording.")).toBeInTheDocument();
    // Gone when the recording ends: the next one never starts with it.
    await emitEvent("recording:state", { active: false });
    expect(screen.queryByText("Nothing is recording.")).not.toBeInTheDocument();
  });

  it("a language that could not be set is said for a few seconds, then goes", async () => {
    fail("set_recording_language", "Nothing is recording.");
    await renderOverlay();
    await emitEvent("overlay:visibility", true);
    await emitEvent("recording:state", { active: true, mode: "call", language: null });
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    fireEvent.click(screen.getByRole("button", { name: "Captions language: Auto" }));
    fireEvent.click(within(screen.getByRole("menu", { name: "Captions language" })).getByRole("menuitemradio", { name: "English only" }));
    await act(async () => {
      await vi.advanceTimersByTimeAsync(0);
    });
    expect(screen.getByText("Nothing is recording.")).toBeInTheDocument();
    await act(async () => {
      await vi.advanceTimersByTimeAsync(8_100);
    });
    expect(screen.queryByText("Nothing is recording.")).not.toBeInTheDocument();
  });

});

describe("the Live Assist button on the captions", () => {
  // Owner report: on an auto-recorded call only the captions showed, and nothing in them said how to get Live Assist.
  beforeEach(() => {
    resetTauriMock();
    vi.stubGlobal("ResizeObserver", NoopResizeObserver);
    baseResponses();
  });
  afterEach(() => {
    vi.unstubAllGlobals();
  });
  const onCall = { active: true, mode: "call", language: null, assistButton: true };

  it("is in the captions' header during a call while Live Assist is on for the person: its headset (never a sparkle) and its name, one click", async () => {
    respond("assist_open", undefined);
    await renderOverlay();
    await emitEvent("overlay:visibility", true);
    expect(screen.queryByRole("button", { name: oldNameNow("Live Assist") }), "nothing records yet").toBeNull();
    await emitEvent("recording:state", onCall);
    const button = screen.getByRole("button", { name: oldNameNow("Live Assist") });
    expect(button).toHaveTextContent(oldNameNow("Live Assist"));
    expect(button.querySelector('svg path[d^="M3 11h3a2 2"]'), "its headset, with either name").not.toBeNull();
    expect(button.closest("[data-hit]"), "it takes the pointer").not.toBeNull();
    expect(button).toHaveAttribute("title", "Get help on this call");
    fireEvent.click(button);
    await waitFor(() => expect(callsOf("assist_open")).toHaveLength(1));
    await emitEvent("recording:state", { ...onCall, assistRunning: true });
    expect(screen.getByRole("button", { name: oldNameNow("Live Assist") }), "the same words while it runs").toHaveAttribute("title", oldNameNow("Show Live Assist card"));
  });

  it("not for a voice note, nor when Live Assist isn't on for the person, nor once the recording ends", async () => {
    await renderOverlay();
    await emitEvent("overlay:visibility", true);
    await emitEvent("recording:state", { ...onCall, mode: "mic_note" });
    expect(screen.queryByRole("button", { name: oldNameNow("Live Assist") })).toBeNull();
    await emitEvent("recording:state", { ...onCall, assistButton: false });
    expect(screen.queryByRole("button", { name: oldNameNow("Live Assist") })).toBeNull();
    await emitEvent("recording:state", onCall);
    expect(screen.getByRole("button", { name: oldNameNow("Live Assist") })).toBeInTheDocument();
    await emitEvent("recording:state", { active: false });
    expect(screen.queryByRole("button", { name: oldNameNow("Live Assist") })).toBeNull();
  });

  it("a plan without Live Assist says the plan's sentence in the captions; another device's session asks on the card, no line here", async () => {
    const sentence = "Live Assist is in the Pro plan. Open Settings → Account → Plan & usage to ask for it.";
    respondWith("assist_open", () => Promise.reject({ code: "assist_plan", text: sentence, message: sentence }));
    await renderOverlay();
    await emitEvent("overlay:visibility", true);
    await emitEvent("recording:state", onCall);
    fireEvent.click(screen.getByRole("button", { name: oldNameNow("Live Assist") }));
    expect(await screen.findByText(sentence)).toBeInTheDocument();
    respondWith("assist_open", () => Promise.reject({ code: "session_active", text: "x", message: "x" }));
    fireEvent.click(screen.getByRole("button", { name: oldNameNow("Live Assist") }));
    await waitFor(() => expect(screen.queryByText(sentence)).toBeNull());
    expect(screen.queryByText(oldNameNow("Live Assist didn't start"))).toBeNull();
    fail("assist_open", "relay unavailable");
    fireEvent.click(screen.getByRole("button", { name: oldNameNow("Live Assist") }));
    expect(await screen.findByText(oldNameNow("Live Assist didn't start"))).toBeInTheDocument();
  });

  it("in Urdu the whole header is Urdu: Live, the captions language and its choices, the tools and Jump to live", async () => {
    // The picture showed English "Live" and "Captions language: Urdu ›" beside the Urdu Live Assist button.
    respond("set_recording_language", undefined);
    localStorage.setItem(KEPT_LANGUAGE_KEY, JSON.stringify({ on: true, account: "ur" }));
    try {
      await renderOverlay();
      await waitFor(() => expect(language()).toBe("ur"));
      await emitEvent("overlay:visibility", true);
      await emitEvent("recording:state", { ...onCall, language: "ur" });
      const header = screen.getByTestId("caption-header");
      expect(header.textContent, "Captions, before the stream is live").toContain("کیپشنز");
      await pushChannelMessage({ kind: "status", live: true, recording: true, provider: "assemblyai", message: null });
      expect(header.textContent).toContain("لائیو");
      const chip = screen.getByRole("button", { name: "کیپشنز کی زبان: اردو" });
      expect(chip.textContent).toBe("کیپشنز کی زبان: اردو ›");
      fireEvent.click(chip);
      const menu = screen.getByRole("menu", { name: "کیپشنز کی زبان" });
      expect(within(menu).getByRole("menuitemradio", { name: "اردو (انگریزی الفاظ کے ساتھ)" })).toBeInTheDocument();
      expect(within(menu).getByRole("menuitemradio", { name: "صرف انگریزی" })).toBeInTheDocument();
      fireEvent.click(chip);
      for (const name of ["مزید", "کیپشنز چھپائیں"]) expect(within(header).getByRole("button", { name })).toBeInTheDocument();
      for (const title of ["گھسیٹیں", "آخری 2 منٹ کاپی کریں"]) expect(header.querySelector(`[title="${title}"]`), title).not.toBeNull();
      fireEvent.click(within(header).getByRole("button", { name: "مزید" }));
      expect(screen.getByRole("menuitem", { name: "جگہ ری سیٹ کریں" })).toBeInTheDocument();
      // No Latin letter left in the header's words but the provider's own names (none here).
      const words = [header.textContent ?? "", ...[...header.querySelectorAll("[title], [aria-label]")].flatMap((el) => [el.getAttribute("title") ?? "", el.getAttribute("aria-label") ?? ""])];
      expect(words.filter((w) => /[A-Za-z]/.test(w))).toEqual([]);
      expect(document.documentElement).not.toHaveAttribute("dir", "rtl");
    } finally {
      localStorage.removeItem(KEPT_LANGUAGE_KEY);
      resetLanguageForTests();
    }
  });

  it("in Urdu, Jump to live and the listening line are Urdu too", async () => {
    localStorage.setItem(KEPT_LANGUAGE_KEY, JSON.stringify({ on: true, account: "ur" }));
    try {
      await renderOverlay();
      await waitFor(() => expect(language()).toBe("ur"));
      await emitEvent("overlay:visibility", true);
      expect(screen.getByText("سن رہا ہے…")).toBeInTheDocument();
      for (let n = 1; n <= 6; n++) {
        await act(async () => {
          await pushChannelMessage(final(1, "Me", `line ${n}`));
        });
      }
      const lines = body();
      setScrollMetrics(lines, { scrollHeight: 600, clientHeight: 90 });
      userScroll(lines, 0);
      expect(screen.getByRole("button", { name: "تازہ ترین پر جائیں" })).toBeInTheDocument();
    } finally {
      localStorage.removeItem(KEPT_LANGUAGE_KEY);
      resetLanguageForTests();
    }
  });

  it("starting (this click or the pill's): busy, the same words, and a click starts nothing more; its tip is its description", async () => {
    let answer: () => void = () => undefined;
    respondWith("assist_open", () => new Promise<void>((done) => { answer = done; }));
    await renderOverlay();
    await emitEvent("overlay:visibility", true);
    await emitEvent("recording:state", onCall);
    const button = screen.getByRole("button", { name: oldNameNow("Live Assist") });
    expect(button).toHaveAttribute("aria-description", "Get help on this call");
    fireEvent.click(button);
    fireEvent.click(button);
    await waitFor(() => expect(button).toHaveAttribute("aria-busy", "true"));
    expect(button).toHaveTextContent(oldNameNow("Live Assist"));
    expect(callsOf("assist_open"), "a double click starts once").toHaveLength(1);
    await act(async () => { answer(); });
    await waitFor(() => expect(button).not.toHaveAttribute("aria-busy"));
    // The pill's click under way: the core says so, and this one waits too.
    await emitEvent("recording:state", { ...onCall, assistStarting: true });
    expect(button).toHaveAttribute("aria-busy", "true");
    // Its start asked again while the server is busy (CA-A9): it says it starts, never that it failed.
    expect(button).toHaveAttribute("aria-description", "Starting…");
    fireEvent.click(button);
    expect(callsOf("assist_open")).toHaveLength(1);
    // Another click's start got there first: no failure line.
    await emitEvent("recording:state", onCall);
    respondWith("assist_open", () => Promise.reject({ code: "assist_starting", text: "Live Assist is starting.", message: "Live Assist is starting." }));
    fireEvent.click(button);
    await waitFor(() => expect(button).not.toHaveAttribute("aria-busy"));
    expect(screen.queryByTestId("caption-assist")).toBeNull();
    // A running session whose words of the call wait for the speech engine's busy minute: Starting…, never busy.
    await emitEvent("recording:state", { ...onCall, assistRunning: true, assistStreamStarting: true });
    expect(button).toHaveAttribute("aria-description", "Starting…");
    expect(button).not.toHaveAttribute("aria-busy");
    await emitEvent("recording:state", { ...onCall, assistRunning: true });
    expect(button).toHaveAttribute("aria-description", oldNameNow("Show Live Assist card"));
  });

  it("a refusal is said in Urdu in an Urdu window: the core's plan sentence as it comes, and the app's own line", async () => {
    const plan = "لائیو اسسٹ \u2068Pro\u2069 پلان میں شامل ہے۔ اسے مانگنے کے لیے ترتیبات ← اکاؤنٹ ← پلان اور استعمال کھولیں۔";
    localStorage.setItem(KEPT_LANGUAGE_KEY, JSON.stringify({ on: true, account: "ur" }));
    try {
      respondWith("assist_open", () => Promise.reject({ code: "assist_plan", text: plan, message: plan }));
      await renderOverlay();
      await waitFor(() => expect(language()).toBe("ur"));
      await emitEvent("overlay:visibility", true);
      await emitEvent("recording:state", onCall);
      fireEvent.click(screen.getByRole("button", { name: oldNameNow("لائیو اسسٹ") }));
      expect(await screen.findByTestId("caption-assist")).toHaveTextContent(plan);
      fail("assist_open", "relay unavailable");
      fireEvent.click(screen.getByRole("button", { name: oldNameNow("لائیو اسسٹ") }));
      await waitFor(() => expect(screen.getByTestId("caption-assist")).toHaveTextContent(oldNameNow("لائیو اسسٹ شروع نہیں ہوا")));
    } finally {
      localStorage.removeItem(KEPT_LANGUAGE_KEY);
      resetLanguageForTests();
    }
  });

  it("says it in Urdu, without a Latin word, in the window's own layout", async () => {
    localStorage.setItem(KEPT_LANGUAGE_KEY, JSON.stringify({ on: true, account: "ur" }));
    try {
      await renderOverlay();
      await waitFor(() => expect(language()).toBe("ur"));
      await emitEvent("overlay:visibility", true);
      await emitEvent("recording:state", onCall);
      const button = screen.getByRole("button", { name: oldNameNow("لائیو اسسٹ") });
      expect(button.textContent).not.toMatch(/[A-Za-z]/);
      expect(button.getAttribute("title")).not.toMatch(/[A-Za-z]/);
      expect(button.querySelector("[lang=ur]")).not.toBeNull();
      expect(document.documentElement).not.toHaveAttribute("dir", "rtl");
    } finally {
      localStorage.removeItem(KEPT_LANGUAGE_KEY);
      resetLanguageForTests();
    }
  });
});
