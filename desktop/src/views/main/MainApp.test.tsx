import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, renderHook, screen, waitFor, within } from "@testing-library/react";
import MainApp from "./MainApp";
import { callsOf, emitEvent, fail, flushAsync, listenerCount, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeEntitlements, makeItem, sampleEntitlements, makeNavigate, makePendingItem, makeRecording, makeSettings, makeStatus, makeUploadItem } from "../../test/fixtures";
import { OPEN_SECTION_EVENT, closeUpgradeSheet, resetEntitlementsForTests, useUpgradeSheet } from "../../lib/entitlements";
import type { AppStatus } from "../../lib/ipc";
import { fakeAnimations, prefersReducedMotion } from "../../test/motion";
import { answerConfirm } from "../../test/confirm";
import { resetLanguageForTests, setLanguage, stripIsolates } from "../../i18n";
import { speak } from "../../lib/speak";
import { oldNameNow, runHas } from "../../test/caFlags";
import { FLAGS_WAIT_MS } from "../../v2/flags";
import { forgetTook, tookNow } from "../../lib/took";
import { noteUploads, useLanding } from "../../lib/uploadsNow";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const THEME_KEY = "echoledger-theme";

function mockBackend(status: Partial<AppStatus> = {}) {
  respond("app_status", makeStatus(status));
  respond("library_list", [makeItem("a", { title: "Zoom with Acme" })]);
  respond("library_refresh", [makeItem("a", { title: "Zoom with Acme" })]);
  respond("get_settings", makeSettings());
  respond("list_clients", { data: [] });
  respond("mic_users", []);
  respond("session_detail", {});
  respond("transcript_detail", { id: "t", kind: "final", provider: "p", status: "completed", language: null, text: null, segments: [] });
}

const sidebar = () => document.querySelector(".sidebar") as HTMLElement;
/** A page's button in the sidebar (breadcrumbs and menus name the same pages). */
const nav = (name: string) => within(sidebar()).getByRole("button", { name });

/** The core says that nobody is signed in any more, and says so too when it is asked. */
async function signedOut() {
  const status = makeStatus({ paired: false });
  respond("app_status", status);
  await emitEvent("app:status", status);
}

async function renderPaired(status: Partial<AppStatus> = {}) {
  mockBackend(status);
  const view = render(<MainApp />);
  // The Library is loaded when first shown (src/v2): under load the first one took longer than the suite's 3 s wait.
  await screen.findByRole("heading", { name: "Library" }, { timeout: 15_000 });
  await flushAsync();
  return view;
}

beforeEach(() => {
  resetTauriMock();
  window.localStorage.clear();
  document.documentElement.removeAttribute("data-theme");
});

afterEach(async () => {
  await flushAsync();
  vi.useRealTimers();
  vi.restoreAllMocks();
});

describe("MainApp start-up and pairing gate", () => {
  it("shows a start-up message until the first status arrives", async () => {
    let release: (v: unknown) => void = () => undefined;
    mockBackend();
    respondWith("app_status", () => new Promise((resolve) => (release = resolve)));
    render(<MainApp />);
    expect(screen.getByText("Starting EchoLedger…")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /^Library/ })).not.toBeInTheDocument();
    await act(async () => release(makeStatus()));
    expect(await screen.findByRole("heading", { name: "Library" })).toBeInTheDocument();
    expect(screen.queryByText("Starting EchoLedger…")).not.toBeInTheDocument();
  });

  it("shows the pairing form instead of the app when this computer is not paired", async () => {
    mockBackend({ paired: false, serverUrl: null, deviceName: null });
    render(<MainApp />);
    expect(await screen.findByRole("heading", { name: "Sign in to EchoLedger" })).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /^Library/ })).not.toBeInTheDocument();
    expect(callsOf("library_list")).toHaveLength(0);
  });

  it("wears the new design until somebody signs in; after that the account's own choice counts", async () => {
    mockBackend({ paired: false, serverUrl: null, deviceName: null });
    render(<MainApp />);
    await screen.findByRole("heading", { name: "Sign in to EchoLedger" });
    expect(document.documentElement.dataset.design).toBe("v2");
    await emitEvent("app:status", makeStatus());
    await screen.findByRole("heading", { name: "Library" });
    expect(document.documentElement.dataset.design).toBeUndefined();
  });

  it("enters the app after pairing and tells the user the library will sync", async () => {
    mockBackend({ paired: false, serverUrl: null, deviceName: null });
    respond("pair_device", makeStatus({ deviceName: "Studio PC" }));
    render(<MainApp />);
    fireEvent.click(await screen.findByRole("button", { name: "Sign in with a code" }));
    await screen.findByRole("heading", { name: "Sign in with a code" });
    fireEvent.change(screen.getByLabelText(/Server address/), { target: { value: "https://ledger.example.test" } });
    fireEvent.change(screen.getByLabelText(/Sign-in code/), { target: { value: "ABCD-1234" } });
    fireEvent.click(screen.getByRole("button", { name: "Sign in with code" }));

    // After signing in, the Ready check (Phase 1C): Home with it.
    expect(await screen.findByRole("heading", { name: "Home", level: 1 })).toBeInTheDocument();
    expect(screen.getByTestId("ready-card")).toBeInTheDocument();
    // No account route on this server: the avatar is a person, never the computer's name.
    expect(screen.getByRole("button", { name: "Account menu: You" })).toBeInTheDocument();
    expect(screen.getByRole("status")).toHaveTextContent("Signed in. Your library will sync now.");
  });

  // A6.DU1: pairing errors are never shown; MainApp returns the pairing form before it renders the toast.
  it("shows the pairing error in an error toast and stays on the pairing form", async () => {
    mockBackend({ paired: false });
    respondWith("pair_device", () => Promise.reject("Server returned 422: The pairing code is invalid or has expired."));
    render(<MainApp />);
    fireEvent.click(await screen.findByRole("button", { name: "Sign in with a code" }));
    await screen.findByRole("heading", { name: "Sign in with a code" });
    fireEvent.change(screen.getByLabelText(/Sign-in code/), { target: { value: "NOPE" } });
    fireEvent.click(screen.getByRole("button", { name: "Sign in with code" }));
    // An error is said assertively (DESIGN_SYSTEM.md "Notices" 5).
    const toast = await screen.findByRole("alert");
    expect(toast).toHaveTextContent("Server returned 422: The pairing code is invalid or has expired.");
    expect(toast).toHaveClass("toast", "error");
    expect(screen.getByRole("heading", { name: "Sign in with a code" })).toBeInTheDocument();
  });

  it("goes back to the pairing form when the backend reports the device was unpaired", async () => {
    await renderPaired();
    await signedOut();
    expect(await screen.findByRole("heading", { name: "Sign in to EchoLedger" })).toBeInTheDocument();
  });

  it.each([
    ["it is signed out", { paired: false }],
    ["somebody signs in over the account that is there", { signIn: "sign-in-2" }],
  ])("forgets the files on their way when %s: whoever signs in next reads no name of the account before (DS-11)", async (_, next) => {
    await renderPaired();
    const { result } = renderHook(() => useLanding().map((u) => u.title));
    // Without internet the list can't say that it has it, so it waits.
    fail("library_refresh", "You're offline. Check your internet connection and try again.");
    act(() => noteUploads([makeUploadItem("u1", { imported: true, title: "Interview", state: "verifying", progress: 100, sessionId: "s1" })]));
    act(() => noteUploads([]));
    await act(flushAsync);
    expect(result.current).toEqual(["Interview"]);
    window.localStorage.setItem("echoledger-took", JSON.stringify({ at: Date.now(), took: [{ sound: 10, words: 90, views: 60 }] }));
    forgetTook({ restart: true });
    // The same sign-in's next status forgets nothing.
    await act(() => emitEvent("app:status", makeStatus({ pendingUploads: 1 })));
    expect([result.current, tookNow().length]).toEqual([["Interview"], 1]);
    await act(() => emitEvent("app:status", makeStatus(next)));
    await act(flushAsync);
    expect(result.current).toEqual([]);
    expect(tookNow(), "nor what its recordings took").toEqual([]);
  });

  // A6.DU1: the 401 "signed out on the server" error arrives together with the status that shows the sign-in form.
  it("keeps the 'signed out on the server' error visible on the sign-in form", async () => {
    await renderPaired();
    await emitEvent("app:error", "This computer was signed out on the server. Sign in again to upload.");
    await signedOut();
    expect(await screen.findByRole("heading", { name: "Sign in to EchoLedger" })).toBeInTheDocument();
    const toast = screen.getByRole("alert");
    expect(toast).toHaveTextContent("This computer was signed out on the server. Sign in again to upload.");
    expect(toast).toHaveClass("toast", "error");
  });

  // A6.DU1: errors that reach an unpaired window (network, certificate pin) are shown too.
  it("shows an app:error toast while the sign-in form is open", async () => {
    mockBackend({ paired: false, serverUrl: null, deviceName: null });
    render(<MainApp />);
    await screen.findByRole("heading", { name: "Sign in to EchoLedger" });
    await emitEvent("app:error", "Network error: the server's TLS certificate was not accepted (pin mismatch)");
    expect(screen.getByRole("alert")).toHaveTextContent("Network error: the server's TLS certificate was not accepted (pin mismatch)");
    expect(screen.getByRole("alert")).toHaveClass("error");
  });

  // A6.DU7: every screen has a main landmark (start-up, pairing form and the paired app).
  it("has a main landmark before and after pairing", async () => {
    let release: (v: unknown) => void = () => undefined;
    mockBackend({ paired: false, serverUrl: null, deviceName: null });
    respondWith("app_status", () => new Promise((resolve) => (release = resolve)));
    render(<MainApp />);
    expect(screen.getByRole("main")).toHaveTextContent("Starting EchoLedger…");
    await act(async () => release(makeStatus({ paired: false, serverUrl: null, deviceName: null })));
    expect(within(await screen.findByRole("main")).getByRole("heading", { name: "Sign in to EchoLedger" })).toBeInTheDocument();
    await emitEvent("app:status", makeStatus());
    expect(within(screen.getByRole("main")).getByRole("heading", { name: "Library" })).toBeInTheDocument();
    expect(screen.getAllByRole("main")).toHaveLength(1);
    await flushAsync();
  });

  describe("a cold start: the core has not heard from the server yet (ui_heard false)", () => {
    /** A newer core before its first config read has ended: everything off, not heard (ui_flags.rs `cached`). */
    const NOT_YET = { ui_flags: {}, ui_classic: false, ui_design: null, ui_heard: false };
    const HEARD_V2 = { ui_flags: { "ui_v2.shell": true, "ui_v2.library": true }, ui_classic: false, ui_design: null, ui_heard: true };
    /** The first draw loads the app's lazy chunks: on a busy machine (CI's Apple silicon runner, a full local run) that
     *  can take longer than waitFor's 1 s, so the first look is waited for up to 10 s. */
    const DRAWN = { timeout: 10_000 };
    /** Whether the classic look's sidebar is ever drawn, however briefly (Server 2025's first frame, run 51436833404). */
    function watchClassic(): { ever: () => boolean; stop: () => void } {
      let seen = false;
      const look = () => { seen ||= document.querySelector(".sidebar") !== null; };
      const watch = new MutationObserver(look);
      watch.observe(document.body, { childList: true, subtree: true });
      return { ever: () => (look(), seen), stop: () => watch.disconnect() };
    }

    it("keeps Starting EchoLedger… until the core's ui:flags, then draws the new look: never the classic one first", async () => {
      mockBackend();
      respond("ui_flags", NOT_YET);
      const classic = watchClassic();
      render(<MainApp />);
      await waitFor(() => expect(callsOf("ui_flags")).toHaveLength(1));
      await flushAsync();
      expect(screen.getByRole("main")).toHaveTextContent("Starting EchoLedger…");
      // A menu pick while it waits (View › Theme › Dark) waits too: it runs once the app is drawn, once.
      respond("set_window_theme", null);
      await emitEvent("menu:action", "view.themeDark");
      await flushAsync();
      expect(callsOf("set_window_theme")).toHaveLength(0);
      respond("ui_flags", HEARD_V2);
      await emitEvent("ui:flags", HEARD_V2);
      await waitFor(() => expect(document.querySelector('[data-shell="v2"]')).not.toBeNull(), DRAWN);
      expect(screen.queryByText("Starting EchoLedger…")).not.toBeInTheDocument();
      expect(classic.ever()).toBe(false);
      await waitFor(() => expect(callsOf("set_window_theme")).toEqual([{ theme: "dark" }]));
      classic.stop();
    });

    // BW-104: closing the main window destroys it, so it is often built while a call is being recorded.
    it("opened in the middle of a call it draws the new look, never the classic one", async () => {
      mockBackend({ recording: makeRecording(), trayState: "recording" });
      respond("ui_flags", HEARD_V2);
      const classic = watchClassic();
      render(<MainApp />);
      await waitFor(() => expect(document.querySelector('[data-shell="v2"]')).not.toBeNull(), DRAWN);
      await flushAsync();
      expect(classic.ever()).toBe(false);
      classic.stop();
    });

    it("waits FLAGS_WAIT_MS at most (a slow network): then the app as the read had it, and the late ui:flags applies at once", async () => {
      vi.useFakeTimers({ shouldAdvanceTime: true });
      mockBackend();
      respond("ui_flags", NOT_YET);
      render(<MainApp />);
      await waitFor(() => expect(callsOf("ui_flags")).toHaveLength(1));
      await flushAsync();
      expect(screen.getByText("Starting EchoLedger…")).toBeInTheDocument();
      await act(async () => void vi.advanceTimersByTime(FLAGS_WAIT_MS));
      expect(await screen.findByRole("heading", { name: "Library" }, DRAWN)).toBeInTheDocument();
      respond("ui_flags", HEARD_V2);
      await emitEvent("ui:flags", HEARD_V2);
      await waitFor(() => expect(document.querySelector('[data-shell="v2"]')).not.toBeNull(), DRAWN);
    });

    it("a core whose read has ended, with everything off, opens the app at once", async () => {
      mockBackend();
      respond("ui_flags", { ...NOT_YET, ui_heard: true });
      render(<MainApp />);
      expect(await screen.findByRole("heading", { name: "Library" })).toBeInTheDocument();
      expect(callsOf("ui_flags")).toHaveLength(1);
    });
  });

  it("stays on the start-up message when the status can never be read", async () => {
    mockBackend();
    fail("app_status", "state not ready");
    render(<MainApp />);
    await waitFor(() => expect(callsOf("app_status").length).toBeGreaterThan(0));
    expect(screen.getByText("Starting EchoLedger…")).toBeInTheDocument();
  });
});

describe("MainApp navigation", () => {
  it("opens on the library with the pages in the sidebar", async () => {
    await renderPaired();
    expect(sidebar()).toHaveTextContent("EchoLedger");
    expect(nav("Library")).toHaveClass("active");
    expect(nav("Home")).not.toHaveClass("active");
    expect(nav("Settings")).not.toHaveClass("active");
    expect(await within(screen.getByTestId("library-list")).findByText("Zoom with Acme")).toBeInTheDocument();
  });

  it("switches between Library, Home and Account and moves the active marker", async () => {
    await renderPaired();
    fireEvent.click(nav("Home"));
    expect(screen.getByRole("heading", { name: "Home", level: 1 })).toBeInTheDocument();
    expect(nav("Home")).toHaveClass("active");
    expect(nav("Library")).not.toHaveClass("active");
    expect(screen.queryByRole("heading", { name: "Library" })).not.toBeInTheDocument();

    fireEvent.click(nav("Settings"));
    expect(await screen.findByRole("heading", { name: "Settings", level: 1 })).toBeInTheDocument();
    expect(nav("Settings")).toHaveClass("active");

    fireEvent.click(nav("Library"));
    expect(screen.getByRole("heading", { name: "Library" })).toBeInTheDocument();
    expect(nav("Library")).toHaveClass("active");
    await flushAsync(); // the remounted library's cache read and sync settle inside the test
  });

  it("shows a live dot beside Home only while recording", async () => {
    const view = await renderPaired();
    expect(nav("Home").querySelector(".status-dot")).toBeNull();
    view.unmount();
    resetTauriMock();
    await renderPaired({ recording: makeRecording() });
    expect(nav("Home").querySelector(".status-dot")).toHaveClass("live");
  });

  it("says what is uploading in the sidebar and what is recording in the top bar (A3.4 mirrors the tray)", async () => {
    await renderPaired({ recording: makeRecording(), elapsedMs: 65_000, pendingUploads: 3 });
    expect(within(sidebar()).getByText("Uploading 3 recordings…")).toBeInTheDocument();
    expect(screen.getByTestId("recording-chip")).toHaveTextContent("Recording");
    expect(screen.getByTestId("recording-chip")).toHaveTextContent("1:05");
  });

  it("the top bar's time counts as the pill's (REC-03): 1:05.6 in is 1:05, never rounded up to 1:06", async () => {
    await renderPaired({ recording: makeRecording(), elapsedMs: 65_600 });
    expect(screen.getByTestId("recording-chip")).toHaveTextContent("1:05");
    expect(screen.getByTestId("recording-chip")).not.toHaveTextContent("1:06");
  });

  it("is quiet when nothing is on its way", async () => {
    await renderPaired();
    expect(within(sidebar()).queryByText(/Uploading/)).not.toBeInTheDocument();
    expect(screen.queryByTestId("recording-chip")).not.toBeInTheDocument();
  });
});

describe("MainApp sidebar and keys", () => {
  it("lists Home, Library, Projects, Activity, Shared and Upload, and collapses to a rail of icons that keep their names", async () => {
    await renderPaired();
    expect([...document.querySelectorAll(".nav .nav-btn")].map((b) => b.textContent)).toEqual(["Home", "Library", "Projects", "Activity", "Shared", "Upload"]);
    expect([...document.querySelectorAll(".sidebar-footer .nav-btn")].map((b) => b.querySelector(".nav-label")?.textContent)).toEqual(["Help & shortcuts", "Settings", "Collapse sidebar"]);
    expect(document.querySelector(".app")).toHaveStyle({ "--sidebar-w": "240px" });
    fireEvent.click(screen.getByRole("button", { name: "Collapse the sidebar" }));
    expect(document.querySelector(".app")).toHaveClass("collapsed");
    expect(document.querySelector(".app")).toHaveStyle({ "--sidebar-w": "64px" });
    expect(nav("Projects")).toHaveAttribute("title", "Projects");
    expect(window.localStorage.getItem("echoledger-sidebar")).toBe("collapsed");
    fireEvent.click(screen.getByRole("button", { name: "Expand the sidebar" }));
    expect(document.querySelector(".app")).not.toHaveClass("collapsed");
    expect(window.localStorage.getItem("echoledger-sidebar")).toBe("expanded");
    // "[" does the same from the keyboard, never while typing.
    fireEvent.keyDown(screen.getByLabelText("Search recordings"), { key: "[" });
    expect(document.querySelector(".app")).not.toHaveClass("collapsed");
    fireEvent.keyDown(document.body, { key: "[" });
    expect(document.querySelector(".app")).toHaveClass("collapsed");
  });

  it("resizes the sidebar between 200 and 320 px by its edge and keeps the width", async () => {
    await renderPaired();
    const edge = screen.getByRole("separator", { name: "Resize the sidebar" });
    fireEvent.keyDown(edge, { key: "End" });
    expect(document.querySelector(".app")).toHaveStyle({ "--sidebar-w": "320px" });
    fireEvent.keyDown(edge, { key: "ArrowRight" });
    expect(document.querySelector(".app")).toHaveStyle({ "--sidebar-w": "320px" });
    fireEvent.keyDown(edge, { key: "Home" });
    expect(document.querySelector(".app")).toHaveStyle({ "--sidebar-w": "200px" });
    expect(window.localStorage.getItem("echoledger-sidebar-width")).toBe("200");
    fireEvent.doubleClick(edge);
    expect(window.localStorage.getItem("echoledger-sidebar-width")).toBe("240");
  });

  it("resizes by dragging the edge, saves the width when the button is let go, and opens at it after a restart (MANUAL_QA 16-P1)", async () => {
    const first = await renderPaired();
    const edge = screen.getByRole("separator", { name: "Resize the sidebar" });
    fireEvent.pointerDown(edge, { clientX: 240, button: 0 });
    act(() => {
      window.dispatchEvent(new PointerEvent("pointermove", { clientX: 290 }));
    });
    expect(document.querySelector(".app")).toHaveStyle({ "--sidebar-w": "290px" });
    expect(window.localStorage.getItem("echoledger-sidebar-width")).toBeNull();
    act(() => {
      window.dispatchEvent(new PointerEvent("pointermove", { clientX: 900 }));
    });
    expect(document.querySelector(".app")).toHaveStyle({ "--sidebar-w": "320px" });
    act(() => {
      window.dispatchEvent(new PointerEvent("pointerup", { clientX: 900 }));
    });
    expect(window.localStorage.getItem("echoledger-sidebar-width")).toBe("320");
    first.unmount();
    resetTauriMock();
    await renderPaired();
    expect(document.querySelector(".app")).toHaveStyle({ "--sidebar-w": "320px" });
  });

  it("keeps the Activity count and every page's name as a tooltip on the rail (MANUAL_QA 16-P2)", async () => {
    window.localStorage.setItem("echoledger-sidebar", "collapsed");
    await renderPaired({ pendingDecisions: 2 });
    expect(document.querySelector(".app")).toHaveClass("collapsed");
    for (const name of ["Home", "Library", "Projects", "Shared", "Upload", "Settings"]) expect(nav(name)).toHaveAttribute("title", expect.stringContaining(name));
    expect(within(nav("Activity, 2 need you")).getByText("2")).toHaveClass("nav-count");
    expect(screen.getByRole("button", { name: /^Search recordings, settings and pages/ })).toBeInTheDocument();
    expect(screen.queryByRole("separator", { name: "Resize the sidebar" })).not.toBeInTheDocument();
  });

  it("marks a narrow page and leaves the column out by the page's own width, the sidebar's included (MANUAL_QA 16-P4)", async () => {
    const width = window.innerWidth;
    try {
      Object.defineProperty(window, "innerWidth", { configurable: true, value: 1440 });
      const view = await renderPaired();
      const app = () => document.querySelector(".app")!;
      expect(app()).not.toHaveClass("narrow");
      expect(app()).not.toHaveClass("no-column");
      // An 860 px window with the widest sidebar: 860 − 320 = 540 px of page (under 780 the sidebar is the rail).
      fireEvent.keyDown(screen.getByRole("separator", { name: "Resize the sidebar" }), { key: "End" });
      act(() => {
        Object.defineProperty(window, "innerWidth", { configurable: true, value: 860 });
        window.dispatchEvent(new Event("resize"));
      });
      expect(app()).toHaveClass("narrow", "no-column");
      // Folding the sidebar gives the page 796 px: still narrow, and the column needs 1120.
      fireEvent.click(screen.getByRole("button", { name: "Collapse the sidebar" }));
      expect(app()).toHaveClass("narrow", "no-column");
      // 1200 − 64 = 1136 px: room for the column; with the 320 px sidebar back, 880 px: the Library's two parts, no column.
      act(() => {
        Object.defineProperty(window, "innerWidth", { configurable: true, value: 1200 });
        window.dispatchEvent(new Event("resize"));
      });
      expect(app()).not.toHaveClass("narrow");
      expect(app()).not.toHaveClass("no-column");
      fireEvent.click(screen.getByRole("button", { name: "Expand the sidebar" }));
      expect(app()).not.toHaveClass("narrow");
      expect(app()).toHaveClass("no-column");
      view.unmount();
    } finally {
      Object.defineProperty(window, "innerWidth", { configurable: true, value: width });
    }
  });

  it("shows the sidebar's rail in a window too narrow for it (200 % text), without changing what was chosen", async () => {
    const width = window.innerWidth;
    try {
      window.localStorage.setItem("echoledger-sidebar", "expanded");
      Object.defineProperty(window, "innerWidth", { configurable: true, value: 430 });
      const view = await renderPaired();
      const app = () => document.querySelector(".app")!;
      expect(app()).toHaveClass("collapsed");
      // Opened there for the moment; what was chosen stays.
      fireEvent.click(screen.getByRole("button", { name: "Expand the sidebar" }));
      expect(app()).not.toHaveClass("collapsed");
      expect(window.localStorage.getItem("echoledger-sidebar")).toBe("expanded");
      fireEvent.click(screen.getByRole("button", { name: "Collapse the sidebar" }));
      expect(app()).toHaveClass("collapsed");
      // A wide window again: the sidebar as chosen.
      act(() => {
        Object.defineProperty(window, "innerWidth", { configurable: true, value: 1100 });
        window.dispatchEvent(new Event("resize"));
      });
      expect(app()).not.toHaveClass("collapsed");
      expect(window.localStorage.getItem("echoledger-sidebar")).toBe("expanded");
      view.unmount();
    } finally {
      Object.defineProperty(window, "innerWidth", { configurable: true, value: width });
    }
  });

  it("keeps Help, Account and Collapse out of the sidebar's scrolling part, and the top bar draggable on a Mac (MANUAL_QA 16-P4, 16-P5)", async () => {
    await renderPaired();
    const footer = sidebar().querySelector(".sidebar-footer")!;
    expect(footer.closest(".sidebar-main")).toBeNull();
    expect(sidebar().querySelector(".sidebar-main .nav")).not.toBeNull();
    expect(within(footer as HTMLElement).getAllByRole("button").map((b) => b.querySelector(".nav-label")?.textContent)).toEqual(["Help & shortcuts", "Settings", "Collapse sidebar"]);
    expect(document.querySelector("header.topbar")).toHaveAttribute("data-tauri-drag-region");
  });

  it("has one search: the sidebar's opens the window's search, which finds pages, settings and recordings", async () => {
    await renderPaired();
    expect(screen.queryByRole("combobox", { name: "Find a page" })).not.toBeInTheDocument();
    fireEvent.click(within(sidebar()).getByRole("button", { name: /^Search recordings, settings and pages/ }));
    const palette = await screen.findByRole("dialog", { name: "Command palette" });
    const field = within(palette).getByRole("combobox");
    fireEvent.change(field, { target: { value: "devices" } });
    expect(within(palette).getAllByRole("option", { name: /Devices/ })[0]).toBeInTheDocument();
    fireEvent.mouseDown(within(palette).getByRole("option", { name: /^Go to Devices/ }));
    expect(await screen.findByRole("heading", { name: "Devices", level: 1 })).toBeInTheDocument();
  });

  it("never answers a search with a dead end: recordings are still looked up, then it says where it looked", async () => {
    await renderPaired();
    fireEvent.click(within(sidebar()).getByRole("button", { name: /^Search recordings, settings and pages/ }));
    const palette = await screen.findByRole("dialog", { name: "Command palette" });
    fireEvent.change(within(palette).getByRole("combobox"), { target: { value: "qqzzxx" } });
    expect(within(palette).getByRole("status")).toHaveTextContent("Searching recordings and transcripts…");
    await waitFor(() => expect(within(palette).getByRole("status")).toHaveTextContent("Nothing matches “qqzzxx” in recordings, transcripts, settings or pages."), { timeout: 2000 });
    expect(within(palette).queryByText("No page matches.")).not.toBeInTheDocument();
  });

  it("? opens nothing behind an open window, also one of the new design", async () => {
    await renderPaired();
    const over = document.createElement("div");
    over.innerHTML = '<div role="dialog" aria-modal="true"><button type="button">OK</button></div>';
    document.body.append(over);
    fireEvent.keyDown(document.body, { key: "?" });
    await act(async () => { await new Promise((r) => setTimeout(r, 0)); });
    expect(screen.queryByRole("dialog", { name: "Help & shortcuts" })).toBeNull();
    over.remove();
  });

  it("opens Help & shortcuts with ? and from the sidebar", async () => {
    await renderPaired();
    fireEvent.keyDown(document.body, { key: "?" });
    const help = await screen.findByRole("dialog", { name: "Help & shortcuts" });
    expect(within(help).getByText("Next / previous recording in the list")).toBeInTheDocument();
    // D-079: a x at the top beside the title, and Close at the bottom.
    const closes = within(help).getAllByRole("button", { name: "Close" });
    expect(closes).toHaveLength(2);
    expect(closes[0].closest(".sheet-head")).not.toBeNull();
    fireEvent.click(closes[0]);
    expect(screen.queryByRole("dialog", { name: "Help & shortcuts" })).not.toBeInTheDocument();
  });

  it("points Help at places that exist, says how to get a screenshot, and opens them (D-078, D-125)", async () => {
    await renderPaired();
    fireEvent.click(within(sidebar()).getByRole("button", { name: /Help & shortcuts/ }));
    const help = await screen.findByRole("dialog", { name: "Help & shortcuts" });
    expect(help).not.toHaveTextContent(/Account → Preferences|console under Help/);
    expect(help).toHaveTextContent("Change the shortcuts in Settings › Keyboard shortcuts. Answers to common questions are in Settings › Help.");
    expect(help).not.toHaveTextContent(/user guide/i);
    // The words follow a switch that the core sends a moment after the window is drawn.
    await waitFor(() => expect(within(help).getByTestId("capture-help")).toHaveTextContent(runHas("ca_privacy_v2")
      ? "In calls and with the Assistant, EchoLedger's windows are private: left out of screenshots, screen shares and recordings. Each has its own Private toggle. For support, send Copy diagnostics"
      : oldNameNow("EchoLedger's windows show in your screenshots; only the live words (Live Assist, captions, translation) are hidden from them. For support, send Copy diagnostics")));
    expect(within(help).getByText(/Shift\+← \/ Shift\+→/)).toBeInTheDocument();
    fireEvent.click(within(help).getByRole("button", { name: "Help articles" }));
    expect(await screen.findByRole("heading", { name: "Help", level: 1 })).toBeInTheDocument();
    fireEvent.click(within(sidebar()).getByRole("button", { name: /Help & shortcuts/ }));
    fireEvent.click(within(await screen.findByRole("dialog", { name: "Help & shortcuts" })).getByRole("button", { name: "Screen-share privacy" }));
    expect(await screen.findByRole("heading", { name: "Screen-share privacy", level: 1 })).toBeInTheDocument();
  });

  it("opens Projects and Activity from the sidebar", async () => {
    respond("activity_list", { data: [], unread_count: 0 });
    respond("pending_list", []);
    await renderPaired();
    fireEvent.click(nav("Projects"));
    expect(await screen.findByRole("heading", { name: "Projects" })).toBeInTheDocument();
    expect(nav("Projects")).toHaveAttribute("aria-current", "page");
    fireEvent.click(nav("Activity"));
    expect(await screen.findByRole("heading", { name: "Activity" })).toBeInTheDocument();
    await flushAsync();
  });

  it("lists the pinned projects in the sidebar, every project in the Projects column, and opens one from either", async () => {
    mockBackend();
    respond("list_clients", { data: [
      { id: "c1", name: "Acme Holdings", parent_id: null, nested_session_count: 3, pinned: true },
      { id: "c3", name: "Invoices", parent_id: "c1", nested_session_count: 1 },
    ] });
    respond("client_workspace", { data: { client: { id: "c3", name: "Invoices", ai_notes: true }, ai: { configured: true, spent_usd: 0, budget_usd: 5, client_spent_usd: 0 }, brief: null, memory: [], notes: [], files: [] } });
    render(<MainApp />);
    const pinned = await screen.findByRole("list", { name: "Pinned projects" });
    expect(within(pinned).getByRole("button", { name: "Acme Holdings" })).toBeInTheDocument();
    expect(within(pinned).queryByRole("button", { name: "Invoices" })).not.toBeInTheDocument();
    fireEvent.click(nav("Projects"));
    const tree = await screen.findByRole("list", { name: "Projects in the column" });
    expect(within(tree).getByRole("button", { name: "Acme Holdings" })).toBeInTheDocument();
    expect(within(tree).getByText("3")).toBeInTheDocument();
    expect(within(tree).queryByRole("button", { name: "Invoices" })).not.toBeInTheDocument();
    fireEvent.click(within(tree).getByRole("button", { name: "Show the folders in Acme Holdings" }));
    fireEvent.click(within(tree).getByRole("button", { name: "Invoices" }));
    expect(await screen.findByRole("heading", { name: "Invoices" })).toBeInTheDocument();
    expect(within(screen.getByRole("list", { name: "Projects in the column" })).getByRole("button", { name: "Invoices" })).toHaveAttribute("aria-current", "true");
    expect(within(sidebar()).getByRole("button", { name: "Projects" })).toHaveAttribute("aria-current", "page");
    // The tree stays expanded on this computer.
    expect(JSON.parse(window.localStorage.getItem("echoledger-projects-open") ?? "[]")).toEqual(["c1"]);
    fireEvent.click(screen.getByRole("button", { name: "Collapse the sidebar" }));
    expect(screen.queryByRole("list", { name: "Pinned projects" })).not.toBeInTheDocument();
    await flushAsync();
  });

  it("reads the projects again shortly after the library changes", async () => {
    await renderPaired();
    const before = callsOf("list_clients").length;
    await emitEvent("library:updated", 1);
    await waitFor(() => expect(callsOf("list_clients").length).toBe(before + 1), { timeout: 3000 });
  });

  it("N starts a voice note, never while typing; Ctrl+K opens search", async () => {
    respond("toggle_mic_note", makeStatus({ recording: makeRecording({ mode: "mic_note" }) }));
    await renderPaired();
    fireEvent.keyDown(screen.getByLabelText("Search recordings"), { key: "n" });
    expect(callsOf("toggle_mic_note")).toHaveLength(0);
    fireEvent.keyDown(document.body, { key: "n" });
    await waitFor(() => expect(callsOf("toggle_mic_note")).toHaveLength(1));
    expect(screen.getByRole("heading", { name: "Record" })).toBeInTheDocument();
    // REC-03: nothing pops up; a screen reader still hears it, from a live region no one sees.
    await waitFor(() => expect(screen.getByTestId("spoken")).toHaveTextContent("Recording a voice note. Press N again to stop."));
    expect(screen.getByTestId("spoken")).toHaveClass("sr-only");
    expect(screen.getByTestId("spoken")).toHaveAttribute("aria-live", "polite");
    expect(document.querySelector(".toast")).toBeNull();
    fireEvent.keyDown(document.body, { key: "k", ctrlKey: true });
    expect(document.querySelector(".palette")).not.toBeNull();
  });

  it("what the page says for a screen reader only (lib/speak) is said by the window's one spoken region", async () => {
    await renderPaired();
    act(() => speak("Tip: More ways to record: voice note, import"));
    expect(screen.getByTestId("spoken")).toHaveTextContent("Tip: More ways to record: voice note, import");
  });

  it("N neither stops nor saves Record now's recording in the room as a voice note (REC-02)", async () => {
    await renderPaired({ recording: makeRecording({ mode: "mic_note", sourceApp: "other" }) });
    fireEvent.keyDown(document.body, { key: "n" });
    expect(callsOf("toggle_mic_note")).toHaveLength(0);
    expect(screen.getByRole("alert")).toHaveTextContent("A recording is running. Stop it before starting a voice note.");
  });

  it("does not start a voice note over a call that is being recorded", async () => {
    await renderPaired({ recording: makeRecording({ mode: "call" }) });
    fireEvent.keyDown(document.body, { key: "n" });
    expect(callsOf("toggle_mic_note")).toHaveLength(0);
    expect(screen.getByRole("alert")).toHaveTextContent("A recording is running. Stop it before starting a voice note.");
  });

  it("in an Urdu window N's refusal is in Urdu (REC-02)", async () => {
    await setLanguage("ur", { root: false });
    try {
      await renderPaired({ recording: makeRecording({ mode: "mic_note", sourceApp: "other" }) });
      fireEvent.keyDown(document.body, { key: "n" });
      expect(callsOf("toggle_mic_note")).toHaveLength(0);
      expect(stripIsolates(screen.getByRole("alert").textContent ?? "")).toContain("ایک ریکارڈنگ چل رہی ہے۔ وائس نوٹ شروع کرنے سے پہلے اسے بند کریں۔");
    } finally {
      resetLanguageForTests();
    }
  });
});

describe("MainApp theme (the avatar menu, v1.6)", () => {
  // The menu stays open after a theme is chosen (it is a switch, not an item).
  const openMenu = () => {
    if (!screen.queryByRole("menu")) fireEvent.click(screen.getByRole("button", { name: /^Account menu:/ }));
  };
  const item = (name: string) => within(screen.getByRole("radiogroup", { name: "Appearance" })).getByRole("radio", { name: name.replace("Theme: ", "") });

  it("starts on System and changes from the avatar menu", async () => {
    await renderPaired();
    openMenu();
    expect(item("Theme: System")).toHaveAttribute("aria-checked", "true");
    fireEvent.click(item("Theme: Light"));
    openMenu();
    expect(item("Theme: Light")).toHaveAttribute("aria-checked", "true");
    expect(item("Theme: System")).toHaveAttribute("aria-checked", "false");
  });

  it("applies the theme to the document and persists the choice", async () => {
    await renderPaired();
    openMenu();
    fireEvent.click(item("Theme: Light"));
    expect(document.documentElement.dataset.theme).toBe("light");
    expect(document.documentElement.style.colorScheme).toBe("light");
    expect(window.localStorage.getItem(THEME_KEY)).toBe("light");
    openMenu();
    fireEvent.click(item("Theme: Dark"));
    expect(document.documentElement.dataset.theme).toBe("dark");
    expect(window.localStorage.getItem(THEME_KEY)).toBe("dark");
  });

  it("restores the saved choice after a restart", async () => {
    window.localStorage.setItem(THEME_KEY, "dark");
    const first = await renderPaired();
    openMenu();
    expect(item("Theme: Dark")).toHaveAttribute("aria-checked", "true");
    first.unmount();
    resetTauriMock();
    window.localStorage.setItem(THEME_KEY, "light");
    await renderPaired();
    openMenu();
    expect(item("Theme: Light")).toHaveAttribute("aria-checked", "true");
  });

  it("is one Appearance row with the three choices side by side, not three theme items", async () => {
    await renderPaired();
    openMenu();
    expect(within(screen.getByRole("radiogroup", { name: "Appearance" })).getAllByRole("radio").map((r) => r.textContent)).toEqual(["System", "Light", "Dark"]);
    expect(screen.queryByRole("menuitemradio", { name: /^Theme:/ })).not.toBeInTheDocument();
  });
});

describe("MainApp top bar (v1.6, P4.3)", () => {
  const account = (extra: Record<string, unknown> = {}) => ({ name: "Sara Ahmed", email: "sara@example.test", email_verified: true, two_factor: false, google: false,
    created_at: null, workspace: { id: 1, name: "Acme team", role: "owner" }, deletes_at: null, ...extra });

  it("shows the workspace, the avatar's initials, and opens Account and Plan & usage from the avatar menu", async () => {
    respond("account_get", account());
    await renderPaired();
    expect(await screen.findByRole("button", { name: "Workspace: Acme team" })).toBeInTheDocument();
    const avatar = screen.getByRole("button", { name: "Account menu: Sara Ahmed" });
    expect(avatar).toHaveTextContent("SA");
    fireEvent.click(avatar);
    expect(screen.queryByRole("menuitem", { name: "Admin panel" })).not.toBeInTheDocument();
    expect(screen.queryByRole("menuitem", { name: "Plan & usage" })).not.toBeInTheDocument();
    fireEvent.click(screen.getByRole("menuitem", { name: "Settings" }));
    expect(await screen.findByRole("heading", { name: "Settings", level: 1 })).toBeInTheDocument();
  });

  it("keeps Invite people in the workspace menu with its badge on a Free plan, opening the upgrade sheet, not the browser (v1.6.2)", async () => {
    resetEntitlementsForTests();
    respond("entitlements_get", sampleEntitlements("free"));
    respond("account_get", account());
    await renderPaired();
    await waitFor(() => expect(callsOf("entitlements_get")).toHaveLength(1));
    fireEvent.click(await screen.findByRole("button", { name: "Workspace: Acme team" }));
    const invite = screen.getByRole("menuitem", { name: "Invite people, Team workspace is in Business" });
    expect(invite).toHaveTextContent("Invite peopleBusiness");
    fireEvent.click(invite);
    const flow = await screen.findByRole("dialog", { name: "Upgrade" });
    expect(flow).toHaveTextContent("Team workspace is in Business. You're on Free.");
    expect(callsOf("server_page_open")).toEqual([]);
  });

  it("opens the workspace in the browser from Invite people when the plan has teams", async () => {
    resetEntitlementsForTests();
    respond("entitlements_get", sampleEntitlements("business"));
    respond("account_get", account());
    await renderPaired();
    await waitFor(() => expect(callsOf("entitlements_get")).toHaveLength(1));
    fireEvent.click(await screen.findByRole("button", { name: "Workspace: Acme team" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Invite people" }));
    await waitFor(() => expect(callsOf("server_page_open")).toEqual([{ page: "app/workspace", serverUrl: null }]));
  });

  it("offers the admin panel only to the super admin, in the browser", async () => {
    respond("account_get", account({ super_admin: true }));
    respond("server_page_open", undefined);
    await renderPaired();
    fireEvent.click(await screen.findByRole("button", { name: "Account menu: Sara Ahmed" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Admin panel" }));
    await waitFor(() => expect(callsOf("server_page_open")).toEqual([{ page: "admin", serverUrl: null }]));
  });

  it("says the person's other workspaces without offering them, and switches in the browser (D-007, MANUAL_QA 16-P11)", async () => {
    respond("account_get", account({ workspaces: [{ id: 1, name: "Acme team", role: "owner", current: true }, { id: 2, name: "Personal", role: "owner" }] }));
    respond("server_page_open", undefined);
    await renderPaired();
    // The whole switcher opens it, its name too (D-121).
    fireEvent.click(within(await screen.findByRole("button", { name: "Workspace: Acme team" })).getByText("Acme team"));
    const menu = screen.getByRole("menu", { name: "Workspace: Acme team" });
    expect(menu).toHaveTextContent("This computer works in Acme team.");
    expect(within(screen.getByRole("list", { name: "Your other workspaces" })).getByText("Personal")).toBeInTheDocument();
    // Nothing that looks pickable but only opens the browser: no workspace is a menu item.
    expect(within(menu).queryByRole("menuitemradio")).not.toBeInTheDocument();
    expect(within(menu).queryByRole("menuitem", { name: /Personal|Acme team/ })).not.toBeInTheDocument();
    // Visible as a heading, and heard with the one row that acts (screen readers skip what isn't an item in a menu).
    expect(within(menu).getByText("Your other workspaces")).toBeInTheDocument();
    expect(within(menu).getByRole("menuitem", { name: "Switch or manage in the browser" })).toHaveAccessibleDescription(/This computer works in Acme team\..*Your other workspaces.*Personal/);
    fireEvent.click(within(menu).getByRole("menuitem", { name: "Switch or manage in the browser" }));
    await waitFor(() => expect(callsOf("server_page_open")).toEqual([{ page: "app/workspace", serverUrl: null }]));
  });

  it("lists every other workspace once, also when the server marks none as current (D-007)", async () => {
    respond("account_get", account({ workspaces: [{ id: 1, name: "Acme team", role: "owner" }, { id: 2, name: "Personal", role: "owner" }] }));
    await renderPaired();
    fireEvent.click(await screen.findByRole("button", { name: /^Workspace: / }));
    const others = within(screen.getByRole("list", { name: "Your other workspaces" })).getAllByRole("listitem").map((li) => li.textContent);
    const here = screen.getByRole("button", { name: /^Workspace: / }).getAttribute("aria-label")!.replace("Workspace: ", "");
    expect(others.some((o) => o?.startsWith(here))).toBe(false);
    expect(others).toHaveLength(1);
  });

  it("makes things from +: a voice note, a new project, a request link", async () => {
    respond("toggle_mic_note", makeStatus({ recording: makeRecording({ mode: "mic_note" }) }));
    respond("request_links", { data: [] });
    await renderPaired();
    fireEvent.click(screen.getByRole("button", { name: "Create" }));
    expect(screen.getAllByRole("menuitem").map((m) => m.textContent)).toEqual(["Record now", "Record a voice noteN", "Upload files", "New project", "Request link"]);
    fireEvent.click(screen.getByRole("menuitem", { name: "Record a voice note" }));
    await waitFor(() => expect(callsOf("toggle_mic_note")).toHaveLength(1));
    fireEvent.click(screen.getByRole("button", { name: "Create" }));
    fireEvent.click(screen.getByRole("menuitem", { name: "New project" }));
    expect(await screen.findByRole("dialog", { name: "New project" })).toBeInTheDocument();
  });

  it("signs out from the avatar menu after the confirmation", async () => {
    answerConfirm().mockReturnValue(true);
    await renderPaired();
    respondWith("unpair", () => {
      const status = makeStatus({ paired: false, serverUrl: null, deviceName: null });
      respond("app_status", status);
      return status;
    });
    fireEvent.click(screen.getByRole("button", { name: /^Account menu:/ }));
    fireEvent.click(screen.getByRole("menuitem", { name: "Sign out" }));
    // The sign-in page is compiled when first shown: under load that took longer than the suite's 3 s wait.
    expect(await screen.findByRole("heading", { name: "Sign in to EchoLedger" }, { timeout: 15_000 })).toBeInTheDocument();
  }, 60_000);
});

describe("MainApp events, toasts and polling", () => {
  it("updates the sidebar from app:status events", async () => {
    await renderPaired();
    await emitEvent("app:status", makeStatus({ captionsLive: true, pendingUploads: 1, deviceName: "Renamed PC" }));
    expect(screen.getByRole("button", { name: "Account menu: You" })).toBeInTheDocument();
    expect(within(sidebar()).getByText("Uploading 1 recording…")).toBeInTheDocument();
  });

  it("goes where a toast is about when it is clicked (DESIGN_SYSTEM.md Notices, v1.6.1)", async () => {
    await renderPaired();
    // The core says where its notice goes.
    await emitEvent("app:toast", { text: "Uploaded 2 recording(s) for transcription", target: { kind: "page", page: "activity" } });
    fireEvent.click(screen.getByRole("button", { name: "Uploaded 2 recording(s) for transcription" }));
    expect(await screen.findByRole("heading", { name: "Activity", level: 1 })).toBeInTheDocument();
    expect(screen.queryByRole("status")).not.toBeInTheDocument();
    // A plain one is about nothing in particular: not clickable.
    await emitEvent("app:toast", "Copied the last 2 minutes of captions");
    expect(screen.getByRole("status")).not.toHaveClass("has-target");
    expect(screen.queryByRole("button", { name: "Copied the last 2 minutes of captions" })).not.toBeInTheDocument();
  });

  it("goes to the fix from an error toast that has one", async () => {
    await renderPaired({ recording: makeRecording({ mode: "call" }) });
    fireEvent.keyDown(document.body, { key: "n" });
    fireEvent.click(screen.getByRole("button", { name: "A recording is running. Stop it before starting a voice note." }));
    expect(await screen.findByRole("heading", { name: "Home", level: 1 })).toBeInTheDocument();
  });

  it("closes the newest toast with Esc before the page hears it", async () => {
    await renderPaired();
    fireEvent.click(within(screen.getByTestId("library-list")).getByText("Zoom with Acme").closest("button")!);
    await flushAsync();
    expect(screen.getByRole("heading", { name: "Zoom with Acme" })).toBeInTheDocument();
    await emitEvent("app:toast", "Library synced");
    fireEvent.keyDown(document.body, { key: "Escape" });
    expect(screen.queryByRole("status")).not.toBeInTheDocument();
    // The recording stays open: the Esc was the toast's.
    expect(screen.getByRole("heading", { name: "Zoom with Acme" })).toBeInTheDocument();
    fireEvent.keyDown(document.body, { key: "Escape" });
    expect(screen.queryByRole("heading", { name: "Zoom with Acme" })).not.toBeInTheDocument();
  });

  it("never offers a toast's target before the window is open (the sign-in form)", async () => {
    mockBackend({ paired: false, serverUrl: null, deviceName: null });
    render(<MainApp />);
    await screen.findByRole("heading", { name: "Sign in to EchoLedger" });
    await emitEvent("app:toast", { text: "Signed out", target: { kind: "page", page: "activity" } });
    expect(screen.getByRole("status")).not.toHaveClass("has-target");
  });

  it("shows app:error as an error toast and app:toast as a normal toast", async () => {
    await renderPaired();
    await emitEvent("app:error", "No sound was captured, so nothing was saved.");
    expect(screen.getByRole("alert")).toHaveTextContent("No sound was captured, so nothing was saved.");
    expect(screen.getByRole("alert")).toHaveClass("error");
    await emitEvent("app:toast", "Uploaded 2 recording(s) for transcription");
    expect(screen.getByRole("status")).toHaveTextContent("Uploaded 2 recording(s) for transcription");
    expect(screen.getByRole("status")).not.toHaveClass("error");
  });

  it("hides a message after 6 seconds and an error after 10, and restarts the timer when a new one replaces it", async () => {
    await renderPaired();
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout"] });
    await emitEvent("app:toast", "first");
    await act(async () => {
      await vi.advanceTimersByTimeAsync(5_000);
    });
    expect(screen.getByRole("status")).toHaveTextContent("first");
    await emitEvent("app:toast", "second");
    await act(async () => {
      await vi.advanceTimersByTimeAsync(5_000);
    });
    expect(screen.getByRole("status")).toHaveTextContent("second");
    await act(async () => {
      await vi.advanceTimersByTimeAsync(1_100);
    });
    expect(screen.queryByRole("status")).not.toBeInTheDocument();
    await emitEvent("app:error", "Could not save");
    await act(async () => {
      await vi.advanceTimersByTimeAsync(9_000);
    });
    expect(screen.getByRole("alert")).toHaveTextContent("Could not save");
    await act(async () => {
      await vi.advanceTimersByTimeAsync(1_100);
    });
    expect(screen.queryByRole("alert")).not.toBeInTheDocument();
  });

  it("re-reads the status every 1.5 seconds", async () => {
    mockBackend();
    vi.useFakeTimers({ toFake: ["setInterval", "clearInterval"] });
    const { unmount } = render(<MainApp />);
    await act(async () => {
      await Promise.resolve();
    });
    expect(callsOf("app_status")).toHaveLength(1);
    await act(async () => {
      vi.advanceTimersByTime(1_500);
    });
    expect(callsOf("app_status")).toHaveLength(2);
    await act(async () => {
      vi.advanceTimersByTime(3_000);
    });
    expect(callsOf("app_status")).toHaveLength(4);
    unmount();
    await act(async () => {
      vi.advanceTimersByTime(10_000);
    });
    expect(callsOf("app_status")).toHaveLength(4);
  });

  it("subscribes to the three backend events and unsubscribes on unmount", async () => {
    const { unmount } = await renderPaired();
    for (const event of ["app:status", "app:error", "app:toast"]) await waitFor(() => expect(listenerCount(event)).toBe(1));
    unmount();
    for (const event of ["app:status", "app:error", "app:toast"]) await waitFor(() => expect(listenerCount(event)).toBe(0));
  });
});

describe("MainApp action runner", () => {
  it("turns a rejected action into an error toast and keeps the screen", async () => {
    await renderPaired();
    respondWith("record_now", () => Promise.reject("Audio error: no input device"));
    fireEvent.click(nav("Home"));
    fireEvent.click(screen.getByRole("button", { name: "Record now" }));
    const toast = await screen.findByRole("alert");
    expect(toast).toHaveTextContent("Audio error: no input device");
    expect(toast).toHaveClass("error");
    expect(screen.getByRole("heading", { name: "Home", level: 1 })).toBeInTheDocument();
  });

  it("shows the success message and refreshes the status after an action", async () => {
    await renderPaired();
    respond("copy_last_minutes", "Me: hi");
    fireEvent.click(nav("Home"));
    const before = callsOf("app_status").length;
    fireEvent.click(screen.getByRole("button", { name: "Copy last 2 minutes" }));
    expect(await screen.findByRole("status")).toHaveTextContent("Copied the last 2 minutes");
    await waitFor(() => expect(callsOf("app_status").length).toBeGreaterThan(before));
  });

  it("flips the captions switch after the status reports captions live", async () => {
    await renderPaired();
    fireEvent.click(nav("Home"));
    respond("toggle_captions", makeStatus({ captionsLive: true }));
    respond("app_status", makeStatus({ captionsLive: true }));
    fireEvent.click(screen.getByRole("switch", { name: "Toggle live captions" }));
    await waitFor(() => expect(screen.getByRole("switch", { name: "Toggle live captions" })).toHaveClass("on"));
  });

  it("opens a sidebar group from its whole row for now, and only its arrow is remembered (D-121)", async () => {
    window.localStorage.setItem("echoledger-sidebar-open", JSON.stringify([]));
    const width = window.innerWidth;
    try {
      Object.defineProperty(window, "innerWidth", { configurable: true, value: 1000 });
      const first = await renderPaired();
      expect(within(sidebar()).queryByRole("list", { name: "Shared" })).not.toBeInTheDocument();
      fireEvent.click(nav("Shared"));
      expect(within(sidebar()).getByRole("list", { name: "Shared" })).toBeInTheDocument();
      expect(JSON.parse(window.localStorage.getItem("echoledger-sidebar-open")!)).toEqual([]);
      fireEvent.click(within(sidebar()).getByRole("button", { name: "Hide what is shared" }));
      expect(within(sidebar()).queryByRole("list", { name: "Shared" })).not.toBeInTheDocument();
      // A window too narrow for the Library's own folder column: its row shows them in the sidebar, for now.
      fireEvent.click(nav("Library"));
      expect(within(sidebar()).getByRole("list", { name: "Smart folders in the sidebar" })).toBeInTheDocument();
      expect(JSON.parse(window.localStorage.getItem("echoledger-sidebar-open")!)).toEqual([]);
      // Widened until the column shows: the sidebar's copy closes, and stays closed when the window narrows again.
      Object.defineProperty(window, "innerWidth", { configurable: true, value: 1440 });
      act(() => void window.dispatchEvent(new Event("resize")));
      expect(within(sidebar()).queryByRole("list", { name: "Smart folders in the sidebar" })).not.toBeInTheDocument();
      Object.defineProperty(window, "innerWidth", { configurable: true, value: 1000 });
      act(() => void window.dispatchEvent(new Event("resize")));
      expect(within(sidebar()).queryByRole("list", { name: "Smart folders in the sidebar" })).not.toBeInTheDocument();
      expect(JSON.parse(window.localStorage.getItem("echoledger-sidebar-open")!)).toEqual([]);
      first.unmount();
      // Wide enough for the column: the Library's row leaves the sidebar's copy closed; the arrow opens and keeps it.
      Object.defineProperty(window, "innerWidth", { configurable: true, value: 1440 });
      await renderPaired();
      fireEvent.click(nav("Library"));
      expect(within(sidebar()).queryByRole("list", { name: "Smart folders in the sidebar" })).not.toBeInTheDocument();
      fireEvent.click(within(sidebar()).getByRole("button", { name: "Show Library's smart folders" }));
      expect(within(sidebar()).getByRole("list", { name: "Smart folders in the sidebar" })).toBeInTheDocument();
      expect(JSON.parse(window.localStorage.getItem("echoledger-sidebar-open")!)).toEqual(["library"]);
    } finally {
      Object.defineProperty(window, "innerWidth", { configurable: true, value: width });
    }
  });

  it("leaves Ctrl/Cmd+K alone while a question is on screen: it is answered first", async () => {
    await renderPaired();
    fireEvent.click(nav("Settings"));
    fireEvent.click(await within(await screen.findByRole("navigation", { name: "Settings" })).findByRole("button", { name: "Sign out" }));
    // Settings' own Sign out dialog (not asked through confirmAction): one press, checked right after it.
    const question = await screen.findByRole("alertdialog", { name: "Sign out of this computer?" });
    fireEvent.keyDown(document.activeElement!, { key: "k", ctrlKey: true });
    expect(screen.queryByRole("dialog", { name: "Command palette" })).not.toBeInTheDocument();
    fireEvent.click(within(question).getByRole("button", { name: "Cancel" }));
    fireEvent.keyDown(document.body, { key: "k", ctrlKey: true });
    expect(await screen.findByRole("dialog", { name: "Command palette" })).toBeInTheDocument();
  });

  it("signing out from Settings returns to the sign-in form", async () => {
    await renderPaired();
    // As the core: once signed out, its status says so.
    const signedOut = makeStatus({ paired: false, serverUrl: null, deviceName: null });
    respondWith("unpair", () => {
      respond("app_status", signedOut);
      return signedOut;
    });
    fireEvent.click(nav("Settings"));
    fireEvent.click(await within(await screen.findByRole("navigation", { name: "Settings" })).findByRole("button", { name: "Sign out" }));
    fireEvent.click(within(await screen.findByRole("alertdialog", { name: "Sign out of this computer?" })).getByRole("button", { name: "Sign out" }));
    expect(await screen.findByRole("heading", { name: "Sign in to EchoLedger" })).toBeInTheDocument();
  });

  it("a status read asked before signing out, answered after it, never puts the signed-in app back", async () => {
    await renderPaired();
    // The 1.5 s status read goes out while the person signs out, and its answer (still signed in, as it was when read)
    // comes after the sign-out's: a slow computer (CI's Intel Mac) does that.
    let stale: (v: unknown) => void = () => undefined;
    const signedOut = makeStatus({ paired: false, serverUrl: null, deviceName: null });
    // As the core: the first read is held; every later one says what is true when it is read, signed in until the
    // sign-out, signed out after it. (Saying "signed out" before it made a slow runner's next 1.5 s read sign the app
    // out by itself before Sign out was pressed.)
    let held = false;
    let out = false;
    respondWith("app_status", () => {
      if (held) return out ? signedOut : makeStatus();
      held = true;
      return new Promise((resolve) => (stale = resolve));
    });
    const asked = callsOf("app_status").length;
    await waitFor(() => expect(callsOf("app_status").length).toBe(asked + 1));
    respondWith("unpair", () => {
      out = true;
      return signedOut;
    });
    fireEvent.click(nav("Settings"));
    fireEvent.click(await within(await screen.findByRole("navigation", { name: "Settings" })).findByRole("button", { name: "Sign out" }));
    fireEvent.click(within(await screen.findByRole("alertdialog", { name: "Sign out of this computer?" })).getByRole("button", { name: "Sign out" }));
    expect(await screen.findByRole("heading", { name: "Sign in to EchoLedger" })).toBeInTheDocument();
    await act(async () => stale(makeStatus()));
    await flushAsync();
    expect(screen.getByRole("heading", { name: "Sign in to EchoLedger" })).toBeInTheDocument();
    expect(screen.queryByRole("heading", { name: "Library" })).not.toBeInTheDocument();
  });
});

describe("MainApp monthly transcription limit (A5.2)", () => {
  const banner = () => screen.queryByTestId("budget-banner");

  it("shows nothing while the budget is fine", async () => {
    await renderPaired({ budget: "ok" });
    expect(banner()).not.toBeInTheDocument();
  });

  it("keeps a banner up while the limit is reached, on every page, with no timer; × closes it until the state changes (v1.6.1)", async () => {
    resetEntitlementsForTests();
    respond("entitlements_get", sampleEntitlements("pro"));
    respond("upgrade_request_latest", null);
    respond("account_get", { name: "Sam", email: "sam@example.test", email_verified: true, two_factor: false, google: false, created_at: null, workspace: null, deletes_at: null });
    await renderPaired({ budget: "reached" });
    expect(banner()).toHaveTextContent("Monthly transcription limit reached. New recordings are kept as audio only.");
    expect(banner()).toHaveClass("danger");
    // A state: it never hides by itself (Notice's own tests prove a notice without a time has no timer).
    expect(banner()!.querySelector(".notice-timer")).toBeNull();
    fireEvent.click(nav("Home"));
    expect(banner()).toHaveTextContent("Monthly transcription limit reached.");
    fireEvent.click(nav("Settings"));
    await screen.findByRole("heading", { name: "Settings", level: 1 });
    expect(banner()).toBeInTheDocument();
    // A click goes to Plan & usage; × closes it for this state.
    fireEvent.click(within(banner()!).getByRole("button", { name: /Open Plan & usage/ }));
    expect(await screen.findByRole("heading", { name: "Plan & usage", level: 1 })).toBeInTheDocument();
    expect(banner()).not.toBeInTheDocument();
    await emitEvent("app:status", makeStatus({ budget: "reached", captionsLive: true }));
    expect(banner()).not.toBeInTheDocument();
  });

  it("warns at 80% and lets the user dismiss the warning for the session", async () => {
    await renderPaired({ budget: "warn" });
    expect(banner()).toHaveTextContent("You have used 80% of this month's transcription limit.");
    expect(banner()).toHaveClass("warn");
    fireEvent.click(within(banner()!).getByRole("button", { name: "Dismiss" }));
    expect(banner()).not.toBeInTheDocument();
    await emitEvent("app:status", makeStatus({ budget: "warn", captionsLive: true }));
    expect(banner()).not.toBeInTheDocument();
  });

  it("replaces a dismissed warning with the limit-reached banner", async () => {
    await renderPaired({ budget: "warn" });
    fireEvent.click(within(banner()!).getByRole("button", { name: "Dismiss" }));
    await emitEvent("app:status", makeStatus({ budget: "reached" }));
    expect(banner()).toHaveTextContent("Monthly transcription limit reached.");
    await emitEvent("app:status", makeStatus({ budget: "ok" }));
    expect(banner()).not.toBeInTheDocument();
  });

  it("does not use the toast's status role, so toasts stay distinguishable", async () => {
    await renderPaired({ budget: "reached" });
    expect(screen.queryByRole("status")).not.toBeInTheDocument();
  });
});

describe("MainApp shows what the tray says (A3.4)", () => {
  it("says Paused in the top bar while a recording is paused", async () => {
    await renderPaired({ recording: makeRecording(), paused: true, trayState: "paused" });
    expect(screen.getByTestId("recording-chip")).toHaveTextContent("Paused");
    expect(screen.getByTestId("recording-chip").querySelector(".status-dot")).toHaveClass("paused");
  });

  it("does not say Paused while recording", async () => {
    await renderPaired({ recording: makeRecording(), trayState: "recording" });
    expect(screen.getByTestId("recording-chip")).not.toHaveTextContent("Paused");
  });

  it("counts the recordings waiting for a decision on the bell and Waiting, and opens them from Home", async () => {
    await renderPaired({ pendingDecisions: 2, trayState: "attention" });
    expect(screen.getByRole("button", { name: "Notifications, 2 need you" })).toBeInTheDocument();
    const waiting = within(screen.getByRole("list", { name: "Smart folders" })).getByRole("button", { name: "Waiting" });
    expect(waiting).toHaveTextContent("2");
    fireEvent.click(nav("Settings"));
    await screen.findByRole("heading", { name: "Settings", level: 1 });
    fireEvent.click(nav("Home"));
    fireEvent.click(screen.getByRole("button", { name: "Review" }));
    expect(screen.getByRole("heading", { name: "Waiting", level: 1 })).toBeInTheDocument();
    expect(nav("Library")).toHaveClass("active");
  });

  it("points at uploads that stopped", async () => {
    await renderPaired({ failedUploads: 1, trayState: "attention" });
    expect(within(screen.getByRole("list", { name: "Smart folders" })).getByRole("button", { name: "Failed uploads" })).toHaveTextContent("1");
    fireEvent.click(nav("Home"));
    fireEvent.click(within(screen.getByRole("region", { name: "Needs you" })).getByRole("button", { name: "Open" }));
    expect(screen.getByRole("heading", { name: "Failed uploads", level: 1 })).toBeInTheDocument();
  });

  it("shows nothing that needs you when idle", async () => {
    await renderPaired();
    expect(screen.getByRole("button", { name: "Notifications" })).toBeInTheDocument();
    fireEvent.click(nav("Home"));
    expect(screen.queryByRole("region", { name: "Needs you" })).not.toBeInTheDocument();
    expect(screen.queryByTestId("recording-chip")).not.toBeInTheDocument();
  });
});

describe("MainApp main:navigate", () => {
  beforeEach(() => {
    Object.defineProperty(Element.prototype, "scrollIntoView", { configurable: true, value: vi.fn() });
  });

  it("listens for main:navigate and stops on unmount", async () => {
    const { unmount } = await renderPaired();
    await waitFor(() => expect(listenerCount("main:navigate")).toBe(1));
    unmount();
    await waitFor(() => expect(listenerCount("main:navigate")).toBe(0));
  });

  it("switches to the requested view", async () => {
    await renderPaired();
    await emitEvent("main:navigate", makeNavigate({ view: "settings" }));
    expect(await screen.findByRole("heading", { name: "Settings", level: 1 })).toBeInTheDocument();
    expect(nav("Settings")).toHaveClass("active");
    await emitEvent("main:navigate", makeNavigate({ view: "record" }));
    expect(screen.getByRole("heading", { name: "Record" })).toBeInTheDocument();
  });

  it("the menus' Call Assistant goes to Home in the classic shell, where the assistant's start is", async () => {
    await renderPaired();
    expect(screen.getByRole("heading", { name: "Library" })).toBeInTheDocument();
    await emitEvent("main:navigate", makeNavigate({ view: "coach", section: "practice" }));
    expect(await screen.findByRole("heading", { name: "Record" })).toBeInTheDocument();
  });

  it("ignores an unknown view", async () => {
    await renderPaired();
    await emitEvent("main:navigate", { view: "elsewhere", pendingId: null, rename: false });
    expect(screen.getByRole("heading", { name: "Library" })).toBeInTheDocument();
  });

  it("opens the library on a waiting recording, highlights it and opens its title for renaming", async () => {
    await renderPaired();
    respond("pending_list", [makePendingItem("pend-1"), makePendingItem("pend-2", { sourceApp: "google_meet" })]);
    fireEvent.click(nav("Home"));
    await emitEvent("main:navigate", makeNavigate({ view: "library", pendingId: "pend-2", rename: true }));
    expect(screen.getByRole("heading", { name: "Library" })).toBeInTheDocument();
    // The waiting list opens by itself (it starts as one collapsed summary card).
    const row = await screen.findByTestId("pending-pend-2");
    expect(screen.getByRole("button", { name: "Hide" })).toHaveAttribute("aria-expanded", "true");
    await waitFor(() => expect(row).toHaveClass("highlight"));
    expect(screen.getByTestId("pending-pend-1")).not.toHaveClass("highlight");
    expect(Element.prototype.scrollIntoView).toHaveBeenCalled();
    expect(within(row).getByRole("textbox", { name: "Title" })).toHaveFocus();
  });

  it("does not highlight or reopen the title again after leaving the library and coming back", async () => {
    await renderPaired();
    respond("pending_list", [makePendingItem("pend-1")]);
    await emitEvent("main:navigate", makeNavigate({ view: "library", pendingId: "pend-1", rename: true }));
    await waitFor(() => expect(screen.getByTestId("pending-pend-1")).toHaveClass("highlight"));
    fireEvent.click(nav("Home"));
    fireEvent.click(nav("Library"));
    // Back on the Library the waiting list is the collapsed card again; the old request does not reopen it.
    const review = await screen.findByRole("button", { name: "Review" });
    await flushAsync();
    expect(review).toHaveAttribute("aria-expanded", "false");
    expect(screen.queryByTestId("pending-pend-1")).not.toBeInTheDocument();
    fireEvent.click(review);
    const row = screen.getByTestId("pending-pend-1");
    await flushAsync();
    expect(row).not.toHaveClass("highlight");
    expect(within(row).queryByRole("textbox")).not.toBeInTheDocument();
    // A second request for the same recording works again.
    await emitEvent("main:navigate", makeNavigate({ view: "library", pendingId: "pend-1", rename: false }));
    await waitFor(() => expect(screen.getByTestId("pending-pend-1")).toHaveClass("highlight"));
  });

  async function renderOnSmartFolder(folder: string, status: Partial<AppStatus> = {}) {
    mockBackend(status);
    respond("library_views", { folders: { inbox: 1, shared: 1 } });
    respond("library_folder", []);
    respond("shared_with_me", { data: [] });
    render(<MainApp />);
    const folders = await screen.findByRole("list", { name: "Smart folders" });
    fireEvent.click(await within(folders).findByRole("button", { name: folder }));
    expect(await screen.findByRole("heading", { name: folder })).toBeInTheDocument();
    await flushAsync();
  }

  it("opens the after-call title field from a smart folder too (the waiting recordings are in the whole Library)", async () => {
    await renderOnSmartFolder("Inbox");
    respond("pending_list", [makePendingItem("pend-1")]);
    await emitEvent("main:navigate", makeNavigate({ view: "library", pendingId: "pend-1", rename: true }));
    expect(await screen.findByRole("heading", { name: "Library" })).toBeInTheDocument();
    const row = await screen.findByTestId("pending-pend-1");
    await waitFor(() => expect(within(row).getByRole("textbox", { name: "Title" })).toHaveFocus());
  });

  it("opens a clicked notification's recording from Shared with me", async () => {
    await renderOnSmartFolder("Shared with me");
    await emitEvent("main:navigate", makeNavigate({ view: "library", recordingId: "a" }));
    expect(await screen.findByRole("heading", { name: "Library" })).toBeInTheDocument();
    expect(await screen.findByRole("heading", { name: "Zoom with Acme" })).toBeInTheDocument();
  });

  it("goes to the whole Library from the command palette", async () => {
    await renderOnSmartFolder("Inbox");
    fireEvent.keyDown(window, { key: "k", ctrlKey: true });
    const input = within(await screen.findByRole("dialog", { name: "Command palette" })).getByRole("combobox");
    fireEvent.change(input, { target: { value: "go to library" } });
    fireEvent.keyDown(input, { key: "Enter" });
    expect(await screen.findByRole("heading", { name: "Library" })).toBeInTheDocument();
  });

  it("shows the waiting recordings from the column while a smart folder is open", async () => {
    await renderOnSmartFolder("Inbox", { pendingDecisions: 1 });
    respond("pending_list", [makePendingItem("pend-1")]);
    fireEvent.click(within(screen.getByRole("list", { name: "Smart folders" })).getByRole("button", { name: "Waiting" }));
    expect(await screen.findByRole("heading", { name: "Waiting", level: 1 })).toBeInTheDocument();
    expect(await screen.findByRole("button", { name: "Review" })).toBeInTheDocument();
  });
});

describe("command palette (B9)", () => {
  beforeEach(() => resetTauriMock());

  it("opens with Ctrl+K or Cmd+K, closes with Escape, and goes where it is told", async () => {
    await renderPaired();
    fireEvent.keyDown(window, { key: "k", ctrlKey: true });
    const paletteInput = async () => within(await screen.findByRole("dialog", { name: "Command palette" })).getByRole("combobox");
    const input = await paletteInput();
    fireEvent.keyDown(input, { key: "Escape" });
    expect(screen.queryByRole("dialog", { name: "Command palette" })).not.toBeInTheDocument();

    fireEvent.keyDown(window, { key: "K", metaKey: true });
    fireEvent.change(await paletteInput(), { target: { value: "go to account" } });
    fireEvent.keyDown(await paletteInput(), { key: "Enter" });
    expect(await screen.findByRole("heading", { name: "Settings", level: 1 })).toBeInTheDocument();
  });
});

describe("motion and the brand in the main window (v1.5)", () => {
  let anim: ReturnType<typeof fakeAnimations>;
  beforeEach(() => {
    anim = fakeAnimations();
    prefersReducedMotion(false);
  });
  afterEach(() => {
    anim.restore();
    vi.unstubAllGlobals();
  });
  const pageParts = () => anim.calls.filter((c) => c.el.matches("main.content"));

  it("shows the brand's mark next to the name in the sidebar, not an icon", async () => {
    await renderPaired();
    const brand = sidebar().querySelector(".brand")!;
    expect(brand.querySelector("svg.brand-mark")).toHaveAttribute("data-mark", "full");
    expect(brand).toHaveTextContent("EchoLedger");
  });

  it("draws the active page's icon filled and the others outlined", async () => {
    await renderPaired();
    const icon = (name: string) => nav(name).querySelector("svg")!;
    expect(icon("Library").querySelector("[fill=currentColor]")).not.toBeNull();
    expect(icon("Projects").querySelector("[fill=currentColor]")).toBeNull();
    fireEvent.click(nav("Projects"));
    expect(icon("Projects").querySelector("[fill=currentColor]")).not.toBeNull();
  });

  it("fades the new page in from the side it sits on in the sidebar, 200 ms, transform and opacity only", async () => {
    await renderPaired();
    fireEvent.click(nav("Settings"));
    await screen.findByRole("heading", { name: "Settings", level: 1 });
    expect(pageParts().length).toBeGreaterThan(0);
    for (const call of pageParts()) {
      expect(call.keyframes).toEqual([{ opacity: 0, transform: "translateY(12px)" }, { opacity: 1, transform: "none" }]);
      expect(call.options).toMatchObject({ duration: 200, fill: "none" });
    }
    anim.calls.length = 0;
    fireEvent.click(nav("Library"));
    await screen.findByRole("heading", { name: "Library" });
    expect(pageParts()[0].keyframes[0]).toEqual({ opacity: 0, transform: "translateY(-12px)" });
  });

  it("never leaves a page half-faded: a click during a switch ends the last one at once", async () => {
    await renderPaired();
    fireEvent.click(nav("Settings"));
    const first = pageParts();
    fireEvent.click(nav("Home"));
    expect(first.length).toBeGreaterThan(0);
    expect(first.every((c) => c.cancel.mock.calls.length === 1)).toBe(true);
    // Nothing is held by a style: once the animations end, each part is as it is without motion.
    for (const el of document.querySelectorAll<HTMLElement>("main.content, main.content > *")) {
      expect(el.style.opacity).toBe("");
      expect(el.style.transform).toBe("");
    }
  });

  it("switches pages at once when the OS asks for reduced motion", async () => {
    prefersReducedMotion(true);
    await renderPaired();
    fireEvent.click(nav("Settings"));
    await screen.findByRole("heading", { name: "Settings", level: 1 });
    expect(anim.animate).not.toHaveBeenCalled();
  });

  it("puts the check that pops in on a message that confirms something, not on others", async () => {
    await renderPaired();
    await emitEvent("app:toast", "Voice note saved");
    expect(document.querySelector(".toast [data-testid=success-check]")).not.toBeNull();
    await emitEvent("app:toast", "Recording a voice note. Press N again to stop.");
    expect(document.querySelector(".toast [data-testid=success-check]")).toBeNull();
    await emitEvent("app:error", "Saved nothing: the server is offline");
    expect(document.querySelector(".toast [data-testid=success-check]")).toBeNull();
  });
});

describe("MainApp and what the plan allows (v1.6)", () => {
  it("reads the entitlements once signed in and again when the window comes to the front", async () => {
    resetEntitlementsForTests();
    respond("entitlements_get", makeEntitlements());
    await renderPaired();
    await waitFor(() => expect(callsOf("entitlements_get")).toHaveLength(1));
    await act(async () => {
      window.dispatchEvent(new Event("focus"));
    });
    await waitFor(() => expect(callsOf("entitlements_get")).toHaveLength(2));
  });

  it("opens the upgrade sheet at the plan the core names (See plans beside captions, or a dictation the plan refused)", async () => {
    resetEntitlementsForTests();
    respond("entitlements_get", makeEntitlements());
    await renderPaired();
    let sheet: ReturnType<typeof useUpgradeSheet> = null;
    function Probe() {
      sheet = useUpgradeSheet();
      return null;
    }
    render(<Probe />);
    // An earlier test's sheet may still be open: closed first, so the event's own sheet is what opens.
    act(() => closeUpgradeSheet());
    expect(sheet).toBeNull();
    await emitEvent("plan:upgrade", { plan: "pro" });
    await waitFor(() => expect(sheet).toMatchObject({ feature: null, plan: "pro", step: null }));
    act(() => closeUpgradeSheet());
    await emitEvent("plan:upgrade", { plan: null });
    await waitFor(() => expect(sheet).toMatchObject({ feature: null, plan: null }));
    act(() => closeUpgradeSheet());
  });

  it("keeps working with an older server that has no entitlements", async () => {
    resetEntitlementsForTests();
    respond("entitlements_get", null);
    await renderPaired();
    await waitFor(() => expect(callsOf("entitlements_get")).toHaveLength(1));
    expect(document.querySelector(".plan-badge")).toBeNull();
  });

  it("opens Settings → Account → Transcription key when a recording asks for the key", async () => {
    resetEntitlementsForTests();
    respond("entitlements_get", makeEntitlements());
    respond("account_get", { name: "Sam", email: "sam@example.test", email_verified: true, two_factor: false, google: false, created_at: null, workspace: null, deletes_at: null });
    await renderPaired();
    await act(async () => {
      window.dispatchEvent(new CustomEvent(OPEN_SECTION_EVENT, { detail: "transcription-key" }));
    });
    expect(await screen.findByRole("heading", { name: "Transcription key", level: 1 })).toBeInTheDocument();
    expect(await screen.findByTestId("transcription-key")).toBeInTheDocument();
  });

  const SAM = { name: "Sam", email: "sam@example.test", email_verified: true, two_factor: false, google: false, created_at: null, workspace: null, deletes_at: null };

  it("opens every feature from the command palette, on Plan & usage, highlighted (v1.7)", async () => {
    resetEntitlementsForTests();
    respond("entitlements_get", sampleEntitlements("free"));
    respond("upgrade_request_latest", null);
    respond("account_get", SAM);
    await renderPaired();
    await waitFor(() => expect(callsOf("entitlements_get")).toHaveLength(1));
    fireEvent.keyDown(window, { key: "k", ctrlKey: true });
    const input = within(await screen.findByRole("dialog", { name: "Command palette" })).getByRole("combobox");
    fireEvent.change(input, { target: { value: "every feature" } });
    const option = within(screen.getByRole("group", { name: "Settings" })).getByRole("option", { name: /See every feature/ });
    expect(option).toHaveTextContent("Account › Plan & usage");
    fireEvent.mouseDown(option);
    expect(await screen.findByRole("heading", { name: "Plan & usage", level: 1 })).toBeInTheDocument();
    await waitFor(() => expect(document.getElementById("setting-plan.compare")).toHaveClass("is-highlighted"));
  });

  it("offers Upgrade in the avatar menu on Free, and Plan & usage on Business with no Upgrade anywhere (v1.7)", async () => {
    resetEntitlementsForTests();
    respond("entitlements_get", sampleEntitlements("business"));
    respond("upgrade_request_latest", null);
    respond("account_get", SAM);
    await renderPaired();
    await waitFor(() => expect(callsOf("entitlements_get")).toHaveLength(1));
    fireEvent.click(await screen.findByRole("button", { name: "Account menu: Sam" }));
    expect(screen.queryByRole("menuitem", { name: "Upgrade" })).not.toBeInTheDocument();
    fireEvent.click(screen.getByRole("menuitem", { name: "Plan & usage" }));
    expect(await screen.findByRole("heading", { name: "Plan & usage", level: 1 })).toBeInTheDocument();
    expect(screen.getByText("You're on our top plan.")).toBeInTheDocument();
  })
});

describe("the budget banner's state", () => {
  it("names the month it is about, so closing it lasts that month (a new month asks again)", async () => {
    const { budgetState } = await import("./MainApp");
    expect(budgetState("warn", "2026-12-01")).toBe("warn|2026-12-01");
    expect(budgetState("warn", "2027-01-01")).not.toBe(budgetState("warn", "2026-12-01"));
    expect(budgetState("reached", null)).toBe("reached");
  });
});

describe("MainApp and the account's storage (STO-C)", () => {
  const full = { used_bytes: 2 * 1024 ** 3, total_bytes: 2 * 1024 ** 3, free_bytes: 0, percent: 100, level: "full", hours_left: 0, bytes_per_hour: 0,
    breakdown: { audio: 0, screens: 0, files: 0, trash: 0 }, plan: { key: "free", name: "Free", storage_bytes: 2 * 1024 ** 3 }, bonus_bytes: 0,
    addon_bytes: 0, addons_allowed: false, full_device_days: 7, levels: { notice: 80, warning: 90, urgent: 95, full: 100 }, text: "" };
  const preview = { preview: true, items: { old_audio: { count: 1, bytes: 1, frees_now: false, permanent: false },
    large_imports: { count: 0, bytes: 0, frees_now: false, permanent: false }, empty_trash: { count: 0, bytes: 0, frees_now: true, permanent: true } },
    total: { count: 1, bytes: 1 }, storage: null };

  it("a click on a storage notification (view free-up) opens Free up space", async () => {
    await renderPaired();
    respond("storage_free_up", preview);
    await emitEvent("main:navigate", { view: "free-up", pendingId: null, rename: false, recordingId: null, link: null, section: null });
    await flushAsync();
    expect(await screen.findByTestId("free-up-sheet")).toBeInTheDocument();
  });

  it("the Storage full sheet shows once a day at full", async () => {
    await renderPaired({ storage: full });
    expect(await screen.findByRole("dialog", { name: "Storage full" })).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Not now" }));
    expect(screen.queryByRole("dialog", { name: "Storage full" })).toBeNull();
  });

  it("signing out forgets the warning closed and the full sheet's day", async () => {
    window.localStorage.setItem("echoledger-storage-banner-closed", JSON.stringify({ level: "warning", at: Date.now() }));
    window.localStorage.setItem("echoledger-storage-full-sheet", "2026-12-14");
    await renderPaired();
    await emitEvent("app:status", makeStatus({ paired: false, serverUrl: null }));
    await flushAsync();
    expect(window.localStorage.getItem("echoledger-storage-banner-closed")).toBeNull();
    expect(window.localStorage.getItem("echoledger-storage-full-sheet")).toBeNull();
  });
});
