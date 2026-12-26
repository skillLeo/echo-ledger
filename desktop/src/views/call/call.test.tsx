// The call window's page and its small bar: they draw only when the core says so, tell it that they are there and
// alive, and their buttons ask for nothing but the window. The recording is never touched from here.
import { beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, render, screen } from "@testing-library/react";
import CallApp from "./CallApp";
import CallBar from "./CallBar";
import { loadFrame, type FrameParts } from "./frame";
import { callsOf, emitEvent, emitEventTo, flushAsync, resetTauriMock, respondAll, setWindowLabel } from "../../test/tauri";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);
vi.mock("@tauri-apps/api/webviewWindow", async () => (await import("../../test/tauri")).windowModule);

const parts: { current: FrameParts | null } = { current: null };
vi.mock("./frame", async (original) => ({ ...(await original<typeof import("./frame")>()), loadFrame: vi.fn(async () => parts.current) }));

const asked = () => callsOf("call_window").map((args) => args?.does);

beforeEach(() => {
  resetTauriMock();
  respondAll({ call_window: undefined, privacy_concealed: false });
  parts.current = {
    CallFrame: ({ onClose, onEnlarge }) => (
      <main>
        <button onClick={onClose}>Close</button>
        <button onClick={onEnlarge}>Enlarge</button>
      </main>
    ),
    SmallBar: ({ news, onOpen }) => <button onClick={onOpen}>{`${news.paused ? "paused" : "recording"} ${news.why}`}</button>,
  };
});

async function open(view: "call" | "call-bar") {
  setWindowLabel(view);
  const page = render(view === "call" ? <CallApp /> : <CallBar />);
  await flushAsync();
  return page;
}

describe("the call window's page", () => {
  it("says it is there once, and draws nothing until the core shows it", async () => {
    const { container } = await open("call");
    expect(asked()).toEqual(["ready"]);
    expect(container).toBeEmptyDOMElement();
    await emitEvent("call:show", true);
    expect(screen.getByRole("button", { name: "Close" })).toBeInTheDocument();
    await emitEvent("call:show", false);
    expect(container).toBeEmptyDOMElement();
  });

  it("answers every question, shown or not", async () => {
    await open("call");
    await emitEvent("call:ask", null);
    await emitEvent("call:show", true);
    await emitEvent("call:ask", null);
    expect(asked()).toEqual(["ready", "alive", "alive"]);
  });

  it("asks only for the window with its buttons, never for the recording", async () => {
    await open("call");
    await emitEvent("call:show", true);
    fireEvent.click(screen.getByRole("button", { name: "Close" }));
    fireEvent.click(screen.getByRole("button", { name: "Enlarge" }));
    expect(asked()).toEqual(["ready", "close", "enlarge"]);
    for (const never of ["stop_recording", "pause_recording", "cancel_recording"]) expect(callsOf(never)).toEqual([]);
  });

  it("draws nothing while EchoLedger's windows are hidden", async () => {
    const { container } = await open("call");
    await emitEvent("call:show", true);
    await emitEvent("privacy:conceal", true);
    expect(container).toBeEmptyDOMElement();
    await emitEvent("privacy:conceal", false);
    expect(screen.getByRole("button", { name: "Close" })).toBeInTheDocument();
  });

  // The core tells both windows in one go, first this one and then the bar (overlay/call/mod.rs, `carry_out`).
  it("draws whatever the small bar is told, as it opens and as it is opened again", async () => {
    const { container } = await open("call");
    const both = async (on: boolean) => {
      await emitEventTo("call", "call:show", on);
      await emitEventTo("call-bar", "call:show", !on);
    };
    for (const time of ["opened", "opened again", "and once more"]) {
      await both(true);
      expect(screen.getByRole("button", { name: "Close" }), time).toBeInTheDocument();
      await both(false);
      expect(container, `closed after ${time}`).toBeEmptyDOMElement();
    }
    await emitEventTo("call", "call:show", true);
    await emitEventTo("call-bar", "call:show", false);
    await emitEventTo("call-bar", "call:show", false);
    expect(screen.getByRole("button", { name: "Close" }), "the bar's page was ready later").toBeInTheDocument();
  });

  it("says that the recording goes on in a build without its parts", async () => {
    parts.current = null;
    await open("call");
    await emitEvent("call:show", true);
    expect(screen.getByRole("status")).toHaveTextContent("Recording continues");
  });
});

describe("the small bar", () => {
  it("draws the core's words and opens the window with one click", async () => {
    const { container } = await open("call-bar");
    await emitEvent("call:show", true);
    expect(container, "shown without words: nothing yet").toBeEmptyDOMElement();
    await emitEvent("call:bar", { paused: false, why: "closed" });
    fireEvent.click(screen.getByRole("button", { name: "recording closed" }));
    expect(asked()).toEqual(["ready", "open"]);
    await emitEvent("call:bar", { paused: true, why: "closed" });
    expect(screen.getByRole("button", { name: "paused closed" })).toBeInTheDocument();
    await emitEvent("call:show", false);
    expect(container).toBeEmptyDOMElement();
  });

  it("draws nothing while the window is told to draw", async () => {
    const { container } = await open("call-bar");
    await emitEventTo("call-bar", "call:bar", { paused: false, why: "closed" });
    await emitEventTo("call-bar", "call:show", false);
    await emitEventTo("call", "call:show", true);
    expect(container).toBeEmptyDOMElement();
    await emitEventTo("call-bar", "call:show", true);
    await emitEventTo("call", "call:show", false);
    expect(screen.getByRole("button", { name: "recording closed" })).toBeInTheDocument();
  });

  it("says whether the recording goes on or is paused in a build without its parts", async () => {
    parts.current = null;
    await open("call-bar");
    await emitEvent("call:show", true);
    await emitEvent("call:bar", { paused: false, why: "failed" });
    expect(screen.getByRole("button", { name: "Recording continues" })).toBeInTheDocument();
    await emitEvent("call:bar", { paused: true, why: "closed" });
    expect(screen.getByRole("button", { name: "Recording is paused" })).toBeInTheDocument();
  });
});

describe("the parts", () => {
  it("are those of the frame's folder", async () => {
    const real = await (await vi.importActual<typeof import("./frame")>("./frame")).loadFrame();
    expect([typeof real.CallFrame, typeof real.SmallBar]).toEqual(["function", "function"]);
  });

  it("that cannot be loaded never keep the window away", async () => {
    vi.mocked(loadFrame).mockRejectedValueOnce(new Error("not there"));
    render(<CallApp />);
    await flushAsync();
    expect(asked()).toContain("ready");
    await emitEvent("call:show", true);
    expect(screen.getByRole("status")).toHaveTextContent("Recording continues");
  });
});
