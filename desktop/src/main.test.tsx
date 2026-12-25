import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { cleanup, screen } from "@testing-library/react";

// The entry point picks the view from the window label; every window follows the saved theme (C1).
async function boot(label: string | Error) {
  vi.resetModules();
  document.body.innerHTML = '<div id="root"></div>';
  vi.doMock("@tauri-apps/api/webviewWindow", () => ({
    getCurrentWebviewWindow: () => {
      if (label instanceof Error) throw label;
      return { label };
    },
  }));
  vi.doMock("./views/main/MainApp", () => ({ default: () => <div>main view</div> }));
  vi.doMock("./views/overlay/OverlayApp", () => ({ default: () => <div>overlay view</div> }));
  vi.doMock("./views/dictation/DictationApp", () => ({ default: () => <div>dictation view</div> }));
  vi.doMock("./views/pill/PillApp", () => ({ default: () => <div>pill view</div> }));
  vi.doMock("./views/review/ReviewApp", () => ({ default: () => <div>review view</div> }));
  await import("./main");
}

describe("entry point", () => {
  beforeEach(() => {
    // main.tsx mounts through ReactDOM.createRoot itself, outside Testing Library's act() wrapper.
    (globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = false;
    window.localStorage.clear();
    delete document.documentElement.dataset.window;
    delete document.documentElement.dataset.theme;
  });

  afterEach(() => {
    cleanup();
    (globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;
    vi.doUnmock("@tauri-apps/api/webviewWindow");
  });

  it("renders the main window, tags the document and applies the saved theme", async () => {
    window.localStorage.setItem("echoledger-theme", "light");
    await boot("main");
    expect(await screen.findByText("main view")).toBeInTheDocument();
    expect(document.documentElement.dataset.window).toBe("main");
    expect(document.documentElement.dataset.theme).toBe("light");
  });

  it("renders the caption overlay for the overlay window in the saved theme", async () => {
    window.localStorage.setItem("echoledger-theme", "light");
    await boot("overlay");
    expect(await screen.findByText("overlay view")).toBeInTheDocument();
    expect(document.documentElement.dataset.window).toBe("overlay");
    expect(document.documentElement.dataset.theme).toBe("light");
  });

  it("renders the dictation box for the dictation window", async () => {
    await boot("dictation");
    expect(await screen.findByText("dictation view")).toBeInTheDocument();
    expect(document.documentElement.dataset.window).toBe("dictation");
    expect(document.documentElement.dataset.theme).toBeDefined();
  });

  it.each([
    ["pill", "pill view"],
    ["review", "review view"],
  ])("renders the %s window's view in the saved theme", async (label, text) => {
    window.localStorage.setItem("echoledger-theme", "light");
    await boot(label);
    expect(await screen.findByText(text)).toBeInTheDocument();
    expect(document.documentElement.dataset.window).toBe(label);
    expect(document.documentElement.dataset.theme).toBe("light");
  });

  /** All that was printed while `label`'s view broke with words of a call in its error, by drawing and by a button. */
  async function printed(label: string): Promise<string> {
    const lines: unknown[] = [];
    const spies = (["error", "warn", "info", "log", "debug"] as const).map((kind) => vi.spyOn(console, kind).mockImplementation((...args) => void lines.push(...args)));
    const Broken = (): never => { throw new Error("not below 4,500 for Sara"); };
    for (const view of ["call/CallApp", "call/CallBar", "overlay/OverlayApp"]) vi.doMock(`./views/${view}`, () => ({ default: Broken }));
    try {
      await boot(label);
      await vi.waitFor(() => expect(lines.length).toBeGreaterThan(0));
      const uncaught = new ErrorEvent("error", { error: new Error("not below 4,500 for Sara"), message: "not below 4,500 for Sara", cancelable: true });
      window.dispatchEvent(uncaught);
      // The browser prints an error event's text unless somebody says no to it.
      if (!uncaught.defaultPrevented) lines.push(uncaught.message);
      return lines.map((line) => (line instanceof Error ? `${line.message} ${line.stack}` : String(line))).join("\n");
    } finally {
      spies.forEach((spy) => spy.mockRestore());
    }
  }

  it.each(["call", "call-bar"])("prints no word of a call when the %s window breaks", async (label) => {
    const lines = await printed(label);
    expect(lines).not.toMatch(/4,500|Sara/);
    expect(lines).toContain("The call window stopped drawing.");
    expect(lines).toContain("Something in the call window did not work.");
    expect(document.getElementById("root")).toBeEmptyDOMElement();
  });

  it("treats an unknown window label as the main window", async () => {
    await boot("settings-popup");
    expect(await screen.findByText("main view")).toBeInTheDocument();
  });

  it("treats a plain browser (no Tauri window) as the main window", async () => {
    await boot(new Error("window.__TAURI_INTERNALS__ is undefined"));
    expect(await screen.findByText("main view")).toBeInTheDocument();
    expect(document.documentElement.dataset.window).toBe("main");
    expect(document.documentElement.dataset.theme).toBeDefined();
  });
});
