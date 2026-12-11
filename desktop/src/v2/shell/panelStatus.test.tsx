// UX-05: the panel's foot is one status line ("✓ Synced · Auto-record on"); on a problem it says the problem and its one
// action ("Calls won't record · Fix"); a press on the line opens its details (what it says, then Sync now). A hidden
// live region says a change of problem or of recording, and the result of a Sync now; the Library's own syncs say
// nothing.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { PanelStatus, panelLine, type PanelLineInput } from "./PanelStatus";
import { resetLanguageForTests, setLanguage, stripIsolates } from "../../i18n";
import { resetSyncClock, syncLibrary } from "../library/syncClock";
import MainApp from "../../views/main/MainApp";
import { callsOf, fail, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeEntitlements, makeItem, makeSettings, makeStatus, makeTranscript } from "../../test/fixtures";
import { resetEntitlementsForTests } from "../../lib/entitlements";
import { restartForTests } from "../../components/StateBanner";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const base: PanelLineInput = {
  status: { kind: "ready", text: "Ready to record" }, auto: true, syncing: false, syncError: null, syncedAt: 1, pending: 0, waiting: null, failed: 0,
};

beforeEach(() => {
  resetTauriMock();
  resetSyncClock();
});
afterEach(() => {
  cleanup();
  act(() => resetLanguageForTests());
});

describe("the panel's status line (UX-05)", () => {
  it("says one thing: recording first, then a problem with its action, then uploads under way, else synced and auto-record", () => {
    expect(panelLine(base)).toEqual({ tone: "ok", text: "Synced · Auto-record on" });
    expect(panelLine({ ...base, auto: false })).toEqual({ tone: "ok", text: "Synced · Auto-record off" });
    expect(panelLine({ ...base, auto: null })).toEqual({ tone: "ok", text: "Synced" });
    expect(panelLine({ ...base, syncing: true })).toEqual({ tone: "busy", text: "Syncing…" });
    expect(panelLine({ ...base, pending: 2 })).toEqual({ tone: "busy", text: "Uploading 2 recordings…" });
    expect(panelLine({ ...base, syncError: "offline" })).toEqual({ tone: "problem", text: "Couldn't sync", action: "sync" });
    expect(panelLine({ ...base, failed: 2 })).toEqual({ tone: "problem", text: "2 recordings didn't upload", action: "retry" });
    expect(panelLine({ ...base, failed: 2, status: { kind: "setup", text: "Needs setup" } })).toEqual({ tone: "problem", text: "Calls won't record", action: "fix" });
    expect(panelLine({ ...base, failed: 2, status: { kind: "recording", text: "Recording · Zoom", time: "1:40" } }))
      .toEqual({ tone: "recording", text: "Recording · Zoom", time: "1:40" });
  });

  it("before the first sync it says so, with no check mark", () => {
    expect(panelLine({ ...base, syncedAt: null })).toEqual({ tone: "quiet", text: "Not synced yet · Auto-record on" });
    expect(panelLine({ ...base, syncedAt: null, auto: false })).toEqual({ tone: "quiet", text: "Not synced yet · Auto-record off" });
    expect(panelLine({ ...base, syncedAt: null, auto: null })).toEqual({ tone: "quiet", text: "Not synced yet" });
    render(<PanelStatus {...props({ syncedAt: null })} />);
    expect(line()).toHaveTextContent("Not synced yet · Auto-record on");
    expect(line().querySelector(".el-panel-status__mark svg")).toBeNull();
  });

  it("uploads the server holds say why, and Retry is only for uploads that failed: maintenance has no action, an update needed has Update", () => {
    // DT-NAV-010: while the server holds them, the line says why.
    expect(panelLine({ ...base, pending: 3, waiting: "maintenance" })).toEqual({ tone: "problem", text: "Server maintenance: 3 waiting" });
    expect(panelLine({ ...base, pending: 3, waiting: "update_required" })).toEqual({ tone: "problem", text: "3 waiting to upload", action: "update" });
    const p = props({ pending: 3, waiting: "maintenance" });
    const { rerender } = render(<PanelStatus {...p} />);
    expect(line()).toHaveTextContent(/^Server maintenance: 3 waiting$/);
    expect(within(line()).queryByRole("button", { name: "Retry" })).toBeNull();
    fireEvent.click(within(line()).getByRole("button", { name: /^Server maintenance/ }));
    let menu = screen.getByRole("menu", { name: "Status and sync" });
    expect(items(menu)).toEqual(["Sync now", "Auto-record calls & meetings"]);
    expect(menu).toHaveTextContent("3 recordings wait: the server is in maintenance");
    fireEvent.keyDown(menu, { key: "Escape" });
    rerender(<PanelStatus {...p} waiting="update_required" />);
    expect(line()).toHaveTextContent("3 waiting to upload · Update");
    fireEvent.click(within(line()).getByRole("button", { name: "Update" }));
    expect(p.onUpdate).toHaveBeenCalledTimes(1);
    expect(p.onRetry).not.toHaveBeenCalled();
    fireEvent.click(within(line()).getByRole("button", { name: /^3 waiting to upload/ }));
    menu = screen.getByRole("menu", { name: "Status and sync" });
    expect(items(menu)).toEqual(["Update", "Sync now", "Auto-record calls & meetings"]);
    expect(menu).toHaveTextContent("3 recordings wait: update EchoLedger");
  });

  const props = (over: Partial<Parameters<typeof PanelStatus>[0]> = {}) => ({
    status: base.status, auto: true, pending: 0, waiting: null, failed: 0, syncedAt: 1 as number | null,
    onSync: vi.fn(), onFix: vi.fn(), onRetry: vi.fn(), onUpdate: vi.fn(), onAutoRecord: vi.fn(), ...over,
  });
  const line = () => screen.getByTestId("panel-status");
  const said = () => screen.getByTestId("panel-status-said");
  const items = (menu: HTMLElement) => [...menu.querySelectorAll('[role^="menuitem"]')].map((m) => m.textContent);

  it("is one line; a press opens its details: what it says, Sync now and Auto-record, each doing its thing", () => {
    const p = props();
    render(<PanelStatus {...p} />);
    expect(line()).toHaveTextContent("Synced · Auto-record on");
    expect(screen.queryByRole("button", { name: /Fix|Retry/ })).toBeNull();
    fireEvent.click(within(line()).getByRole("button", { name: /^Synced · Auto-record on/ }));
    const menu = screen.getByRole("menu", { name: "Status and sync" });
    expect(items(menu)).toEqual(["Sync now", "Auto-record calls & meetings"]);
    fireEvent.click(within(menu).getByRole("menuitem", { name: "Sync now" }));
    expect(p.onSync).toHaveBeenCalledTimes(1);
    fireEvent.click(within(line()).getByRole("button", { name: /^Synced/ }));
    fireEvent.click(within(screen.getByRole("menu")).getByRole("menuitemcheckbox", { name: "Auto-record calls & meetings" }));
    expect(p.onAutoRecord).toHaveBeenCalledTimes(1);
  });

  it("its details say when it last synced, or why it couldn't, in the menu's title (not a tooltip)", async () => {
    respond("library_refresh", []);
    render(<PanelStatus {...props()} onSync={() => void syncLibrary().catch(() => undefined)} />);
    await act(async () => {
      await syncLibrary();
    });
    const button = within(line()).getByRole("button", { name: /^Synced/ });
    expect(button).not.toHaveAttribute("title");
    fireEvent.click(button);
    expect(screen.getByRole("menu", { name: "Status and sync" }).querySelector(".el-menu__title")).toHaveTextContent("Synced just now");
    fireEvent.keyDown(screen.getByRole("menu"), { key: "Escape" });
    fail("library_refresh", "The server didn't answer.");
    await act(async () => {
      await syncLibrary().catch(() => undefined);
    });
    fireEvent.click(within(line()).getByRole("button", { name: /^Couldn't sync/ }));
    expect(screen.getByRole("menu").querySelector(".el-menu__title")).toHaveTextContent("Couldn't sync: The server didn't answer.");
  });

  it("a press on the line while its details are open closes them (they don't open again)", () => {
    render(<PanelStatus {...props()} />);
    const button = within(line()).getByRole("button", { name: /^Synced/ });
    fireEvent.click(button);
    expect(screen.getByRole("menu")).toBeInTheDocument();
    expect(button).toHaveAttribute("aria-expanded", "true");
    fireEvent.pointerDown(button);
    fireEvent.click(button);
    expect(screen.queryByRole("menu")).toBeNull();
    expect(button).toHaveAttribute("aria-expanded", "false");
  });

  it("from the keyboard: Enter opens the details with focus on the first item; Esc closes them, focus back on the line", () => {
    render(<PanelStatus {...props()} />);
    const button = within(line()).getByRole("button", { name: /^Synced/ });
    act(() => button.focus());
    // A button's Enter is its click.
    fireEvent.keyDown(button, { key: "Enter" });
    fireEvent.click(button);
    const menu = screen.getByRole("menu", { name: "Status and sync" });
    expect(within(menu).getByRole("menuitem", { name: "Sync now" })).toHaveFocus();
    fireEvent.keyDown(document.activeElement!, { key: "Escape" });
    expect(screen.queryByRole("menu")).toBeNull();
    expect(button).toHaveFocus();
  });

  it("a problem's action is on the line itself: Fix opens the setup, Retry tries the uploads again, a sync again", () => {
    const p = props({ status: { kind: "setup", text: "Needs setup" } });
    const { rerender } = render(<PanelStatus {...p} />);
    expect(line()).toHaveTextContent("Calls won't record · Fix");
    fireEvent.click(within(line()).getByRole("button", { name: "Fix" }));
    expect(p.onFix).toHaveBeenCalledTimes(1);
    // One name for it: Fix, on the line and in the details.
    fireEvent.click(within(line()).getByRole("button", { name: /^Calls won't record/ }));
    expect(items(screen.getByRole("menu"))).toEqual(["Fix", "Sync now", "Auto-record calls & meetings"]);
    fireEvent.keyDown(screen.getByRole("menu"), { key: "Escape" });
    rerender(<PanelStatus {...p} status={base.status} failed={2} />);
    fireEvent.click(within(line()).getByRole("button", { name: "Retry" }));
    expect(p.onRetry).toHaveBeenCalledTimes(1);
    // The details say it too, with Sync now.
    fireEvent.click(within(line()).getByRole("button", { name: /^2 recordings didn't upload/ }));
    expect(items(screen.getByRole("menu"))).toEqual(["Retry", "Sync now", "Auto-record calls & meetings"]);
  });

  it("Retry runs once at a time: pressed again while it runs, nothing; it is off on the line and in the details until done", async () => {
    let done: () => void = () => undefined;
    const onRetry = vi.fn(() => new Promise<void>((r) => { done = r; }));
    render(<PanelStatus {...props({ failed: 2, onRetry })} />);
    const retry = within(line()).getByRole("button", { name: "Retry" });
    fireEvent.click(retry);
    fireEvent.click(retry);
    expect(onRetry).toHaveBeenCalledTimes(1);
    expect(retry).toBeDisabled();
    fireEvent.click(within(line()).getByRole("button", { name: /^2 recordings didn't upload/ }));
    expect(within(screen.getByRole("menu")).getByRole("menuitem", { name: "Retry" })).toHaveAttribute("aria-disabled", "true");
    fireEvent.keyDown(screen.getByRole("menu"), { key: "Escape" });
    await act(async () => {
      done();
      await flushAsync();
    });
    expect(retry).toBeEnabled();
    fireEvent.click(retry);
    expect(onRetry).toHaveBeenCalledTimes(2);
  });

  it("while recording it says what and for how long; a viewer's computer has no auto-record to offer", () => {
    render(<PanelStatus {...props({ status: { kind: "recording", text: "Recording · Zoom", time: "1:40" }, auto: null, onAutoRecord: undefined })} />);
    expect(line()).toHaveTextContent("Recording · Zoom · 1:40");
    // The " · " is its own, outside the time's left-to-right span (right to left too).
    expect(line().querySelector(".el-panel-status__time")).toHaveTextContent(/^1:40$/);
    fireEvent.click(within(line()).getByRole("button", { name: /^Recording · Zoom/ }));
    expect(items(screen.getByRole("menu"))).toEqual(["Sync now"]);
  });

  it("its live region is outside the button and says only a change of problem or of recording; the Library's own syncs say nothing", async () => {
    respond("library_refresh", []);
    const p = props({ onSync: () => void syncLibrary().catch(() => undefined) });
    const { rerender } = render(<PanelStatus {...p} />);
    expect(said()).toHaveAttribute("role", "status");
    expect(said().closest("button")).toBeNull();
    expect(within(line()).getByRole("button", { name: /^Synced/ }).querySelector('[role="status"], [aria-live]')).toBeNull();
    expect(said()).toHaveTextContent("");
    // A sync of the Library's own (every few seconds while transcribing): no "Syncing…", nothing said.
    let finish: (items: never[]) => void = () => undefined;
    respondWith("library_refresh", () => new Promise((r) => { finish = r; }));
    let background!: Promise<unknown>;
    act(() => {
      background = syncLibrary();
    });
    expect(line()).toHaveTextContent("Synced · Auto-record on");
    await act(async () => {
      finish([]);
      await background;
    });
    expect(said()).toHaveTextContent("");
    // A problem comes: said; the same problem again: nothing new.
    rerender(<PanelStatus {...p} failed={2} />);
    expect(said()).toHaveTextContent("2 recordings didn't upload");
    rerender(<PanelStatus {...p} failed={2} pending={1} />);
    expect(said()).toHaveTextContent("2 recordings didn't upload");
    // It's over: said.
    rerender(<PanelStatus {...p} />);
    expect(said()).toHaveTextContent("Synced · Auto-record on");
    // Recording starts: said, but not its clock.
    rerender(<PanelStatus {...p} status={{ kind: "recording", text: "Recording · Zoom", time: "0:01" }} />);
    expect(said()).toHaveTextContent(/^Recording · Zoom$/);
    rerender(<PanelStatus {...p} status={{ kind: "recording", text: "Recording · Zoom", time: "0:02" }} />);
    expect(said()).toHaveTextContent(/^Recording · Zoom$/);
  });

  it("Sync now shows Syncing… while it runs, and says how it went once", async () => {
    let finish: (items: never[]) => void = () => undefined;
    respondWith("library_refresh", () => new Promise((r) => { finish = r; }));
    render(<PanelStatus {...props({ onSync: () => void syncLibrary().catch(() => undefined) })} />);
    fireEvent.click(within(line()).getByRole("button", { name: /^Synced/ }));
    fireEvent.click(within(screen.getByRole("menu")).getByRole("menuitem", { name: "Sync now" }));
    expect(line()).toHaveTextContent("Syncing…");
    await act(async () => {
      finish([]);
      await flushAsync();
    });
    expect(line()).toHaveTextContent("Synced · Auto-record on");
    expect(said()).toHaveTextContent("Synced · Auto-record on");
  });

  it("in Urdu", async () => {
    await act(() => setLanguage("ur", { root: false }));
    expect(stripIsolates(panelLine(base).text)).toBe("سنک ہو گیا · خودکار ریکارڈنگ آن");
    expect(stripIsolates(panelLine({ ...base, status: { kind: "setup", text: "" } }).text)).toBe("کالز ریکارڈ نہیں ہوں گی");
    expect(stripIsolates(panelLine({ ...base, pending: 3, waiting: "update_required" }).text)).toBe("3 اپ لوڈ کے انتظار میں");
    expect(stripIsolates(panelLine({ ...base, pending: 3, waiting: "maintenance" }).text)).toBe("سرور کی دیکھ بھال: 3 انتظار میں");
    expect(stripIsolates(panelLine({ ...base, syncedAt: null }).text)).toBe("ابھی سنک نہیں ہوا · خودکار ریکارڈنگ آن");
    const { rerender } = render(<PanelStatus {...props({ status: { kind: "setup", text: "" } })} />);
    expect(within(line()).getByRole("button", { name: "ٹھیک کریں" })).toBeInTheDocument();
    rerender(<PanelStatus {...props({ pending: 3, waiting: "update_required" })} />);
    expect(within(line()).getByRole("button", { name: "اپ ڈیٹ کریں" })).toBeInTheDocument();
    // Sync now, in the details, in Urdu.
    fireEvent.click(line().querySelector<HTMLButtonElement>(".el-panel-status__line")!);
    expect(within(screen.getByRole("menu")).getByRole("menuitem", { name: "ابھی سنک کریں" })).toBeInTheDocument();
  });
});

describe("the panel's Retry in the app (UX-05)", () => {
  beforeEach(() => {
    Object.defineProperty(window, "innerWidth", { value: 1440, configurable: true, writable: true });
    restartForTests();
    resetEntitlementsForTests(makeEntitlements());
    try {
      localStorage.clear();
    } catch {
      // no storage here
    }
  });

  it("pressed twice: one retry of the failed uploads, and one notice, which opens Activity", async () => {
    let answer: (a: unknown) => void = () => undefined;
    respond("app_status", makeStatus({ failedUploads: 2 }));
    respond("library_list", [makeItem("a", { title: "Bilal Qureshi" })]);
    respond("library_refresh", [makeItem("a", { title: "Bilal Qureshi" })]);
    respond("get_settings", makeSettings());
    respond("list_clients", { data: [] });
    respond("mic_users", []);
    respond("session_detail", {});
    respond("transcript_detail", makeTranscript({ id: "tr-a" }));
    respond("help_guides", { data: [] });
    respond("help_whats_new", { data: [] });
    respond("activity_list", { data: [] });
    respond("bin_list", { data: [] });
    respond("projects_list", { data: [] });
    respond("ui_flags", { ui_flags: { "ui_v2.shell": true, "ui_v2.library": true }, ui_classic: false });
    respondWith("activity_retry_all", () => new Promise((r) => { answer = r; }));
    render(<MainApp />);
    for (let i = 0; i < 6; i++) await act(flushAsync);
    await waitFor(() => expect(document.querySelector('nav[data-nav="main"]')).not.toBeNull(), { timeout: 15_000 });
    for (let i = 0; i < 4; i++) await act(flushAsync);
    const line = await screen.findByTestId("panel-status");
    const retry = within(line).getByRole("button", { name: "Retry" });
    fireEvent.click(retry);
    fireEvent.click(retry);
    await act(async () => {
      answer({ retry_requested_at: "2026-12-11T09:00:00Z", here: 2 });
      await flushAsync();
    });
    await act(flushAsync);
    expect(callsOf("activity_retry_all")).toEqual([{ group: "upload_failed" }]);
    const notices = await screen.findAllByTestId("app-toast");
    expect(notices).toHaveLength(1);
    expect(notices[0]).toHaveTextContent("Trying again. Your other devices try theirs too.");
    fireEvent.click(within(notices[0]).getByRole("button", { name: "Trying again. Your other devices try theirs too." }));
    await act(flushAsync);
    expect(await screen.findByRole("heading", { level: 1, name: /^Activity/ })).toBeInTheDocument();
  }, 30_000);
});
