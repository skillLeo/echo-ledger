// The app's messages in the new design's window (docs/v2/audit/parity.csv DT-HLP-013): the new design's toast, a press
// on the message goes where it is about, Esc on it or × closes it, an error is read out at once; classic's toast stays away.
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { beforeEach, describe, expect, it } from "vitest";
import { act, fireEvent, render, screen, within } from "@testing-library/react";
import { vi } from "vitest";
import MainApp from "../../views/main/MainApp";
import { callsOf, emitEvent, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeEntitlements, makeItem, makeSettings, makeStatus, makeTranscript } from "../../test/fixtures";
import { resetEntitlementsForTests } from "../../lib/entitlements";
import { forgetUnsavedLines } from "../library/unsavedLines";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const ITEMS = [makeItem("a", { title: "Bilal Usmani" }), makeItem("b", { title: "Weekly Zoom" })];

async function app(flags: Record<string, boolean>) {
  respond("app_status", makeStatus());
  respond("get_settings", makeSettings());
  respond("library_list", ITEMS);
  respond("library_refresh", ITEMS);
  respond("list_clients", { data: [] });
  respond("mic_users", []);
  respond("session_detail", {});
  respond("transcript_detail", makeTranscript({ id: "tr-a" }));
  respond("bin_list", { data: [] });
  respond("ui_flags", { ui_flags: flags, ui_classic: false });
  render(<MainApp />);
  await act(flushAsync);
  await act(flushAsync);
  await screen.findByRole("navigation", { name: "Main" });
}

beforeEach(() => {
  resetTauriMock();
  resetEntitlementsForTests(makeEntitlements());
});

describe("the app's messages in the new design", () => {
  it("DT-HLP-013: a message about a recording is the new design's toast; pressing it opens the recording", async () => {
    await app({ "ui_v2.shell": true, "ui_v2.library": true });
    await act(() => emitEvent("app:toast", { text: "The transcript is ready", target: { kind: "recording", id: "a" } }));
    await act(flushAsync);
    const toast = await screen.findByTestId("app-toast");
    expect(toast.closest('[aria-live="polite"]')).toBe(screen.getByTestId("app-messages"));
    expect(toast).toHaveTextContent("The transcript is ready");
    expect(document.querySelector(".toast-region")).toBeNull();
    fireEvent.click(within(toast).getByRole("button", { name: "The transcript is ready" }));
    await act(flushAsync);
    await act(flushAsync);
    expect(await screen.findByRole("heading", { level: 1, name: "Bilal Usmani" })).toBeInTheDocument();
    expect(screen.queryByTestId("app-toast")).toBeNull();
  });

  it("DT-HLP-013: an error is read out at once; Esc on it closes it, and so does ×; a message about nothing is plain text", async () => {
    await app({ "ui_v2.shell": true });
    await act(() => emitEvent("app:error", "The upload stopped: the server didn't answer."));
    await act(flushAsync);
    let toast = await screen.findByTestId("app-toast");
    expect(toast.closest('[role="alert"]')).toBe(screen.getByTestId("app-problems"));
    expect(within(toast).queryByRole("button", { name: /The upload stopped/ })).toBeNull();
    fireEvent.keyDown(within(toast).getByRole("button", { name: "Dismiss" }), { key: "Escape" });
    expect(screen.queryByTestId("app-toast")).toBeNull();
    await act(() => emitEvent("app:toast", "Copied"));
    await act(flushAsync);
    toast = await screen.findByTestId("app-toast");
    fireEvent.click(within(toast).getByRole("button", { name: "Dismiss" }));
    expect(screen.queryByTestId("app-toast")).toBeNull();
  });

  it("DT-HLP-013: the message regions are in the page before any message and stay after it; only the words change", async () => {
    await app({ "ui_v2.shell": true });
    const polite = await screen.findByTestId("app-messages");
    const assertive = screen.getByTestId("app-problems");
    expect(polite).toHaveAttribute("aria-live", "polite");
    expect(assertive).toHaveAttribute("aria-live", "assertive");
    expect(polite).toBeEmptyDOMElement();
    await act(() => emitEvent("app:toast", "Copied"));
    await act(flushAsync);
    expect(screen.getByTestId("app-messages")).toBe(polite);
    expect(polite).toHaveTextContent("Copied");
    await act(() => emitEvent("app:toast", "Renamed"));
    await act(flushAsync);
    expect(screen.getByTestId("app-messages")).toBe(polite);
    expect(polite).toHaveTextContent("Renamed");
    expect(polite).not.toHaveTextContent("Copied");
    fireEvent.click(within(polite).getByRole("button", { name: "Dismiss" }));
    expect(screen.getByTestId("app-messages")).toBe(polite);
    expect(polite).toBeEmptyDOMElement();
    expect(screen.getByTestId("app-problems")).toBe(assertive);
  });

  describe("a line typed in a transcript that couldn't be saved, and the Library left before the answer", () => {
    const NO_NET = "You're offline. Check your internet connection and try again.";
    const LOST = "The connection to the server was lost. Try again.";
    const typed = "Hello, this is Sam from Acme.";
    /** The recording open, its text being edited. */
    const editIt = async () => {
      await app({ "ui_v2.shell": true, "ui_v2.library": true });
      await act(() => emitEvent("app:toast", { text: "Ready", target: { kind: "recording", id: "a" } }));
      await act(flushAsync);
      fireEvent.click(await screen.findByRole("button", { name: "Ready" }));
      await act(flushAsync);
      await act(flushAsync);
      fireEvent.click(await screen.findByRole("button", { name: "Edit text" }));
    };
    const typeIn = (line: number, text: string) => {
      fireEvent.click(screen.getByRole("button", { name: new RegExp(`^Edit line ${line}:`) }));
      fireEvent.change(screen.getByRole("textbox", { name: "Edit line" }), { target: { value: text } });
    };
    const goAway = async () => {
      fireEvent.click(within(screen.getByRole("navigation", { name: "Main" })).getByRole("button", { name: /^Projects/ }));
      await act(flushAsync);
      expect(screen.queryByRole("heading", { level: 1, name: "Bilal Usmani" })).toBeNull();
    };
    /** Types in the recording's first line and goes to Projects before the server answers; what is handed back is that answer. */
    const leaveIt = async () => {
      let refuse: (why: unknown) => void = () => undefined;
      await editIt();
      respondWith("transcript_edit", () => new Promise((_, no) => { refuse = no; }));
      typeIn(1, typed);
      await goAway();
      expect(callsOf("transcript_edit")).toEqual([{ id: "tr-a", index: 0, text: typed, was: "Hello, this is Sam." }]);
      return async (why: unknown) => {
        await act(async () => refuse(why));
        await act(flushAsync);
      };
    };
    beforeEach(() => forgetUnsavedLines());

    it("the app itself says so, naming the recording; pressing it opens the recording, and the words wait in their line", async () => {
      const answer = await leaveIt();
      await answer(NO_NET);
      const said = `Your changes to Bilal Usmani weren't saved: ${NO_NET} What you typed stays in its line until you close this window.`;
      expect(screen.getByTestId("app-problems")).toHaveTextContent(said);
      fireEvent.click(within(screen.getByTestId("app-problems")).getByRole("button", { name: said }));
      await act(flushAsync);
      await act(flushAsync);
      expect(await screen.findByRole("heading", { level: 1, name: "Bilal Usmani" })).toBeInTheDocument();
      expect(screen.getByRole("textbox", { name: "Edit line" })).toHaveValue(typed);
      expect(callsOf("transcript_edit")).toHaveLength(1);
    });

    it("another device had changed the line: the app says so after the page was left, and the words wait under the newer text", async () => {
      const there = makeTranscript({ id: "tr-a" });
      const changed = { ...there, segments: there.segments.map((s, i) => (i === 0 ? { ...s, text: "Hello, this is Tom." } : s)) };
      const answer = await leaveIt();
      respond("transcript_detail", changed);
      await answer({ code: "line_changed", message: "This line has a newer text now. What you typed wasn't saved.", transcript: changed });
      const said = "Your changes to Bilal Usmani weren't saved: What you typed stays in its line until you close this window.";
      fireEvent.click(within(screen.getByTestId("app-problems")).getByRole("button", { name: said }));
      await act(flushAsync);
      await act(flushAsync);
      expect(await screen.findByRole("group", { name: "This line has a newer text now. What you typed wasn't saved:" })).toHaveTextContent(typed);
    });

    it("with no answer from the server it doesn't say that nothing was saved", async () => {
      const answer = await leaveIt();
      await answer(LOST);
      expect(screen.getByTestId("app-problems")).toHaveTextContent(`Your changes to Bilal Usmani may not be saved: ${LOST} What you typed stays in its line until you close this window.`);
    });

    it("the line got a newer text on another device while it was typed in: nothing is sent, and the app says where the words wait", async () => {
      let answer: () => void = () => undefined;
      const there = makeTranscript({ id: "tr-a" });
      const changed = { ...there, segments: there.segments.map((s, i) => (i === 0 ? { ...s, text: "Hello, this is Tom." } : s)) };
      await editIt();
      // The answer to line 2 brings the line 1 of the other device.
      respondWith("transcript_edit", () => new Promise((done) => { answer = () => done(changed); }));
      typeIn(2, "Hi Sam.");
      act(() => screen.getByRole("textbox", { name: "Edit line" }).blur());
      typeIn(1, typed);
      await act(async () => answer());
      respond("transcript_detail", changed);
      expect(screen.getByTestId("app-problems")).toBeEmptyDOMElement();
      await goAway();
      expect(callsOf("transcript_edit").map((c) => c.text)).toEqual(["Hi Sam."]);
      const said = "Your changes to Bilal Usmani weren't saved: What you typed stays in its line until you close this window.";
      expect(screen.getByTestId("app-problems")).toHaveTextContent(said);
      fireEvent.click(within(screen.getByTestId("app-problems")).getByRole("button", { name: said }));
      await act(flushAsync);
      await act(flushAsync);
      expect(await screen.findByRole("group", { name: "This line has a newer text now. What you typed wasn't saved:" })).toHaveTextContent(typed);
    });

    it("another sign-in before the answer: nothing is said about words its window doesn't have", async () => {
      const answer = await leaveIt();
      act(() => forgetUnsavedLines());
      await answer(NO_NET);
      expect(screen.getByTestId("app-problems")).toBeEmptyDOMElement();
    });
  });

  it("in a small window the message stands over the panel that lies over the page: its first words are never covered", () => {
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "styles", "v2.css"), "utf8");
    expect(css).toMatch(/\.el-panel--flyout \{[^}]*z-index: var\(--el-layer-overlay\);/);
    expect(css).toContain("body:has(.el-panel--flyout):not(:has(.el-scrim)) .el-app-toast { z-index: calc(var(--el-layer-overlay) + 1); }");
  });

  it("DT-HLP-013: classic's window keeps classic's toast", async () => {
    respond("app_status", makeStatus());
    respond("get_settings", makeSettings());
    respond("library_list", ITEMS);
    respond("library_refresh", ITEMS);
    respond("list_clients", { data: [] });
    respond("mic_users", []);
    render(<MainApp />);
    await screen.findByRole("heading", { name: "Library" });
    await act(flushAsync);
    await act(() => emitEvent("app:toast", "Copied"));
    await act(flushAsync);
    expect(document.querySelector(".toast-region")).toHaveTextContent("Copied");
    expect(screen.queryByTestId("app-toast")).toBeNull();
  });
});
